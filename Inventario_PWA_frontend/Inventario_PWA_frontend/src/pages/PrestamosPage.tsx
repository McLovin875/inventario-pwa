import { useState } from 'react';
import { Link } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { api, mensajeDeError } from '@/lib/api';
import { puede } from '@/lib/capacidades';
import { formatearDia } from '@/lib/fechas';
import { useAuthStore } from '@/stores/auth';
import { Cargando, EstadoVacio, MensajeError } from '@/components/Estados';
import { InsigniaPrestamo } from '@/components/InsigniaPrestamo';
import type { Paginado, PrestamoResumen, Rol, VistaPrestamos } from '@/types/api';

/**
 * Los prestamos propios se parten en dos: lo que sigue abierto y lo que ya
 * cerro. Es la diferencia entre "que tengo que hacer" y "que hice antes".
 *
 * El backend no filtra por estado (`GET /prestamos` solo acepta `vista`), asi
 * que el corte se hace aca. Como es el historial de UNA persona, se pide todo
 * junto (per_page=100) y se filtra en memoria: no se pierden registros entre
 * paginas.
 */
type GrupoEstado = 'en_curso' | 'cerrados';

const GRUPOS: Record<
  GrupoEstado,
  { etiqueta: string; vacio: string; estados: readonly string[] }
> = {
  en_curso: {
    etiqueta: 'En curso',
    vacio: 'No tienes préstamos en curso.',
    // `activo` no lo produce el backend actual: viene del dump viejo.
    estados: ['pendiente', 'aprobado', 'por_devolver', 'activo'],
  },
  cerrados: {
    etiqueta: 'Historial',
    vacio: 'Aún no tienes préstamos devueltos.',
    estados: ['devuelto', 'rechazado', 'cancelado'],
  },
};

interface Pestana {
  id: string;
  etiqueta: string;
  vista: VistaPrestamos;
  /** Si viene, la pestana muestra el historial propio y se filtra por estado. */
  grupo?: GrupoEstado;
  vacio?: string;
}

const VACIO_RECIBIDOS = 'No hay préstamos sobre bienes a tu cargo.';
const VACIO_GENERAL = 'No hay préstamos registrados.';

/** Pestanas segun el rol. `general` responde 403 a todo el que no sea admin. */
function pestanasDe(rol: Rol | undefined): Pestana[] {
  const lista: Pestana[] = [
    { id: 'en_curso', etiqueta: GRUPOS.en_curso.etiqueta, vista: 'solicitados', grupo: 'en_curso' },
    { id: 'cerrados', etiqueta: GRUPOS.cerrados.etiqueta, vista: 'solicitados', grupo: 'cerrados' },
  ];

  // `recibidos` es "bienes a mi cargo". Un Estudiante nunca es encargado, y en
  // la base de ejemplo aparece con 20 prestamos por un dato mal cargado.
  if (rol !== 'Estudiante') {
    lista.push({
      id: 'recibidos',
      etiqueta: 'A mi cargo',
      vista: 'recibidos',
      vacio: VACIO_RECIBIDOS,
    });
  }

  if (puede(rol, 'gestionarInventario')) {
    lista.push({ id: 'general', etiqueta: 'Todos', vista: 'general', vacio: VACIO_GENERAL });
  }

  return lista;
}

/**
 * Pestana inicial segun el rol.
 *
 * El administrador arranca en el historial completo; el director, en los bienes
 * que tiene a cargo. El resto, en sus prestamos abiertos.
 */
function pestanaInicial(rol: Rol | undefined): string {
  if (rol === 'Administrador') return 'general';
  if (rol === 'Director') return 'recibidos';
  return 'en_curso';
}

