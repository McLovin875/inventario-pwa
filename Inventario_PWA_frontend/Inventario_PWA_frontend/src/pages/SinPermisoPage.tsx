import { Link } from 'react-router-dom';
import { useAuthStore } from '@/stores/auth';
import { rutaInicial } from '@/lib/capacidades';

const ETIQUETA_DESTINO: Record<string, string> = {
  '/bienes': 'Ir a bienes',
  '/prestamos': 'Ir a préstamos',
};

/**
 * Pantalla de acceso denegado.
 *
 * El enlace de salida apunta a la primera ruta que el rol SI puede abrir. Antes
 * apuntaba fijo a `/bienes`, asi que un alumno caia en un bucle infinito.
 */
export function SinPermisoPage() {
  const rol = useAuthStore((estado) => estado.sesion?.rol);
  const destino = rutaInicial(rol);

  if (destino === null) {
    return (
      <div className="mx-auto max-w-md py-10 text-center">
        <h1 className="text-lg font-semibold text-slate-900">Sin módulos asignados</h1>
        <p className="mt-2 text-sm text-slate-600">
          Tu rol todavía no tiene módulos habilitados en esta aplicación.
        </p>
      </div>
    );
  }

  return (
    <div className="mx-auto max-w-md py-10 text-center">
      <h1 className="text-lg font-semibold text-slate-900">Sin acceso</h1>
      <p className="mt-2 text-sm text-slate-600">
        Tu rol no tiene permisos para esta sección.
      </p>
      <Link
        to={destino}
        className="mt-5 inline-block rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-100"
      >
        {ETIQUETA_DESTINO[destino] ?? 'Volver al inicio'}
      </Link>
    </div>
  );
}
