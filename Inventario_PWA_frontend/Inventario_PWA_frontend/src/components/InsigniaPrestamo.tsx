import type { EstadoPrestamoSolicitud } from '@/types/api';

const ESTILOS: Record<EstadoPrestamoSolicitud, string> = {
  pendiente: 'bg-amber-100 text-amber-800',
  aprobado: 'bg-emerald-100 text-emerald-800',
  por_devolver: 'bg-sky-100 text-sky-800',
  devuelto: 'bg-slate-200 text-slate-700',
  rechazado: 'bg-rose-100 text-rose-800',
  cancelado: 'bg-slate-200 text-slate-600',
  // Legacy del dump: significa "en curso", igual que aprobado.
  activo: 'bg-emerald-100 text-emerald-800',
};

const ETIQUETAS: Record<EstadoPrestamoSolicitud, string> = {
  pendiente: 'Pendiente',
  aprobado: 'Aprobado',
  por_devolver: 'Por devolver',
  devuelto: 'Devuelto',
  rechazado: 'Rechazado',
  cancelado: 'Cancelado',
  activo: 'Activo',
};

/**
 * El backend puede devolver un estado que este front todavia no conoce.
 * Se muestra el valor crudo antes que romper el listado.
 */
export function InsigniaPrestamo({ estado }: { estado: EstadoPrestamoSolicitud }) {
  const estilo = ESTILOS[estado] ?? 'bg-slate-200 text-slate-700';
  const etiqueta = ETIQUETAS[estado] ?? estado;

  return (
    <span
      className={`inline-flex shrink-0 items-center rounded-full px-2 py-0.5 text-xs font-semibold ${estilo}`}
    >
      {etiqueta}
    </span>
  );
}
