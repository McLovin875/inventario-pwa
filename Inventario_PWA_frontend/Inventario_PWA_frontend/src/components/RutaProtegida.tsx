import type { ReactNode } from 'react';
import { Navigate, useLocation } from 'react-router-dom';
import { useAuthStore } from '@/stores/auth';
import { puede, type Capacidad } from '@/lib/capacidades';
import { SinPermisoPage } from '@/pages/SinPermisoPage';

interface Props {
  children: ReactNode;
  /** Capacidad minima para entrar; si falta, se muestra la pantalla de 403. */
  capacidad?: Capacidad;
}

/**
 * Puerta de entrada de las rutas privadas.
 *
 * Doble funcion: manda al login si no hay sesion y evita que el usuario
 * llegue a una pantalla que el backend le va a rechazar con 403.
 */
export function RutaProtegida({ children, capacidad }: Props) {
  const sesion = useAuthStore((estado) => estado.sesion);
  const ubicacion = useLocation();

  if (!sesion) {
    return <Navigate to="/login" replace state={{ desde: ubicacion.pathname }} />;
  }

  if (capacidad && !puede(sesion.rol, capacidad)) {
    return <SinPermisoPage />;
  }

  return <>{children}</>;
}
