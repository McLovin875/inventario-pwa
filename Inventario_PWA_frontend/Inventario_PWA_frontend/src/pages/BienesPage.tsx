import { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api, mensajeDeError } from '@/lib/api';
import { puede } from '@/lib/capacidades';
import { useAuthStore } from '@/stores/auth';
import { Cargando, EstadoVacio, MensajeError } from '@/components/Estados';
import { InsigniaEstado } from '@/components/InsigniaEstado';
import type { BienResumen, Paginado, RespuestaPorCodigo } from '@/types/api';

const POR_PAGINA = 20;

export function BienesPage() {
  const [parametros, setParametros] = useSearchParams();
  const navegar = useNavigate();
  const [codigo, setCodigo] = useState('');
  const [errorBusqueda, setErrorBusqueda] = useState<string | null>(null);
  const [buscando, setBuscando] = useState(false);
  const [creando, setCreando] = useState(false);
  const [errorCreacion, setErrorCreacion] = useState<string | null>(null);
  const [nuevo, setNuevo] = useState({
    nombre: '', codigo_barras: '', no_serie: '', cve_aula: '', costo_unitario: '', descripcion: '',
  });
  const rol = useAuthStore((estado) => estado.sesion?.rol);
  const esProfesor = rol === 'Profesor';
  const queryClient = useQueryClient();

  const crear = useMutation({
    mutationFn: () =>
      api<{ data: { cve_bien?: number } }>('/bienes', {
        method: 'POST',
        body: {
          nombre: nuevo.nombre,
          codigo_barras: nuevo.codigo_barras,
          no_serie: nuevo.no_serie || null,
          cve_aula: nuevo.cve_aula ? Number(nuevo.cve_aula) : null,
          costo_unitario: nuevo.costo_unitario ? Number(nuevo.costo_unitario) : null,
          descripcion: nuevo.descripcion || null,
          estado_fisico: 'bueno',
          estado_prestamo: 'disponible',
        },
      }),
    onSuccess: async (respuesta) => {
      setCreando(false);
      setErrorCreacion(null);
      setNuevo({ nombre: '', codigo_barras: '', no_serie: '', cve_aula: '', costo_unitario: '', descripcion: '' });
      await queryClient.invalidateQueries({ queryKey: ['bienes'] });
      if (respuesta.data?.cve_bien) navegar(`/bienes/${respuesta.data.cve_bien}`);
    },
    onError: (fallo) => setErrorCreacion(mensajeDeError(fallo)),
  });

  const pagina = Math.max(1, Number(parametros.get('pagina') ?? 1));

  const { data, isPending, isError, error, isFetching } = useQuery({
    queryKey: ['bienes', esProfesor ? 'profesor' : 'admin', pagina],
    queryFn: () =>
      esProfesor
        ? api<Paginado<BienResumen>>('/profesor/inventario')
        : api<Paginado<BienResumen>>(`/bienes?per_page=${POR_PAGINA}&page=${pagina}`),
    placeholderData: keepPreviousData,
  });

  function irAPagina(nueva: number) {
    const siguientes = new URLSearchParams(parametros);
    siguientes.set('pagina', String(nueva));
    setParametros(siguientes);
  }

  async function buscarPorCodigo(evento: React.FormEvent) {
    evento.preventDefault();
    const limpio = codigo.trim();
    if (!limpio) return;

    setBuscando(true);
    setErrorBusqueda(null);
    try {
      const respuesta = await api<RespuestaPorCodigo>(
        `/bienes/por-codigo/${encodeURIComponent(limpio)}`,
      );
      navegar(`/bienes/${respuesta.data.cve_bien}`);
    } catch (fallo) {
      setErrorBusqueda(mensajeDeError(fallo));
    } finally {
      setBuscando(false);
    }
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h1 className="text-lg font-semibold text-slate-900">Bienes</h1>
        <div className="flex gap-2">
          {puede(rol, 'gestionarInventario') && (
            <button
              type="button"
              onClick={() => setCreando((valor) => !valor)}
              className="rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50"
            >
              {creando ? 'Cancelar' : 'Nuevo bien'}
            </button>
          )}
          <Link
            to="/escaner"
            className="rounded-lg bg-marca-500 px-3 py-1.5 text-sm font-semibold text-white hover:bg-marca-700"
          >
            Escanear
          </Link>
        </div>
      </div>

      {creando && (
        <form
          onSubmit={(evento) => { evento.preventDefault(); setErrorCreacion(null); crear.mutate(); }}
          className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4"
        >
          <h2 className="text-sm font-semibold text-slate-900">Registrar bien</h2>
          <div className="grid gap-3 sm:grid-cols-2">
            {([
              ['nombre', 'Nombre', 'text'],
              ['codigo_barras', 'Código de barras', 'text'],
              ['no_serie', 'Número de serie', 'text'],
              ['cve_aula', 'Clave de aula', 'number'],
              ['costo_unitario', 'Costo unitario', 'number'],
            ] as const).map(([clave, etiqueta, tipo]) => (
              <label key={clave} className="block text-xs font-medium text-slate-600">
                {etiqueta}
                <input
                  type={tipo}
                  value={nuevo[clave]}
                  onChange={(evento) => setNuevo({ ...nuevo, [clave]: evento.target.value })}
                  className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                  required={clave === 'nombre' || clave === 'codigo_barras'}
                />
              </label>
            ))}
          </div>
          <label className="block text-xs font-medium text-slate-600">
            Descripción
            <textarea
              value={nuevo.descripcion}
              onChange={(evento) => setNuevo({ ...nuevo, descripcion: evento.target.value })}
              rows={2}
              className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
            />
          </label>
          {errorCreacion && <MensajeError mensaje={errorCreacion} />}
          <button
            type="submit"
            disabled={crear.isPending}
            className="rounded-lg bg-marca-500 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60"
          >
            {crear.isPending ? 'Guardando…' : 'Guardar bien'}
          </button>
        </form>
      )}

      <form onSubmit={buscarPorCodigo} className="flex gap-2">
        <input
          type="text"
          value={codigo}
          onChange={(evento) => setCodigo(evento.target.value)}
          placeholder="Codigo de barras o identificador"
          className="min-w-0 flex-1 rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-marca-500 focus:ring-2 focus:ring-marca-50"
        />
        <button
          type="submit"
          disabled={buscando}
          className="shrink-0 rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-100 disabled:opacity-60"
        >
          {buscando ? 'Buscando...' : 'Buscar'}
        </button>
      </form>

      {errorBusqueda && <MensajeError mensaje={errorBusqueda} />}

      {isPending && <Cargando texto="Cargando bienes..." />}

      {isError && <MensajeError mensaje={mensajeDeError(error)} />}

      {data && data.data.length === 0 && (
        <EstadoVacio mensaje="No hay bienes registrados para mostrar." />
      )}

      {data && data.data.length > 0 && (
        <>
          <ul className="divide-y divide-slate-200 overflow-hidden rounded-xl border border-slate-200 bg-white">
            {data.data.map((bien) => (
              <li key={bien.cve_bien}>
                <Link
                  to={`/bienes/${bien.cve_bien}`}
                  className="flex items-center justify-between gap-3 px-4 py-3 hover:bg-slate-50"
                >
                  <div className="min-w-0">
                    <p className="truncate text-sm font-medium text-slate-900">{bien.nombre}</p>
                    <p className="truncate text-xs text-slate-500">
                      {bien.identificador ?? `#${bien.cve_bien}`}
                      {bien.encargado ? ` - ${bien.encargado.nombre}` : ''}
                    </p>
                  </div>
                  <InsigniaEstado estado={bien.estado_fisico} />
                </Link>
              </li>
            ))}
          </ul>

          {!esProfesor && (
            <div className="flex items-center justify-between gap-2 text-sm">
              <button
                type="button"
                onClick={() => irAPagina(pagina - 1)}
                disabled={pagina <= 1 || isFetching}
                className="rounded-lg border border-slate-300 px-3 py-1.5 font-medium text-slate-700 hover:bg-slate-100 disabled:opacity-40"
              >
                Anterior
              </button>
              <span className="text-xs text-slate-500">
                Pagina {data.meta.current_page} de {data.meta.last_page} ({data.meta.total} bienes)
              </span>
              <button
                type="button"
                onClick={() => irAPagina(pagina + 1)}
                disabled={pagina >= data.meta.last_page || isFetching}
                className="rounded-lg border border-slate-300 px-3 py-1.5 font-medium text-slate-700 hover:bg-slate-100 disabled:opacity-40"
              >
                Siguiente
              </button>
            </div>
          )}
        </>
      )}
    </div>
  );
}
