import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api, apiBlob, descargarBlob, mensajeDeError } from '@/lib/api';
import { Cargando, EstadoVacio, MensajeError } from '@/components/Estados';

interface Respaldo {
  cve_respaldo: number;
  nombre_archivo: string;
  tamano_bytes: number;
  fecha_creacion: string;
  creado_por: string | null;
}

function tamano(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

export function RespaldosAdmin() {
  const queryClient = useQueryClient();
  const [error, setError] = useState<string | null>(null);
  const [mensaje, setMensaje] = useState<string | null>(null);

  const respaldos = useQuery({
    queryKey: ['respaldos'],
    queryFn: () => api<{ data: Respaldo[] }>('/administracion/respaldos'),
  });

  const crear = useMutation({
    mutationFn: () => api('/administracion/respaldos', { method: 'POST' }),
    onSuccess: async () => {
      setMensaje('Respaldo creado');
      await queryClient.invalidateQueries({ queryKey: ['respaldos'] });
    },
    onError: (fallo) => setError(mensajeDeError(fallo)),
  });

  const restaurar = useMutation({
    mutationFn: (id: number) =>
      api(`/administracion/respaldos/${id}/restaurar`, {
        method: 'POST',
        body: { confirmar: true },
      }),
    onSuccess: async () => {
      setMensaje('Respaldo restaurado');
      await queryClient.invalidateQueries();
    },
    onError: (fallo) => setError(mensajeDeError(fallo)),
  });

  async function descargar(fila: Respaldo) {
    setError(null);
    setMensaje(null);
    try {
      const blob = await apiBlob(`/administracion/respaldos/${fila.cve_respaldo}/descargar`);
      descargarBlob(blob, fila.nombre_archivo);
    } catch (fallo) {
      setError(mensajeDeError(fallo));
    }
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 className="text-sm font-semibold text-slate-900">Respaldos de la base de datos</h2>
          <p className="text-xs text-slate-500">Copia completa en SQL; restaurar reemplaza los datos actuales.</p>
        </div>
        <button
          type="button"
          onClick={() => {
            setError(null);
            setMensaje(null);
            crear.mutate();
          }}
          disabled={crear.isPending}
          className="rounded-lg bg-marca-500 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60"
        >
          {crear.isPending ? 'Generando…' : 'Crear respaldo'}
        </button>
      </div>

      {error && <MensajeError mensaje={error} />}
      {mensaje && <p className="rounded-lg bg-emerald-50 px-3 py-2 text-xs text-emerald-800">{mensaje}</p>}
      {respaldos.isPending && <Cargando texto="Cargando respaldos..." />}
      {respaldos.isError && <MensajeError mensaje={mensajeDeError(respaldos.error)} />}
      {respaldos.isSuccess && (respaldos.data?.data.length ?? 0) === 0 && (
        <EstadoVacio mensaje="Todavía no hay respaldos." />
      )}

      {(respaldos.data?.data.length ?? 0) > 0 && (
        <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
              <tr>
                <th className="px-3 py-2">Archivo</th>
                <th className="px-3 py-2">Tamaño</th>
                <th className="px-3 py-2">Fecha</th>
                <th className="px-3 py-2">Creado por</th>
                <th className="px-3 py-2">Acciones</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {respaldos.data?.data.map((fila) => (
                <tr key={fila.cve_respaldo}>
                  <td className="px-3 py-2 font-medium text-slate-900">{fila.nombre_archivo}</td>
                  <td className="px-3 py-2 text-slate-700">{tamano(fila.tamano_bytes)}</td>
                  <td className="px-3 py-2 text-slate-700">{new Date(fila.fecha_creacion).toLocaleString('es-MX')}</td>
                  <td className="px-3 py-2 text-slate-700">{fila.creado_por ?? '—'}</td>
                  <td className="flex flex-wrap gap-2 px-3 py-2">
                    <button
                      type="button"
                      onClick={() => void descargar(fila)}
                      className="rounded-lg border border-slate-300 px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                    >
                      Descargar
                    </button>
                    <button
                      type="button"
                      onClick={() => {
                        if (!window.confirm(`¿Restaurar ${fila.nombre_archivo}? Se reemplazarán los datos actuales.`)) return;
                        setError(null);
                        setMensaje(null);
                        restaurar.mutate(fila.cve_respaldo);
                      }}
                      disabled={restaurar.isPending}
                      className="rounded-lg border border-rose-300 px-2 py-1 text-xs font-medium text-rose-700 hover:bg-rose-50 disabled:opacity-60"
                    >
                      Restaurar
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}
