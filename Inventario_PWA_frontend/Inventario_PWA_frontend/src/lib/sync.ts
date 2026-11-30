import { create } from 'zustand';
import { db, deviceId, nuevoOpId, type OperacionPendiente } from './db';
import { tokenStore } from './token';

export { operacionDeRuta } from './operaciones';

const BASE = (import.meta.env.VITE_API_URL ?? 'http://localhost:8000/api').replace(/\/$/, '');

export const EVENTO_SYNC = 'inventario:sync-ok';

interface EstadoSync {
  conectado: boolean;
  pendientes: number;
  sincronizando: boolean;
  ultimoError: string | null;
  actualizar: () => Promise<void>;
  sincronizar: () => Promise<void>;
  iniciar: () => () => void;
}

export const useSyncStore = create<EstadoSync>((set, get) => ({
  conectado: typeof navigator === 'undefined' ? true : navigator.onLine,
  pendientes: 0,
  sincronizando: false,
  ultimoError: null,

  actualizar: async () => {
    try {
      const pendientes = await db.cola.count();
      set({ conectado: navigator.onLine, pendientes });
    } catch {
      set({ conectado: navigator.onLine });
    }
  },

  sincronizar: async () => {
    if (!navigator.onLine || get().sincronizando) return;

    const operaciones = await db.cola.toArray();
    if (operaciones.length === 0) {
      set({ pendientes: 0, ultimoError: null });
      return;
    }

    const visibles = operaciones.filter((op) => op.estado !== 'conflicto' && op.intentos < 5);
    if (visibles.length === 0) {
      set({
        pendientes: operaciones.length,
        sincronizando: false,
        ultimoError: operaciones.length > 0 ? 'Hay cambios que necesitan revisión' : null,
      });
      return;
    }

    set({ sincronizando: true, ultimoError: null });
    try {
      const token = tokenStore.leer();
      const respuesta = await fetch(`${BASE}/sync/push`, {
        method: 'POST',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          ...(token ? { Authorization: `Bearer ${token}` } : {}),
        },
        body: JSON.stringify({
          device_id: deviceId(),
          operaciones: visibles.map((op) => ({
            client_op_id: op.client_op_id,
            tipo: op.tipo,
            payload: op.payload,
            fecha_cliente: op.fecha_cliente,
          })),
        }),
      });

      if (!respuesta.ok) throw new Error(`El servidor devolvió ${respuesta.status}`);
      const cuerpo = (await respuesta.json()) as {
        data?: { resultados?: Array<Record<string, unknown>> };
      };
      const resultados = cuerpo.data?.resultados ?? [];
      const porId = new Map(
        resultados.map((resultado) => [String(resultado.client_op_id), resultado]),
      );

      for (const op of visibles) {
        const resultado = porId.get(op.client_op_id);
        const estado = resultado ? String(resultado.estado) : 'error';
        const detiene = estado === 'conflicto'
          || resultado?.codigo === 'VALIDACION'
          || op.intentos + 1 >= 5;

        if (estado === 'aplicada' || estado === 'duplicada') {
          if (op.id !== undefined) await db.cola.delete(op.id);
          continue;
        }

        if (op.id !== undefined) {
          await db.cola.update(op.id, {
            intentos: op.intentos + 1,
            estado: detiene ? 'conflicto' : 'pendiente',
            ultimo_error: String(resultado?.mensaje ?? resultado?.codigo ?? 'No se pudo aplicar'),
          });
        }
      }

      const conflictos = (await db.cola.toArray()).filter((op) => op.estado === 'conflicto').length;
      set({
        ultimoError: conflictos > 0 ? `${conflictos} cambio(s) necesitan revisión` : null,
      });
      await get().actualizar();
      window.dispatchEvent(new Event(EVENTO_SYNC));
    } catch (error) {
      set({ ultimoError: error instanceof Error ? error.message : 'No se pudo sincronizar' });
    } finally {
      set({ sincronizando: false });
    }
  },

  iniciar: () => {
    const alConectar = () => void get().sincronizar();
    const alCambiar = () => void get().actualizar();
    window.addEventListener('online', alConectar);
    window.addEventListener('offline', alCambiar);
    void get().actualizar();
    void get().sincronizar();

    return () => {
      window.removeEventListener('online', alConectar);
      window.removeEventListener('offline', alCambiar);
    };
  },
}));

/** Guarda una operación para enviarla cuando vuelva la conexión. */
export async function encolar(
  tipo: string,
  payload: Record<string, unknown>,
  ruta: string,
): Promise<void> {
  const operacion: OperacionPendiente = {
    client_op_id: nuevoOpId(),
    tipo,
    payload,
    fecha_cliente: new Date().toISOString(),
    ruta,
    intentos: 0,
    estado: 'pendiente',
    creadoEn: Date.now(),
  };
  await db.cola.add(operacion);
  await useSyncStore.getState().actualizar();
}
