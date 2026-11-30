import type { EstadoFisico } from '@/types/api';

const ESTILOS: Record<EstadoFisico, string> = {
  bueno: 'bg-emerald-100 text-emerald-800',
  regular: 'bg-amber-100 text-amber-800',
  deteriorado: 'bg-rose-100 text-rose-800',
};

const ETIQUETAS: Record<EstadoFisico, string> = {
  bueno: 'Bueno',
  regular: 'Regular',
  deteriorado: 'Deteriorado',
};

export function InsigniaEstado({ estado }: { estado: EstadoFisico }) {
  return (
    <span
      className={`inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold ${ESTILOS[estado]}`}
    >
      {ETIQUETAS[estado]}
    </span>
  );
}
