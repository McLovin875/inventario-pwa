import { create } from 'zustand';
import { tokenStore } from '@/lib/token';
import { normalizarRol } from '@/lib/capacidades';
import type { UsuarioSesion } from '@/types/api';

const CLAVE_SESION = 'inventario.sesion';

function leerSesionGuardada(): UsuarioSesion | null {
  try {
    const crudo = localStorage.getItem(CLAVE_SESION);
    if (!crudo) return null;
    const parseado = JSON.parse(crudo) as Partial<UsuarioSesion>;
    if (typeof parseado.cve_usuario !== 'number' || typeof parseado.nombre !== 'string') {
      return null;
    }
    return {
      cve_usuario: parseado.cve_usuario,
      nombre: parseado.nombre,
      rol: normalizarRol(parseado.rol),
    };
  } catch {
    return null;
  }
}

function guardarSesion(sesion: UsuarioSesion | null): void {
  try {
    if (sesion) localStorage.setItem(CLAVE_SESION, JSON.stringify(sesion));
    else localStorage.removeItem(CLAVE_SESION);
  } catch {
    // Sin storage disponible: la sesion vive solo en memoria.
  }
}

/** Si hay sesion guardada pero no hay token, la sesion es basura. */
function estadoInicial(): { sesion: UsuarioSesion | null } {
  if (!tokenStore.leer()) {
    guardarSesion(null);
    return { sesion: null };
  }
  return { sesion: leerSesionGuardada() };
}

interface AuthState {
  sesion: UsuarioSesion | null;
  entrar: (sesion: UsuarioSesion, token: string) => void;
  salir: () => void;
}

export const useAuthStore = create<AuthState>((set) => ({
  ...estadoInicial(),

  entrar: (sesion, token) => {
    tokenStore.guardar(token);
    guardarSesion(sesion);
    set({ sesion });
  },

  salir: () => {
    tokenStore.borrar();
    guardarSesion(null);
    set({ sesion: null });
  },
}));

export function sesionActual(): UsuarioSesion | null {
  return useAuthStore.getState().sesion;
}
