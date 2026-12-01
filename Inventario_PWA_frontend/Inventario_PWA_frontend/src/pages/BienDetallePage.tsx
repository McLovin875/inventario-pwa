import { Link, useParams } from 'react-router-dom';
import { useEffect, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api, mensajeDeError } from '@/lib/api';
import { puede } from '@/lib/capacidades';
import { useAuthStore } from '@/stores/auth';
import { Cargando, EstadoVacio, MensajeError } from '@/components/Estados';
import { InsigniaEstado } from '@/components/InsigniaEstado';
import { useImagenProtegida } from '@/hooks/useImagenProtegida';
import type { Bien, RespuestaSimple } from '@/types/api';

function Dato({ etiqueta, valor }: { etiqueta: string; valor: string | number | null | undefined }) {
  if (valor === null || valor === undefined || valor === '') return null;
  return (
    <div className="flex justify-between gap-4 border-b border-slate-100 py-2 text-sm last:border-0">
      <span className="text-slate-500">{etiqueta}</span>
      <span className="text-right font-medium text-slate-900">{valor}</span>
    </div>
  );
}

export function BienDetallePage() {
  const { cveBien } = useParams<{ cveBien: string }>();
  const rol = useAuthStore((estado) => estado.sesion?.rol);
  const esProfesor = rol === 'Profesor';
  const queryClient = useQueryClient();
  const [editando, setEditando] = useState(false);
  const [formulario, setFormulario] = useState({
    nombre: '', no_serie: '', cve_aula: '', cve_articulo: '', cve_encargado: '', costo_unitario: '', estado_fisico: 'bueno',
  });
  const [observacion, setObservacion] = useState('');
  const [errorAccion, setErrorAccion] = useState<string | null>(null);

  const { data, isPending, isError, error } = useQuery({
    queryKey: ['bien', esProfesor ? 'profesor' : 'admin', cveBien],
    queryFn: () =>
      api<RespuestaSimple<Bien>>(
        esProfesor ? `/profesor/bien/${cveBien}` : `/bienes/${cveBien}`,
      ),
    enabled: Boolean(cveBien),
  });

  const bien = data?.data;

  useEffect(() => {
    if (!bien) return;
    setFormulario({
      nombre: bien.nombre ?? '',
      no_serie: bien.identificador ?? '',
      cve_aula: String(bien.aula?.cve_aula ?? ''),
      cve_articulo: String(bien.articulo?.cve_articulo ?? ''),
      cve_encargado: String(bien.encargado?.cve_persona ?? ''),
      costo_unitario: String(bien.costo_unitario ?? ''),
      estado_fisico: bien.estado_fisico ?? 'bueno',
    });
  }, [bien?.cve_bien]);

  const recargar = async () => {
    await queryClient.invalidateQueries({ queryKey: ['bien', cveBien] });
    await queryClient.invalidateQueries({ queryKey: ['bienes'] });
  };

  const guardar = useMutation({
    mutationFn: () =>
      api(`/bienes/${cveBien}`, {
        method: 'PUT',
        body: {
          nombre: formulario.nombre,
          no_serie: formulario.no_serie,
          cve_aula: Number(formulario.cve_aula),
          cve_articulo: Number(formulario.cve_articulo),
          cve_encargado: Number(formulario.cve_encargado),
          costo_unitario: Number(formulario.costo_unitario),
          estado_fisico: formulario.estado_fisico,
        },
      }),
    onSuccess: async () => { setEditando(false); setErrorAccion(null); await recargar(); },
    onError: (fallo) => setErrorAccion(mensajeDeError(fallo)),
  });

  const baja = useMutation({
    mutationFn: () => api(`/bienes/${cveBien}/baja`, { method: 'POST' }),
    onSuccess: recargar,
    onError: (fallo) => setErrorAccion(mensajeDeError(fallo)),
  });
  const restaurar = useMutation({
    mutationFn: () => api(`/bienes/${cveBien}/restaurar`, { method: 'POST' }),
    onSuccess: recargar,
    onError: (fallo) => setErrorAccion(mensajeDeError(fallo)),
  });

  const incidencias = useQuery({
    queryKey: ['incidencias', cveBien],
    queryFn: () => api<{ data: Array<Record<string, unknown>> }>(`/bienes/${cveBien}/incidencias`),
    enabled: Boolean(cveBien),
  });
  const registrarIncidencia = useMutation({
    mutationFn: () =>
      api(`/bienes/${cveBien}/incidencias`, {
        method: 'POST',
        body: { observaciones: observacion, estado_fisico: formulario.estado_fisico },
      }),
    onSuccess: async () => {
      setObservacion('');
      setErrorAccion(null);
      await queryClient.invalidateQueries({ queryKey: ['incidencias', cveBien] });
      await recargar();
    },
    onError: (fallo) => setErrorAccion(mensajeDeError(fallo)),
  });

  const foto = useImagenProtegida(bien?.foto_url);

  if (!cveBien) return <MensajeError mensaje="Bien no especificado." />;
  if (isPending) return <Cargando texto="Cargando bien..." />;
  if (isError) return <MensajeError mensaje={mensajeDeError(error)} />;
  if (!bien) return <MensajeError mensaje="No se encontro el bien." />;

  return (
    <div className="space-y-4">
      <Link to="/bienes" className="text-sm font-medium text-marca-700 hover:underline">
        Volver a bienes
      </Link>

      <div className="rounded-2xl border border-slate-200 bg-white p-4">
        <div className="flex items-start justify-between gap-3">
          <div className="min-w-0">
            <h1 className="text-lg font-semibold text-slate-900">{bien.nombre}</h1>
            <p className="text-xs text-slate-500">
              {bien.identificador ?? `#${bien.cve_bien}`}
              {bien.aula ? ` - ${bien.aula.nombre}` : ''}
            </p>
          </div>
          <InsigniaEstado estado={bien.estado_fisico} />
        </div>

        {bien.descripcion && (
          <p className="mt-3 text-sm text-slate-600">{bien.descripcion}</p>
        )}

        {foto.url && (
          <img
            src={foto.url}
            alt={`Foto de ${bien.nombre}`}
            className="mt-4 w-full rounded-xl border border-slate-200 object-contain"
          />
        )}
        {foto.error && (
          <p className="mt-3 text-xs text-slate-400">La foto no se pudo cargar.</p>
        )}

        <div className="mt-4">
          <Dato etiqueta="Codigo de barras" valor={bien.codigo_barras} />
          <Dato etiqueta="No. de factura" valor={bien.no_factura} />
          <Dato
            etiqueta="Costo unitario"
            valor={
              bien.costo_unitario !== null
                ? Number(bien.costo_unitario).toLocaleString('es-MX', {
                    style: 'currency',
                    currency: 'MXN',
                  })
                : null
            }
          />
          <Dato etiqueta="Estado del prestamo" valor={bien.estado_prestamo} />
          <Dato etiqueta="Marca" valor={bien.modelo?.marca ?? null} />
          <Dato etiqueta="Modelo" valor={bien.modelo?.nombre_modelo ?? null} />
          <Dato etiqueta="Familia" valor={bien.articulo?.familia?.nombre ?? null} />
          <Dato etiqueta="Tipo" valor={bien.articulo?.familia?.tipo_bien?.nombre ?? null} />
          <Dato etiqueta="Encargado" valor={bien.encargado?.nombre ?? null} />
          <Dato etiqueta="Registrado" valor={bien.fecha_registro} />
        </div>

        {!bien.activo && (
          <p className="mt-4 rounded-lg bg-slate-100 px-3 py-2 text-xs text-slate-600">
            Este bien esta dado de baja (en papelera).
          </p>
        )}
      </div>

      {errorAccion && <MensajeError mensaje={errorAccion} />}

      {puede(rol, 'gestionarInventario') && (
        <div className="flex flex-wrap gap-2">
          <button
            type="button"
            onClick={() => setEditando((valor) => !valor)}
            className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
          >
            {editando ? 'Cancelar edición' : 'Editar bien'}
          </button>
          {bien.activo ? (
            <button
              type="button"
              onClick={() => baja.mutate()}
              disabled={baja.isPending}
              className="rounded-lg border border-rose-200 px-4 py-2 text-sm font-medium text-rose-700 hover:bg-rose-50 disabled:opacity-60"
            >
              Dar de baja
            </button>
          ) : (
            <button
              type="button"
              onClick={() => restaurar.mutate()}
              disabled={restaurar.isPending}
              className="rounded-lg border border-emerald-200 px-4 py-2 text-sm font-medium text-emerald-700 hover:bg-emerald-50 disabled:opacity-60"
            >
              Restaurar
            </button>
          )}
        </div>
      )}

      {editando && puede(rol, 'gestionarInventario') && (
        <form
          onSubmit={(evento) => { evento.preventDefault(); guardar.mutate(); }}
          className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4"
        >
          <h2 className="text-sm font-semibold text-slate-900">Editar datos del bien</h2>
          <div className="grid gap-3 sm:grid-cols-2">
            {([
              ['nombre', 'Nombre'], ['no_serie', 'Número de serie'],
              ['cve_aula', 'Clave de aula'], ['cve_articulo', 'Clave de artículo'],
              ['cve_encargado', 'Clave del encargado'], ['costo_unitario', 'Costo unitario'],
            ] as const).map(([clave, etiqueta]) => (
              <label key={clave} className="block text-xs font-medium text-slate-600">
                {etiqueta}
                <input
                  value={formulario[clave]}
                  onChange={(evento) => setFormulario({ ...formulario, [clave]: evento.target.value })}
                  className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                  required
                />
              </label>
            ))}
            <label className="block text-xs font-medium text-slate-600">
              Estado físico
              <select
                value={formulario.estado_fisico}
                onChange={(evento) => setFormulario({ ...formulario, estado_fisico: evento.target.value })}
                className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
              >
                <option value="bueno">Bueno</option>
                <option value="regular">Regular</option>
                <option value="deteriorado">Deteriorado</option>
              </select>
            </label>
          </div>
          <button
            type="submit"
            disabled={guardar.isPending}
            className="rounded-lg bg-marca-500 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60"
          >
            {guardar.isPending ? 'Guardando…' : 'Guardar cambios'}
          </button>
        </form>
      )}

      <section className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4">
        <h2 className="text-sm font-semibold text-slate-900">Incidencias y movimientos</h2>
        <form
          onSubmit={(evento) => { evento.preventDefault(); registrarIncidencia.mutate(); }}
          className="space-y-2"
        >
          <textarea
            value={observacion}
            onChange={(evento) => setObservacion(evento.target.value)}
            rows={2}
            placeholder="Describe el daño, extravío o incidencia"
            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
            required
          />
          <button
            type="submit"
            disabled={registrarIncidencia.isPending}
            className="rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60"
          >
            {registrarIncidencia.isPending ? 'Registrando…' : 'Registrar incidencia'}
          </button>
        </form>
        {incidencias.isPending && <Cargando texto="Cargando incidencias..." />}
        {incidencias.data?.data.length === 0 && (
          <EstadoVacio mensaje="No hay incidencias registradas para este bien." />
        )}
        {incidencias.data && incidencias.data.data.length > 0 && (
          <ul className="divide-y divide-slate-100 rounded-xl border border-slate-200">
            {incidencias.data.data.map((incidencia) => (
              <li key={String(incidencia.cve_movimiento)} className="px-3 py-2 text-sm">
                <p className="text-slate-800">{String(incidencia.observaciones ?? '')}</p>
                <p className="text-xs text-slate-500">
                  {String(incidencia.nombre_motivo ?? 'Movimiento')} ·{' '}
                  {String(incidencia.responsable ?? 'Sin responsable')} ·{' '}
                  {String(incidencia.fecha_movimiento ?? '')}
                </p>
              </li>
            ))}
          </ul>
        )}
      </section>
    </div>
  );
}
