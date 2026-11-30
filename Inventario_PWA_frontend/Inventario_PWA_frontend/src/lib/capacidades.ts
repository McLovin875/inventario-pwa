import type { Rol } from '@/types/api';

/**
 * Mapa unico de capacidades por rol.
 *
 * Esto es UX, NO seguridad: el backend valida cada request (403). Si un
 * componente necesita decidir si muestra un boton, consulta aqui. Nunca
 * escribir `rol === 'Administrador'` dentro de un componente.
 *
 * Reglas del backend, VERIFICADAS contra la API real (no contra la doc):
 * - Estudiante: 403 en inventario, auditorias y reportes. Ve solo sus prestamos.
 * - Profesor: solo sus bienes, solo sus auditorias y reportes.
 * - Director: solo lectura sobre inventario y reportes (PDF: "consulta reportes
 *   generales", "consulta general de bienes por edificio o area"). Verificado:
 *   GET /administrador/inventario y GET /reportes/* devuelven 200. Auditorias
 *   seguir sin estar habilitadas para este rol.
 * - Administrador: todo.
 */

export type Capacidad =
  | 'verInventario'
  | 'gestionarInventario'
  | 'verAuditorias'
  | 'crearAuditoria'
  | 'verReportes'
  | 'administrar'
  | 'verEstado'
  | 'verPrestamos'
  | 'solicitarPrestamo';

const MATRIZ: Record<Rol, readonly Capacidad[]> = {
  Administrador: [
    'verInventario',
    'gestionarInventario',
    'verAuditorias',
    'crearAuditoria',
    'verReportes',
    'administrar',
    'verEstado',
    'verPrestamos',
    'solicitarPrestamo',
  ],
  Profesor: [
    'verInventario',
    'verAuditorias',
    'crearAuditoria',
    'verReportes',
    'verPrestamos',
    'solicitarPrestamo',
  ],
  // Verificado: GET /auditorias y POST /auditorias devuelven 403 para Director.
  Director: ['verInventario', 'verReportes', 'verEstado', 'verPrestamos', 'solicitarPrestamo'],
  // Verificado: GET /prestamos?vista=solicitados devuelve sus propias solicitudes.
  // POST /prestamos no valida rol: cualquier usuario autenticado puede solicitar.
  Estudiante: ['verPrestamos', 'solicitarPrestamo'],
  // Rol no reconocido por el front: no se asume ningun permiso.
  Desconocido: [],
};

export function puede(rol: Rol | undefined | null, capacidad: Capacidad): boolean {
  if (!rol) return false;
  return MATRIZ[rol].includes(capacidad);
}

/**
 * Primera ruta que el rol puede abrir de verdad.
 *
 * Existe porque el login aterrizaba siempre en `/bienes`, que responde 403 al
 * Director y al Estudiante. `null` = el rol no tiene ningun modulo.
 */
export function rutaInicial(rol: Rol | undefined | null): string | null {
  if (puede(rol, 'verInventario')) return '/bienes';
  if (puede(rol, 'verPrestamos')) return '/prestamos';
  return null;
}

/** Normaliza el rol que llega del backend, que puede traer valores nuevos. */
export function normalizarRol(valor: string | null | undefined): Rol {
  switch (valor) {
    case 'Administrador':
    case 'Profesor':
    case 'Estudiante':
    case 'Director':
      return valor;
    default:
      return 'Desconocido';
  }
}
