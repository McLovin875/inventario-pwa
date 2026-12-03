import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { api, mensajeDeError } from '@/lib/api';
import { Cargando, EstadoVacio, MensajeError } from '@/components/Estados';

interface Notificacion {
  cve_notificacion: number;
  titulo: string;
  mensaje: string;
  tipo: string;
  cve_prestamo: number | null;
  leida: boolean;
  fecha_creacion: string;
}

export function NotificacionesPage() {
  const queryClient = useQueryClient();
  const notificaciones = useQuery({
    queryKey: ['notificaciones'],
    queryFn: () => api<{ data: Notificacion[] }>('/notificaciones?limit=100'),
  });

  const marcarLeida = useMutation({
    mutationFn: (id: number) => api(`/notificaciones/${id}/leer`, { method: 'PUT' }),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ['notificaciones'] });
    },
  });

  const marcarTodas = useMutation({
    mutationFn: () => api('/notificaciones/leer-todas', { method: 'PUT' }),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ['notificaciones'] });
    },
  });

  const filas = notificaciones.data?.data ?? [];
  const noLeidas = filas.filter((fila) => !fila.leida).length;

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-lg font-semibold text-slate-900">Notificaciones</h1>
          <p className="text-xs text-slate-500">
            {noLeidas > 0 ? `${noLeidas} aviso(s) sin leer.` : 'No tienes avisos pendientes.'}
          </p>
        </div>
        {noLeidas > 0 && (
          <button
            type="button"
            onClick={() => marcarTodas.mutate()}
            disabled={marcarTodas.isPending}
            className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-60"
          >
            {marcarTodas.isPending ? 'Marcando…' : 'Marcar todas como leídas'}
          </button>
        )}
      </div>

      {notificaciones.isPending && <Cargando texto="Cargando notificaciones..." />}
      {notificaciones.isError && <MensajeError mensaje={mensajeDeError(notificaciones.error)} />}
      {notificaciones.isSuccess && filas.length === 0 && (
        <EstadoVacio mensaje="Todavía no tienes notificaciones." />
      )}

      {filas.length > 0 && (
        <ul className="space-y-2">
          {filas.map((fila) => (
            <li
              key={fila.cve_notificacion}
              className={[
                'rounded-2xl border p-4',
                fila.leida ? 'border-slate-200 bg-white' : 'border-marca-500/30 bg-marca-50',
              ].join(' ')}
            >
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                  <p className="text-sm font-semibold text-slate-900">{fila.titulo}</p>
                  <p className="mt-1 text-sm text-slate-600">{fila.mensaje}</p>
                  <p className="mt-2 text-[11px] text-slate-400">
                    {new Date(fila.fecha_creacion).toLocaleString('es-MX')}
                  </p>
                </div>
                <div className="flex shrink-0 items-center gap-2">
                  {fila.cve_prestamo && (
                    <Link
                      to={`/prestamos/${fila.cve_prestamo}`}
                      className="rounded-lg border border-slate-300 px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                    >
                      Ver préstamo
                    </Link>
                  )}
                  {!fila.leida && (
                    <button
                      type="button"
                      onClick={() => marcarLeida.mutate(fila.cve_notificacion)}
                      disabled={marcarLeida.isPending}
                      className="rounded-lg bg-marca-500 px-2 py-1 text-xs font-semibold text-white disabled:opacity-60"
                    >
                      Marcar leída
                    </button>
                  )}
                </div>
              </div>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
