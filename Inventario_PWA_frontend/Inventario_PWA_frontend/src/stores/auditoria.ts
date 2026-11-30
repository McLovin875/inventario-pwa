import { create } from 'zustand';
import type { Auditoria } from '@/types/api';

/**
 * Auditoria en curso.
 *
 * El flujo real es: crear/elegir auditoria -> ir al escaner -> por cada bien
 * escaneado confirmar y registrar el detalle. Este estado sobrevive a la
 * navegacion entre esas pantallas sin pasar props por la URL.
 */
interface AuditoriaState {
  activa: Auditoria | null;
  iniciar: (auditoria: Auditoria) => void;
  cerrar: () => void;
  /** Se incrementa al registrar un detalle para que el resumen se refresque. */
  version: number;
  marcarCambio: () => void;
}

export const useAuditoriaStore = create<AuditoriaState>((set) => ({
  activa: null,
  version: 0,

  iniciar: (auditoria) => set({ activa: auditoria, version: 0 }),
  cerrar: () => set({ activa: null, version: 0 }),
  marcarCambio: () => set((estado) => ({ version: estado.version + 1 })),
}));
