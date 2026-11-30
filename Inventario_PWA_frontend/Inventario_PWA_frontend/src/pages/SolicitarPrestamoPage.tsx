import { useMemo, useState, type FormEvent } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ApiError, api, mensajeDeError } from '@/lib/api';
import { limpiarTexto } from '@/lib/texto';
import { Cargando, EstadoVacio, MensajeError } from '@/components/Estados';
import type { BienDisponible, Prestamo, RespuestaSimple } from '@/types/api';

/** `YYYY-MM-DD` de manana: el backend exige una fecha posterior a ahora. */
function fechaMinima(): string {
  const manana = new Date();
  manana.setDate(manana.getDate() + 1);
  return manana.toISOString().slice(0, 10);
}

export function SolicitarPrestamoPage() {
  const navegar = useNavigate();
  const queryClient = useQueryClient();

  const [busqueda, setBusqueda] = useState('');
  const [seleccionado, setSeleccionado] = useState<BienDisponible | null>(null);
  const [fecha, setFecha] = useState('');
  const [observaciones, setObservaciones] = useState('');
  const [error, setError] = useState<string | null>(null);

  const { data, isPending, isError, error: errorListado } = useQuery({
    queryKey: ['bienes-disponibles'],
    queryFn: () => api<{ data: BienDisponible[] }>('/informacion/bienes/disponibles'),
  });

  const disponibles = data?.data ?? [];

  const filtrados = useMemo(() => {
    const termino = busqueda.trim().toLowerCase();
    if (!termino) return disponibles;
    return disponibles.filter((bien) =>
      [bien.nombre, bien.no_serie, bien.nombre_marca, bien.nombre_modelo, bien.nombre_encargado]
        .filter(Boolean)
        .some((campo) => String(campo).toLowerCase().includes(termino)),
    );
  }, [disponibles, busqueda]);

  const solicitar = useMutation({
    mutationFn: (cveBien: number) =>
      api<RespuestaSimple<Prestamo>>('/prestamos', {
        method: 'POST',
        body: {
          cve_bien: cveBien,
          fecha_devolucion_pactada: fecha || null,
          observaciones: limpiarTexto(observaciones).trim() || null,
        },
      }),
    onSuccess: async (respuesta) => {
      await queryClient.invalidateQueries({ queryKey: ['prestamos'] });
      await queryClient.invalidateQueries({ queryKey: ['bienes-disponibles'] });
      navegar(`/prestamos/${respuesta.data.cve_prestamo}`, { replace: true });
    },
    onError: (fallo) => {
      if (fallo instanceof ApiError && fallo.erroresDeValidacion) {
        const primero = Object.values(fallo.erroresDeValidacion)[0]?.[0];
        setError(primero ?? fallo.message);
        return;
      }
      setError(mensajeDeError(fallo));
    },
  });

  function enviar(evento: FormEvent) {
    evento.preventDefault();
    setError(null);
    if (!seleccionado) {
      setError('Elige un bien para solicitar el préstamo.');
      return;
    }
    solicitar.mutate(seleccionado.cve_bien);
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div>
          <h1 className="text-lg font-semibold text-slate-900">Solicitar préstamo</h1>
          <p className="mt-1 text-sm text-slate-600">
            Elige un bien disponible. La solicitud queda pendiente hasta que el encargado la
            acepte.
          </p>
        </div>
        <Link to="/prestamos" className="text-sm font-medium text-marca-700 hover:underline">
          Mis préstamos
        </Link>
      </div>

      {isPending && <Cargando texto="Cargando bienes disponibles..." />}
      {isError && <MensajeError mensaje={mensajeDeError(errorListado)} />}

      {data && disponibles.length === 0 && (
        <EstadoVacio mensaje="No hay bienes disponibles para préstamo en este momento." />
      )}

      {data && disponibles.length > 0 && (
        <form onSubmit={enviar} className="space-y-4">
          <div className="space-y-2 rounded-2xl border border-slate-200 bg-white p-4">
            <label
              htmlFor="buscar-bien"
              className="block text-xs font-medium text-slate-600"
            >
              Buscar bien ({disponibles.length} disponibles)
            </label>
            <input
              id="buscar-bien"
              type="search"
              value={busqueda}
              onChange={(evento) => setBusqueda(limpiarTexto(evento.target.value))}
              placeholder="Nombre, serie, marca o encargado"
              className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
            />

            <ul className="max-h-72 divide-y divide-slate-100 overflow-y-auto rounded-lg border border-slate-200">
              {filtrados.map((bien) => {
                const activo = seleccionado?.cve_bien === bien.cve_bien;
                return (
                  <li key={bien.cve_bien}>
                    <button
                      type="button"
                      aria-pressed={activo}
                      onClick={() => setSeleccionado(bien)}
                      className={[
                        'flex w-full items-start gap-3 px-3 py-2.5 text-left transition-colors',
                        activo ? 'bg-marca-50' : 'hover:bg-slate-50',
                      ].join(' ')}
                    >
                      <span
                        aria-hidden="true"
                        className={[
                          'mt-0.5 grid size-4 shrink-0 place-items-center rounded-full border',
                          activo ? 'border-marca-500 bg-marca-500' : 'border-slate-300',
                        ].join(' ')}
                      >
                        {activo && <span className="size-1.5 rounded-full bg-white" />}
                      </span>
                      <span className="min-w-0">
                        <span className="block truncate text-sm font-medium text-slate-900">
                          {bien.nombre}
                        </span>
                        <span className="block truncate text-xs text-slate-500">
                          {[bien.no_serie, bien.nombre_marca, bien.nombre_modelo]
                            .filter(Boolean)
                            .join(' · ') || 'Sin serie ni marca'}
                        </span>
                        {bien.nombre_encargado && (
                          <span className="block truncate text-xs text-slate-500">
                            Encargado: {bien.nombre_encargado}
                          </span>
                        )}
                      </span>
                    </button>
                  </li>
                );
              })}
            </ul>

            {filtrados.length === 0 && (
              <p className="py-2 text-sm text-slate-500">
                Ningún bien coincide con «{busqueda}».
              </p>
            )}
          </div>

          <div className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4">
            <div>
              <label htmlFor="fecha" className="mb-1 block text-xs font-medium text-slate-600">
                Fecha de devolución pactada (opcional)
              </label>
              <input
                id="fecha"
                type="date"
                min={fechaMinima()}
                value={fecha}
                onChange={(evento) => setFecha(evento.target.value)}
                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
              />
            </div>

            <div>
              <label
                htmlFor="observaciones"
                className="mb-1 block text-xs font-medium text-slate-600"
              >
                Motivo del préstamo (opcional)
              </label>
              <textarea
                id="observaciones"
                rows={2}
                maxLength={500}
                value={observaciones}
                onChange={(evento) => setObservaciones(limpiarTexto(evento.target.value))}
                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
              />
              <div className="mt-1 flex items-center justify-between gap-2">
                <p className="text-xs text-slate-400">
                  Solo letras, números y puntuación básica.
                </p>
                <p className="shrink-0 text-xs text-slate-400">{observaciones.length}/500</p>
              </div>
            </div>
          </div>

          {error && <MensajeError mensaje={error} />}

          <button
            type="submit"
            disabled={solicitar.isPending || !seleccionado}
            className="w-full rounded-lg bg-marca-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-marca-700 disabled:opacity-50"
          >
            {solicitar.isPending ? 'Enviando solicitud...' : 'Enviar solicitud'}
          </button>
        </form>
      )}
    </div>
  );
}
