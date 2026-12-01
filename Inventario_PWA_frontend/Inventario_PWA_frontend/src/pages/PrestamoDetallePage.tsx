import { Link, useParams } from 'react-router-dom';
import { useState, type FormEvent, type ReactNode } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api, mensajeDeError } from '@/lib/api';
import { puede } from '@/lib/capacidades';
import { formatearFecha } from '@/lib/fechas';
import { useAuthStore } from '@/stores/auth';
import { Cargando, MensajeError } from '@/components/Estados';
import { InsigniaEstado } from '@/components/InsigniaEstado';
import { InsigniaPrestamo } from '@/components/InsigniaPrestamo';
import type { Paginado, Prestamo, PrestamoResumen, RespuestaSimple } from '@/types/api';

function Dato({ etiqueta, valor }: { etiqueta: string; valor: ReactNode }) {
  return (
    <div className="flex items-baseline justify-between gap-3 py-2">
      <dt className="shrink-0 text-xs font-medium uppercase tracking-wide text-slate-500">
        {etiqueta}
      </dt>
      <dd className="min-w-0 text-right text-sm text-slate-900">{valor}</dd>
    </div>
  );
}

export function PrestamoDetallePage() {
  const { cvePrestamo } = useParams<{ cvePrestamo: string }>();
  const queryClient = useQueryClient();
  const rol = useAuthStore((estado) => estado.sesion?.rol);

  const { data, isPending, isError, error } = useQuery({
    queryKey: ['prestamo', cvePrestamo],
    queryFn: () => api<RespuestaSimple<Prestamo>>(`/prestamos/${cvePrestamo}`),
    enabled: Boolean(cvePrestamo),
  });

  // El backend solo deja devolver al solicitante. El detalle no trae el
  // cve_persona de la sesion, asi que se comprueba contra el listado propio.
  const { data: mios } = useQuery({
    queryKey: ['prestamos', 'solicitados', 1],
    queryFn: () =>
      api<Paginado<PrestamoResumen>>('/prestamos?vista=solicitados&per_page=100'),
  });

  const { data: recibidos } = useQuery({
    queryKey: ['prestamos', 'recibidos', 1],
    queryFn: () =>
      api<Paginado<PrestamoResumen>>('/prestamos?vista=recibidos&per_page=100'),
    enabled: rol === 'Profesor',
  });

  const devolver = useMutation({
    mutationFn: () =>
      api<RespuestaSimple<Prestamo>>(`/prestamos/${cvePrestamo}/devolver`, { method: 'POST' }),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ['prestamo', cvePrestamo] });
      await queryClient.invalidateQueries({ queryKey: ['prestamos'] });
    },
  });

  const [editando, setEditando] = useState(false);
  const [fechaEdicion, setFechaEdicion] = useState('');
  const [observacionesEdicion, setObservacionesEdicion] = useState('');

  const recargar = async () => {
    await queryClient.invalidateQueries({ queryKey: ['prestamo', cvePrestamo] });
    await queryClient.invalidateQueries({ queryKey: ['prestamos'] });
  };

  const cancelar = useMutation({
    mutationFn: () => api(`/prestamos/${cvePrestamo}/cancelar`, { method: 'POST' }),
    onSuccess: async () => { setEditando(false); await recargar(); },
  });
  const editar = useMutation({
    mutationFn: () =>
      api(`/prestamos/${cvePrestamo}/editar`, {
        method: 'PUT',
        body: {
          fecha_devolucion_pactada: fechaEdicion ? new Date(fechaEdicion).toISOString() : null,
          observaciones: observacionesEdicion || null,
        },
      }),
    onSuccess: async () => { setEditando(false); await recargar(); },
  });
  const aprobar = useMutation({
    mutationFn: () => api(`/prestamos/aprobar/${cvePrestamo}`, { method: 'PUT' }),
    onSuccess: recargar,
  });
  const rechazar = useMutation({
    mutationFn: () => api(`/prestamos/rechazar/${cvePrestamo}`, { method: 'PUT' }),
    onSuccess: recargar,
  });
  const rechazarDevolucion = useMutation({
    mutationFn: () => api(`/prestamos/rechazar-devolucion/${cvePrestamo}`, { method: 'PUT' }),
    onSuccess: recargar,
  });
  const confirmarRecepcion = useMutation({
    mutationFn: () => api(`/prestamos/${cvePrestamo}/confirmar-recepcion`, { method: 'POST' }),
    onSuccess: recargar,
  });
  const confirmarDevolucion = useMutation({
    mutationFn: () => api(`/prestamos/aceptar-devolucion/${cvePrestamo}`, { method: 'PUT' }),
    onSuccess: recargar,
  });

  if (isPending) return <Cargando texto="Cargando préstamo..." />;
  if (isError) return <MensajeError mensaje={mensajeDeError(error)} />;
  if (!data) return null;

  const prestamo = data.data;
  const esSolicitante =
    mios?.data.some((item) => item.cve_prestamo === prestamo.cve_prestamo) ?? false;
  const esEncargado =
    recibidos?.data.some((item) => item.cve_prestamo === prestamo.cve_prestamo) ?? false;
  const esGestor = rol === 'Administrador' || (rol === 'Profesor' && esEncargado);

  const puedeDevolver = esSolicitante && prestamo.estado_prestamo === 'aprobado';
  const errorDevolucion = devolver.error ? mensajeDeError(devolver.error) : null;
  const errorAcciones = [
    cancelar.error, editar.error, aprobar.error, rechazar.error,
    confirmarRecepcion.error, confirmarDevolucion.error, rechazarDevolucion.error,
  ].find(Boolean);
  const mensajeAcciones = errorAcciones ? mensajeDeError(errorAcciones) : null;

  return (
    <div className="space-y-4">
      <div>
        <Link to="/prestamos" className="text-sm font-medium text-marca-700 hover:underline">
          ← Volver a préstamos
        </Link>
        <div className="mt-2 flex flex-wrap items-center gap-2">
          <h1 className="text-lg font-semibold text-slate-900">
            Préstamo #{prestamo.cve_prestamo}
          </h1>
          <InsigniaPrestamo estado={prestamo.estado_prestamo} />
        </div>
      </div>

      <div className="rounded-2xl border border-slate-200 bg-white p-4">
        <p className="text-xs font-medium uppercase tracking-wide text-slate-500">Bien</p>
        <p className="mt-1 text-base font-semibold text-slate-900">
          {prestamo.bien?.nombre ?? 'Bien no disponible'}
        </p>
        {prestamo.bien && (
          <div className="mt-2 flex flex-wrap items-center gap-2">
            <span className="text-xs text-slate-500">
              {prestamo.bien.identificador ?? 'Sin identificador'}
            </span>
            <InsigniaEstado estado={prestamo.bien.estado_fisico} />
          </div>
        )}
        {prestamo.bien?.encargado && (
          <p className="mt-2 text-sm text-slate-600">
            Encargado: <span className="font-medium">{prestamo.bien.encargado.nombre}</span>
          </p>
        )}
        {prestamo.bien && puede(rol, 'verInventario') && (
          <Link
            to={`/bienes/${prestamo.bien.cve_bien}`}
            className="mt-3 inline-block text-sm font-medium text-marca-700 hover:underline"
          >
            Ver ficha del bien
          </Link>
        )}
      </div>

      <dl className="divide-y divide-slate-100 rounded-2xl border border-slate-200 bg-white px-4">
        <Dato etiqueta="Solicitante" valor={prestamo.solicitante?.nombre ?? '—'} />
        <Dato etiqueta="Solicitado" valor={formatearFecha(prestamo.fecha_solicitud)} />
        <Dato
          etiqueta="Devolver antes de"
          valor={formatearFecha(prestamo.fecha_devolucion_pactada)}
        />
        <Dato etiqueta="Devuelto" valor={formatearFecha(prestamo.fecha_devolucion_real)} />
        {prestamo.observaciones && (
          <Dato etiqueta="Motivo" valor={prestamo.observaciones} />
        )}
      </dl>

      {prestamo.estado_prestamo === 'pendiente' && (
        <p className="rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-800">
          La solicitud está esperando que el encargado del bien la acepte.
        </p>
      )}

      {prestamo.estado_prestamo === 'por_devolver' && (
        <p className="rounded-xl bg-sky-50 px-4 py-3 text-sm text-sky-800">
          La devolución ya fue registrada. Falta que el encargado la confirme.
        </p>
      )}

      {prestamo.estado_prestamo === 'activo' && (
        <p className="rounded-xl bg-slate-100 px-4 py-3 text-sm text-slate-700">
          Este préstamo quedó registrado como <strong>activo</strong> antes de que existiera el
          flujo de aceptación. El backend solo permite devolver préstamos en estado
          «aprobado», así que no se puede cerrar desde acá.
        </p>
      )}

      {errorDevolucion && <MensajeError mensaje={errorDevolucion} />}
      {mensajeAcciones && <MensajeError mensaje={mensajeAcciones} />}

      {prestamo.estado_prestamo === 'pendiente' && esSolicitante && (
        <div className="flex flex-wrap gap-2">
          <button
            type="button"
            onClick={() => {
              setFechaEdicion(prestamo.fecha_devolucion_pactada?.slice(0, 10) ?? '');
              setObservacionesEdicion(prestamo.observaciones ?? '');
              setEditando((valor) => !valor);
            }}
            className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
          >
            Editar solicitud
          </button>
          <button
            type="button"
            onClick={() => cancelar.mutate()}
            disabled={cancelar.isPending}
            className="rounded-lg border border-rose-200 px-4 py-2 text-sm font-medium text-rose-700 hover:bg-rose-50 disabled:opacity-60"
          >
            Cancelar solicitud
          </button>
        </div>
      )}

      {editando && prestamo.estado_prestamo === 'pendiente' && (
        <form
          onSubmit={(evento: FormEvent) => {
            evento.preventDefault();
            editar.mutate();
          }}
          className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4"
        >
          <h2 className="text-sm font-semibold text-slate-900">Editar solicitud</h2>
          <label className="block text-xs font-medium text-slate-600">
            Fecha de devolución
            <input
              type="date"
              value={fechaEdicion}
              onChange={(evento) => setFechaEdicion(evento.target.value)}
              className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
              required
            />
          </label>
          <label className="block text-xs font-medium text-slate-600">
            Observaciones
            <textarea
              value={observacionesEdicion}
              onChange={(evento) => setObservacionesEdicion(evento.target.value)}
              rows={2}
              className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
            />
          </label>
          <button
            type="submit"
            disabled={editar.isPending}
            className="rounded-lg bg-marca-500 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60"
          >
            {editar.isPending ? 'Guardando…' : 'Guardar cambios'}
          </button>
        </form>
      )}

      {prestamo.estado_prestamo === 'pendiente' && esGestor && (
        <div className="flex flex-wrap gap-2">
          <button
            type="button"
            onClick={() => aprobar.mutate()}
            disabled={aprobar.isPending}
            className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60"
          >
            Aprobar
          </button>
          <button
            type="button"
            onClick={() => rechazar.mutate()}
            disabled={rechazar.isPending}
            className="rounded-lg border border-rose-200 px-4 py-2 text-sm font-medium text-rose-700 hover:bg-rose-50 disabled:opacity-60"
          >
            Rechazar
          </button>
        </div>
      )}

      {prestamo.estado_prestamo === 'por_devolver' && esGestor && (
        <div className="flex flex-wrap gap-2">
          <button
            type="button"
            onClick={() => confirmarDevolucion.mutate()}
            disabled={confirmarDevolucion.isPending}
            className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60"
          >
            Confirmar devolución
          </button>
          <button
            type="button"
            onClick={() => rechazarDevolucion.mutate()}
            disabled={rechazarDevolucion.isPending}
            className="rounded-lg border border-rose-200 px-4 py-2 text-sm font-medium text-rose-700 hover:bg-rose-50 disabled:opacity-60"
          >
            Rechazar devolución
          </button>
        </div>
      )}

      {puedeDevolver && (
        <div className="flex flex-wrap gap-2">
          <button
            type="button"
            onClick={() => confirmarRecepcion.mutate()}
            disabled={confirmarRecepcion.isPending}
            className="rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60"
          >
            Confirmar recepción
          </button>
          <button
            type="button"
            onClick={() => devolver.mutate()}
            disabled={devolver.isPending}
            className="flex-1 rounded-lg bg-marca-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-marca-700 disabled:opacity-60"
          >
            {devolver.isPending ? 'Registrando devolución...' : 'Registrar devolución'}
          </button>
        </div>
      )}

      {devolver.isSuccess && (
        <p className="rounded-xl bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
          {devolver.data?.message ?? 'Devolución registrada.'}
        </p>
      )}
    </div>
  );
}
