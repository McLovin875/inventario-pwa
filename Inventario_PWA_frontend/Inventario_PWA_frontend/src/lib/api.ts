import { tokenStore } from './token';
import { db } from './db';
import { traducirPeticion } from './compat';
import { encolar, operacionDeRuta } from './sync';
import type { ErroresValidacion } from '@/types/api';

/**
 * Cliente HTTP unico de la API.
 *
 * Reglas:
 * - Toda llamada va por aqui. Nada de fetch suelto en componentes.
 * - 401 -> se borra el token y se avisa al orquestador (main.tsx) para
 *   volver al login. El backend usa expiracion de 480 min, no refresh token.
 * - 422 -> se expone `payload.errors` para que los formularios marquen campos.
 */

const BASE_URL = (import.meta.env.VITE_API_URL ?? 'http://localhost:8000/api').replace(/\/$/, '');

/** Origen del backend, sin el sufijo /api (para rutas que ya lo incluyen). */
const ORIGEN = BASE_URL.replace(/\/api$/, '');

/**
 * Algunas rutas del backend ya vienen con /api (ej. `foto_url` en BienResource).
 * Esta funcion resuelve ambos formatos a una URL absoluta.
 */
function urlCompleta(ruta: string): string {
  if (/^https?:\/\//i.test(ruta)) return ruta;
  if (ruta.startsWith('/api/')) return `${ORIGEN}${ruta}`;
  return `${BASE_URL}${ruta}`;
}

export class ApiError extends Error {
  readonly status: number;
  readonly payload: unknown;

  constructor(status: number, mensaje: string, payload?: unknown) {
    super(mensaje);
    this.name = 'ApiError';
    this.status = status;
    this.payload = payload;
  }

  /** Errores por campo cuando el backend responde 422. */
  get erroresDeValidacion(): Record<string, string[]> | null {
    const payload = this.payload as Partial<ErroresValidacion> | null;
    return payload?.errors ?? null;
  }
}

export interface OpcionesApi {
  method?: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';
  body?: unknown;
  formData?: FormData;
  signal?: AbortSignal;
}

type HandlerSesionPerdida = () => void;

let alPerderSesion: HandlerSesionPerdida | null = null;

/** Registra que hacer cuando el backend responde 401 (se llama una vez). */
export function registrarPerdidaDeSesion(handler: HandlerSesionPerdida): void {
  alPerderSesion = handler;
}

function mensajePorDefecto(status: number, payload: unknown): string {
  const objeto = payload && typeof payload === 'object' ? (payload as Record<string, unknown>) : null;
  const error = objeto && typeof objeto.error === 'object' ? (objeto.error as Record<string, unknown>) : null;
  const mensajeBackend =
    objeto && 'message' in objeto
      ? String(objeto.message ?? '')
      : error && 'message' in error
        ? String(error.message ?? '')
        : '';

  switch (status) {
    case 0:
      return 'No se pudo conectar con el servidor. Verifica tu conexion.';
    case 401:
      return mensajeBackend || 'Tu sesion expiro. Vuelve a iniciar sesion.';
    case 403:
      return mensajeBackend || 'No tienes permisos para esta accion.';
    case 404:
      return mensajeBackend || 'El recurso solicitado no existe.';
    case 422:
      return mensajeBackend || 'Los datos enviados no son validos.';
    case 429:
      return 'Demasiados intentos. Espera un momento e intentalo de nuevo.';
    case 500:
    case 502:
    case 503:
      return 'El servidor tuvo un problema. Intenta de nuevo en unos minutos.';
    default:
      return mensajeBackend || `Error inesperado (${status}).`;
  }
}

async function leerJson(respuesta: Response): Promise<unknown> {
  const texto = await respuesta.text();
  if (!texto) return null;
  try {
    return JSON.parse(texto) as unknown;
  } catch {
    return texto;
  }
}

export async function api<T>(ruta: string, opciones: OpcionesApi = {}): Promise<T> {
  const peticion = traducirPeticion(ruta, opciones);
  const headers: Record<string, string> = { Accept: 'application/json' };

  const token = tokenStore.leer();
  if (token) headers.Authorization = `Bearer ${token}`;

  let body: BodyInit | undefined;
  if (peticion.opciones.formData) {
    body = peticion.opciones.formData;
  } else if (peticion.opciones.body !== undefined) {
    headers['Content-Type'] = 'application/json';
    body = JSON.stringify(peticion.opciones.body);
  }

  const metodoOriginal = opciones.method ?? 'GET';
  const metodo = peticion.opciones.method ?? 'GET';

  let respuesta: Response;
  try {
    respuesta = await fetch(urlCompleta(peticion.ruta), {
      method: metodo,
      headers,
      body,
      signal: peticion.opciones.signal,
    });
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') throw error;

    if (metodo === 'GET') {
      const guardado = await db.cache.get(ruta).catch(() => undefined);
      if (guardado) return guardado.valor as T;
    } else {
      const operacion = operacionDeRuta(ruta, metodoOriginal, opciones.body);
      if (operacion) {
        await encolar(operacion.tipo, operacion.payload, ruta).catch(() => undefined);
        throw new ApiError(0, 'Sin conexion. El cambio quedo guardado y se enviara al reconectar.');
      }
    }

    throw new ApiError(0, mensajePorDefecto(0, null));
  }

  if (respuesta.status === 401) {
    tokenStore.borrar();
    alPerderSesion?.();
  }

  if (!respuesta.ok) {
    const payload = await leerJson(respuesta);
    let mensaje = mensajePorDefecto(respuesta.status, payload);

    // En desarrollo se muestra el mensaje crudo del backend para no perder
    // tiempo buscando la causa de un 500. En produccion se mantiene generico.
    if (import.meta.env.DEV && respuesta.status >= 500) {
      const detalle =
        payload && typeof payload === 'object' && 'message' in payload
          ? String((payload as { message?: unknown }).message ?? '')
          : '';
      if (detalle) mensaje = `${mensaje} (${detalle})`;
    }

    throw new ApiError(respuesta.status, mensaje, payload);
  }

  if (respuesta.status === 204) return undefined as T;

  const json = await leerJson(respuesta);
  const resultado = peticion.transformar ? peticion.transformar(json) : json;

  // Solo se guardan lecturas: una respuesta ya convertida al contrato de la UI.
  // El login se excluye porque contiene el token.
  if (metodo === 'GET' && !ruta.startsWith('/login')) {
    void db.cache.put({ clave: ruta, valor: resultado, guardadoEn: Date.now() }).catch(() => undefined);
  }

  return resultado as T;
}

/** Convierte un error desconocido en texto mostrable. */
export function mensajeDeError(error: unknown): string {
  if (error instanceof ApiError) return error.message;
  if (error instanceof Error) return error.message;
  return 'Ocurrio un error inesperado.';
}

/**
 * Descarga binaria autenticada.
 *
 * Necesario para la foto del bien: el endpoint proxy exige el token Bearer,
 * asi que un `<img src="/api/bienes/12/foto">` devolveria 401. Se descarga el
 * blob y se muestra con un object URL.
 */
export async function apiBlob(ruta: string): Promise<Blob> {
  const headers: Record<string, string> = { Accept: 'image/*' };
  const token = tokenStore.leer();
  if (token) headers.Authorization = `Bearer ${token}`;

  const respuesta = await fetch(urlCompleta(ruta), { headers });

  if (respuesta.status === 401) {
    tokenStore.borrar();
    alPerderSesion?.();
  }

  if (!respuesta.ok) {
    throw new ApiError(respuesta.status, mensajePorDefecto(respuesta.status, null));
  }

  return respuesta.blob();
}

/** Genera un PDF en el backend a partir de los datos ya visibles en la UI. */
export async function apiPdf(ruta: string, cuerpo: unknown): Promise<Blob> {
  const headers: Record<string, string> = {
    Accept: 'application/pdf',
    'Content-Type': 'application/json',
  };
  const token = tokenStore.leer();
  if (token) headers.Authorization = `Bearer ${token}`;

  const respuesta = await fetch(urlCompleta(ruta), {
    method: 'POST',
    headers,
    body: JSON.stringify(cuerpo),
  });

  if (respuesta.status === 401) {
    tokenStore.borrar();
    alPerderSesion?.();
  }

  if (!respuesta.ok) {
    const payload = await leerJson(respuesta);
    throw new ApiError(respuesta.status, mensajePorDefecto(respuesta.status, payload), payload);
  }

  return respuesta.blob();
}

/** Dispara la descarga de un blob sin dejar object URLs colgando. */
export function descargarBlob(blob: Blob, nombre: string): void {
  const url = URL.createObjectURL(blob);
  const enlace = document.createElement('a');
  enlace.href = url;
  enlace.download = nombre;
  document.body.appendChild(enlace);
  enlace.click();
  enlace.remove();
  window.setTimeout(() => URL.revokeObjectURL(url), 1000);
}