export function PrestamosPage() {
  const rol = useAuthStore((estado) => estado.sesion?.rol);
  const pestanas = pestanasDe(rol);
  const [idPestana, setIdPestana] = useState<string>(() => pestanaInicial(rol));
  const [pagina, setPagina] = useState(1);

  // Si el rol cambia (o la sesion hidrata tarde) la pestana elegida puede quedar
  // fuera de las permitidas: se cae a la inicial en vez de comerse un 403.
  const pestana =
    pestanas.find((opcion) => opcion.id === idPestana) ?? pestanas[0];

  const esGrupo = pestana.grupo !== undefined;

  const { data, isPending, isError, error, isFetching } = useQuery({
    // Las dos pestanas de historial piden exactamente la misma URL: comparten
    // clave y cache, no se pide dos veces.
    queryKey: ['prestamos', pestana.vista, esGrupo ? 'todo' : pagina],
    queryFn: () =>
      api<Paginado<PrestamoResumen>>(
        `/prestamos?vista=${pestana.vista}&per_page=${esGrupo ? 100 : 20}&page=${
          esGrupo ? 1 : pagina
        }`,
      ),
  });

  function cambiarPestana(id: string) {
    setIdPestana(id);
    setPagina(1);
  }

  const meta = data?.meta;

  const items = pestana.grupo
    ? (data?.data ?? []).filter((prestamo) =>
        GRUPOS[pestana.grupo as GrupoEstado].estados.includes(prestamo.estado_prestamo),
      )
    : (data?.data ?? []);

  const vacio = pestana.grupo ? GRUPOS[pestana.grupo].vacio : pestana.vacio;
  const total = esGrupo ? items.length : (meta?.total ?? 0);

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h1 className="text-lg font-semibold text-slate-900">Préstamos</h1>
          {data && (
            <p className="text-xs text-slate-500">
              {total} {total === 1 ? 'registro' : 'registros'}
            </p>
          )}
        </div>
        {puede(rol, 'solicitarPrestamo') && (
          <Link
            to="/solicitar"
            className="rounded-lg bg-marca-500 px-3 py-1.5 text-sm font-semibold text-white hover:bg-marca-700"
          >
            Solicitar
          </Link>
        )}
      </div>

      <div
        role="tablist"
        aria-label="Vistas de préstamos"
        className="flex gap-1 overflow-x-auto rounded-xl bg-slate-100 p-1"
      >
        {pestanas.map((opcion) => (
          <button
            key={opcion.id}
            type="button"
            role="tab"
            aria-selected={pestana.id === opcion.id}
            onClick={() => cambiarPestana(opcion.id)}
            className={[
              'whitespace-nowrap rounded-lg px-3 py-1.5 text-sm font-medium transition-colors',
              pestana.id === opcion.id
                ? 'bg-white text-slate-900 shadow-sm'
                : 'text-slate-600 hover:text-slate-900',
            ].join(' ')}
          >
            {opcion.etiqueta}
          </button>
        ))}
      </div>

      {isPending && <Cargando texto="Cargando préstamos..." />}
      {isError && <MensajeError mensaje={mensajeDeError(error)} />}

      {data && items.length === 0 && vacio && <EstadoVacio mensaje={vacio} />}

      {data && items.length > 0 && (
        <ul
          className={`divide-y divide-slate-200 overflow-hidden rounded-xl border border-slate-200 bg-white transition-opacity ${
            isFetching ? 'opacity-60' : ''
          }`}
        >
          {items.map((prestamo) => (
            <li key={prestamo.cve_prestamo}>
              <Link
                to={`/prestamos/${prestamo.cve_prestamo}`}
                className="flex items-start justify-between gap-3 px-4 py-3 hover:bg-slate-50"
              >
                <div className="min-w-0">
                  <p className="truncate text-sm font-medium text-slate-900">
                    {prestamo.bien?.nombre ?? 'Bien no disponible'}
                  </p>
                  <p className="truncate text-xs text-slate-500">
                    #{prestamo.cve_prestamo}
                    {prestamo.bien?.identificador ? ` · ${prestamo.bien.identificador}` : ''}
                    {prestamo.fecha_solicitud
                      ? ` · Solicitado el ${formatearDia(prestamo.fecha_solicitud)}`
                      : ''}
                  </p>
                  {prestamo.bien?.encargado && pestana.vista === 'solicitados' && (
                    <p className="truncate text-xs text-slate-500">
                      Encargado: {prestamo.bien.encargado.nombre}
                    </p>
                  )}
                  {prestamo.fecha_devolucion_real && (
                    <p className="truncate text-xs text-slate-500">
                      Devuelto el {formatearDia(prestamo.fecha_devolucion_real)}
                    </p>
                  )}
                  {pestana.vista !== 'solicitados' && prestamo.solicitante && (
                    <p className="truncate text-xs text-slate-500">
                      Solicita: {prestamo.solicitante.nombre}
                    </p>
                  )}
                </div>
                <InsigniaPrestamo estado={prestamo.estado_prestamo} />
              </Link>
            </li>
          ))}
        </ul>
      )}

      {!esGrupo && meta && meta.last_page > 1 && (
        <div className="flex items-center justify-between gap-2">
          <button
            type="button"
            onClick={() => setPagina((valor) => Math.max(1, valor - 1))}
            disabled={meta.current_page <= 1}
            className="rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-100 disabled:opacity-40"
          >
            Anterior
          </button>
          <p className="text-xs text-slate-500">
            Página {meta.current_page} de {meta.last_page}
          </p>
          <button
            type="button"
            onClick={() => setPagina((valor) => Math.min(meta.last_page, valor + 1))}
            disabled={meta.current_page >= meta.last_page}
            className="rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-100 disabled:opacity-40"
          >
            Siguiente
          </button>
        </div>
      )}
    </div>
  );
}
