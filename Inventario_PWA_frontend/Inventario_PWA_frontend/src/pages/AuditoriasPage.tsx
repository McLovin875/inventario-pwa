import { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api, mensajeDeError } from '@/lib/api';
import { Cargando, EstadoVacio, MensajeError } from '@/components/Estados';
import { useAuditoriaStore } from '@/stores/auditoria';
import { useAuthStore } from '@/stores/auth';
import type { Auditoria, Paginado, RespuestaSimple } from '@/types/api';

export function AuditoriasPage() {
  const navegar = useNavigate();
  const queryClient = useQueryClient();
  const iniciar = useAuditoriaStore((estado) => estado.iniciar);
  const rol = useAuthStore((estado) => estado.sesion?.rol);

  const [mostrarFormulario, setMostrarFormulario] = useState(false);
  const [observaciones, setObservaciones] = useState('');
  const [error, setError] = useState<string | null>(null);

  const { data, isPending, isError, error: errorListado } = useQuery({
    queryKey: ['auditorias', rol],
    queryFn: () =>
      api<Paginado<Auditoria>>(
        rol === 'Profesor' ? '/profesor/auditoria?per_page=50' : '/auditorias?per_page=50',
      ),
    enabled: Boolean(rol),
  });

  const crear = useMutation({
    mutationFn: (texto: string) =>
      api<RespuestaSimple<Auditoria>>('/auditorias', {
        method: 'POST',
        body: texto.trim() ? { observaciones_generales: texto.trim() } : {},
      }),
    onSuccess: async (respuesta) => {
      iniciar(respuesta.data);
      await queryClient.invalidateQueries({ queryKey: ['auditorias'] });
      navegar(`/auditorias/${respuesta.data.cve_auditoria}`);
    },
    onError: (fallo) => setError(mensajeDeError(fallo)),
  });

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between gap-2">
        <h1 className="text-lg font-semibold text-slate-900">Auditorias</h1>
        <button
          type="button"
          onClick={() => setMostrarFormulario((valor) => !valor)}
          className="rounded-lg bg-marca-500 px-3 py-1.5 text-sm font-semibold text-white hover:bg-marca-700"
        >
          {mostrarFormulario ? 'Cancelar' : 'Nueva'}
        </button>
      </div>

      {mostrarFormulario && (
        <form
          onSubmit={(evento) => {
            evento.preventDefault();
            setError(null);
            crear.mutate(observaciones);
          }}
          className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4"
        >
          <div>
            <label
              htmlFor="observaciones-generales"
              className="mb-1 block text-xs font-medium text-slate-600"
            >
              Observaciones generales (opcional)
            </label>
            <textarea
              id="observaciones-generales"
              value={observaciones}
              rows={2}
              onChange={(evento) => setObservaciones(evento.target.value)}
              className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
            />
          </div>
          {error && <MensajeError mensaje={error} />}
          <button
            type="submit"
            disabled={crear.isPending}
            className="w-full rounded-lg bg-marca-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-marca-700 disabled:opacity-60"
          >
            {crear.isPending ? 'Creando...' : 'Crear auditoria'}
          </button>
        </form>
      )}

      {isPending && <Cargando texto="Cargando auditorias..." />}
      {isError && <MensajeError mensaje={mensajeDeError(errorListado)} />}

      {data && data.data.length === 0 && (
        <EstadoVacio mensaje="Todavia no hay auditorias registradas." />
      )}

      {data && data.data.length > 0 && (
        <ul className="divide-y divide-slate-200 overflow-hidden rounded-xl border border-slate-200 bg-white">
          {data.data.map((auditoria) => (
            <li key={auditoria.cve_auditoria}>
              <Link
                to={`/auditorias/${auditoria.cve_auditoria}`}
                className="flex items-center justify-between gap-3 px-4 py-3 hover:bg-slate-50"
              >
                <div className="min-w-0">
                  <p className="truncate text-sm font-medium text-slate-900">
                    Auditoria #{auditoria.cve_auditoria}
                  </p>
                  <p className="truncate text-xs text-slate-500">
                    {auditoria.fecha_auditoria}
                    {auditoria.auditor ? ` - ${auditoria.auditor.nombre}` : ''}
                  </p>
                </div>
                <span className="shrink-0 text-xs font-semibold text-slate-600">
                  {auditoria.total_detalles ?? 0} bienes
                </span>
              </Link>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
