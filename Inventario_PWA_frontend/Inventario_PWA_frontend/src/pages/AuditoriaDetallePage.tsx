import { Link, useParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { api, mensajeDeError } from '@/lib/api';
import { Cargando, EstadoVacio, MensajeError } from '@/components/Estados';
import { InsigniaEstado } from '@/components/InsigniaEstado';
import { useAuditoriaStore } from '@/stores/auditoria';
import type { Auditoria, RespuestaSimple } from '@/types/api';

export function AuditoriaDetallePage() {
  const { cveAuditoria } = useParams<{ cveAuditoria: string }>();
  const version = useAuditoriaStore((estado) => estado.version);

  const { data, isPending, isError, error } = useQuery({
    queryKey: ['auditoria', cveAuditoria, version],
    queryFn: () => api<RespuestaSimple<Auditoria>>(`/auditorias/${cveAuditoria}`),
    enabled: Boolean(cveAuditoria),
  });

  if (!cveAuditoria) return <MensajeError mensaje="Auditoria no especificada." />;
  if (isPending) return <Cargando texto="Cargando auditoria..." />;
  if (isError) return <MensajeError mensaje={mensajeDeError(error)} />;

  const auditoria = data?.data;
  if (!auditoria) return <MensajeError mensaje="No se encontro la auditoria." />;

  const detalles = auditoria.detalles ?? [];
  const discrepancias = detalles.filter((detalle) => !detalle.coincide_estado).length;

  return (
    <div className="space-y-4">
      <Link to="/auditorias" className="text-sm font-medium text-marca-700 hover:underline">
        Volver a auditorias
      </Link>

      <div className="rounded-2xl border border-slate-200 bg-white p-4">
        <div className="flex items-start justify-between gap-3">
          <div>
            <h1 className="text-lg font-semibold text-slate-900">
              Auditoria #{auditoria.cve_auditoria}
            </h1>
            <p className="text-xs text-slate-500">{auditoria.fecha_auditoria}</p>
          </div>
          <span className="shrink-0 rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-700">
            {detalles.length} bienes
          </span>
        </div>

        {auditoria.observaciones_generales && (
          <p className="mt-3 text-sm text-slate-600">{auditoria.observaciones_generales}</p>
        )}

        {discrepancias > 0 && (
          <p className="mt-3 rounded-lg bg-rose-50 px-3 py-2 text-xs text-rose-700">
            {discrepancias} bien(es) con estado fisico distinto al registrado.
          </p>
        )}

        <Link
          to={`/escaner?auditoria=${auditoria.cve_auditoria}`}
          className="mt-4 block w-full rounded-lg bg-marca-500 px-4 py-2.5 text-center text-sm font-semibold text-white hover:bg-marca-700"
        >
          Escanear y registrar bienes
        </Link>
      </div>

      {detalles.length === 0 ? (
        <EstadoVacio mensaje="Todavia no se han escaneado bienes en esta auditoria." />
      ) : (
        <ul className="divide-y divide-slate-200 overflow-hidden rounded-xl border border-slate-200 bg-white">
          {detalles.map((detalle) => (
            <li
              key={detalle.cve_auditoria_det}
              className={`px-4 py-3 ${detalle.coincide_estado ? '' : 'bg-rose-50/50'}`}
            >
              <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                  <p className="truncate text-sm font-medium text-slate-900">
                    {detalle.bien.nombre}
                  </p>
                  <p className="truncate text-xs text-slate-500">
                    {detalle.bien.identificador ?? `#${detalle.bien.cve_bien}`}
                    {detalle.observaciones_evidencia
                      ? ` - ${detalle.observaciones_evidencia}`
                      : ''}
                  </p>
                </div>
                <InsigniaEstado estado={detalle.bien.estado_fisico} />
              </div>
              {!detalle.coincide_estado && (
                <p className="mt-1 text-xs font-medium text-rose-700">
                  Encontrado como {detalle.estado_encontrado ?? 'sin estado'}
                </p>
              )}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
