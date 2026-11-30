/**
 * Tipos del contrato de la API Laravel.
 *
 * Fuente de verdad: backend/resources (BienResource, AuditoriaResource, ...)
 * y backend/docs/frontend-*.md. Si el backend cambia una forma, se cambia
 * AQUI y el compilador marca todos los usos.
 */

// ---------------------------------------------------------------------------
// Envoltorios de Laravel
// ---------------------------------------------------------------------------

export interface RespuestaSimple<T> {
  data: T;
  message?: string;
}

export interface EnlacePaginado {
  first: string | null;
  last: string | null;
  prev: string | null;
  next: string | null;
}

export interface MetaPaginada {
  current_page: number;
  from: number | null;
  last_page: number;
  per_page: number;
  to: number | null;
  total: number;
  path: string;
}

/** Forma que devuelve `Resource::collection()` de Laravel. */
export interface Paginado<T> {
  data: T[];
  links: EnlacePaginado;
  meta: MetaPaginada;
}

/** Error de validacion 422 de Laravel. */
export interface ErroresValidacion {
  message: string;
  errors: Record<string, string[]>;
}

// ---------------------------------------------------------------------------
// Sesion y roles
// ---------------------------------------------------------------------------

export type Rol = 'Administrador' | 'Profesor' | 'Estudiante' | 'Director' | 'Desconocido';

export interface UsuarioSesion {
  cve_usuario: number;
  nombre: string;
  rol: Rol;
}

export interface RespuestaLogin {
  token: string;
  usuario: {
    cve_usuario: number;
    nombre: string;
    rol: string | null;
  };
}

// ---------------------------------------------------------------------------
// Dominio
// ---------------------------------------------------------------------------

/** `bueno` | `regular` | `deteriorado` (no existe `reparacion`). */
export type EstadoFisico = 'bueno' | 'regular' | 'deteriorado';

/** `disponible` | `prestado` | `mantenimiento` | ... (segun el backend). */
export type EstadoPrestamo = string;

/**
 * Estados del flujo de prestamo (PrestamosService).
 *
 * `activo` NO lo produce el backend actual: viene del dump original y existe en
 * la base. Se contempla para que la UI no muestre un estado crudo, pero ojo:
 * `POST /prestamos/{id}/devolver` exige `aprobado`, asi que un prestamo
 * `activo` no se puede devolver (422).
 */
export type EstadoPrestamoSolicitud =
  | 'pendiente'
  | 'aprobado'
  | 'por_devolver'
  | 'devuelto'
  | 'rechazado'
  | 'cancelado'
  | 'activo';

export interface PersonaResumen {
  cve_persona: number;
  nombre: string;
}

export interface AulaResumen {
  cve_aula: number;
  nombre: string;
}

/** Elemento de GET /api/bienes (BienResumenResource). */
export interface BienResumen {
  cve_bien: number;
  identificador: string | null;
  nombre: string;
  encargado?: PersonaResumen | null;
  estado_fisico: EstadoFisico;
  tiene_foto: boolean;
}

/** GET /api/bienes/{cve_bien} y GET /api/bienes/por-codigo/{codigo} (BienResource). */
export interface Bien {
  cve_bien: number;
  nombre: string;
  codigo_barras: string | null;
  codigo_qr: string | null;
  identificador: string | null;
  no_factura: string | null;
  descripcion: string | null;
  tiene_foto: boolean;
  /** Ruta relativa del proxy de imagen; requiere el token para leerse. */
  foto_url: string | null;
  foto_drive_id: string | null;
  costo_unitario: string | number | null;
  estado_fisico: EstadoFisico;
  estado_prestamo: EstadoPrestamo;
  activo: boolean;
  ubicacion_correcta?: boolean;
  fecha_registro: string | null;
  articulo?: {
    cve_articulo: number;
    clave: string;
    nombre: string;
    familia?: {
      cve_familia: number;
      clave: string;
      nombre: string;
      tipo_bien?: { cve_tipo: number; clave: string; nombre: string };
    };
  } | null;
  modelo?: {
    cve_modelo: number;
    nombre_modelo: string;
    marca?: string | null;
  } | null;
  aula?: AulaResumen | null;
  encargado?: PersonaResumen | null;
}

/** Respuesta de GET /api/bienes/por-codigo/{codigo}. */
export interface RespuestaPorCodigo {
  data: Bien;
  qr_url?: string;
}

export interface Auditoria {
  cve_auditoria: number;
  fecha_auditoria: string;
  observaciones_generales: string | null;
  auditor?: PersonaResumen | null;
  /** Solo viene en el listado (withCount). */
  total_detalles?: number;
  /** Solo viene en el detalle (with). */
  detalles?: DetalleAuditoria[];
}

export interface DetalleAuditoria {
  cve_auditoria_det: number;
  encontrado: boolean;
  estado_encontrado: EstadoFisico | null;
  observaciones_evidencia: string | null;
  bien: {
    cve_bien: number;
    identificador: string | null;
    nombre: string;
    estado_fisico: EstadoFisico;
    activo: boolean;
  };
  /** `false` = el estado fisico del bien cambio respecto al registrado. */
  coincide_estado: boolean;
}

export interface Aula {
  cve_aula: number;
  nombre: string;
  [clave: string]: unknown;
}

/** Item de GET /api/informacion/bienes/disponibles (solo bienes prestables). */
export interface BienDisponible {
  cve_bien: number;
  no_serie: string | null;
  nombre: string;
  codigo_qr: string | null;
  nombre_modelo: string | null;
  nombre_marca: string | null;
  nombre_encargado: string | null;
}

/** Bien dentro de un prestamo (resumen y detalle comparten forma). */
export interface BienDePrestamo {
  cve_bien: number;
  identificador: string | null;
  nombre: string;
  encargado: PersonaResumen | null;
}

/**
 * Item de GET /api/prestamos (PrestamoResumenResource).
 *
 * El resumen trae solo las fechas que el historial necesita: cuando se pidio y
 * cuando se devolvio. La fecha pactada y las observaciones siguen estando solo
 * en el detalle (GET /api/prestamos/{cve_prestamo}).
 */
export interface PrestamoResumen {
  cve_prestamo: number;
  estado_prestamo: EstadoPrestamoSolicitud;
  /** `2026-11-14 03:59:21`. Opcional: un backend viejo no lo manda. */
  fecha_solicitud?: string | null;
  /** Solo tiene valor si el prestamo ya se devolvio. */
  fecha_devolucion_real?: string | null;
  bien: BienDePrestamo | null;
  solicitante: PersonaResumen | null;
}

/** GET /api/prestamos/{cve_prestamo} (PrestamoResource). */
export interface Prestamo {
  cve_prestamo: number;
  estado_prestamo: EstadoPrestamoSolicitud;
  fecha_solicitud: string | null;
  fecha_devolucion_pactada: string | null;
  fecha_devolucion_real: string | null;
  observaciones: string | null;
  bien: (BienDePrestamo & { estado_fisico: EstadoFisico }) | null;
  solicitante: PersonaResumen | null;
}

/** Vista del listado de prestamos; `general` es solo del administrador. */
export type VistaPrestamos = 'solicitados' | 'recibidos' | 'general';
