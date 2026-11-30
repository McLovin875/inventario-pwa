import { useState, type ReactNode } from 'react';
import { useQuery } from '@tanstack/react-query';
import {
  Bar,
  BarChart,
  CartesianGrid,
  ResponsiveContainer,
  Tooltip,
  XAxis,
  YAxis,
} from 'recharts';
import { api, apiPdf, descargarBlob, mensajeDeError } from '@/lib/api';
import { Cargando, EstadoVacio, MensajeError } from '@/components/Estados';

type Seccion =
  | 'resumen'
  | 'prestamos'
  | 'bajas'
  | 'mantenimiento'
  | 'trazabilidad'
  | 'resguardo'
  | 'movimiento';

interface Conteo {
  estado_fisico?: string;
  estado_prestamo?: string;
  total: number | string;
}

interface ValorAula {
  cve_aula: number;
  nombre_aula: string;
  total_bienes: number | string;
  valor_total: number | string | null;
}

interface PrestamoNoDevuelto {
  cve_prestamo: number;
  fecha_solicitud: string;
  fecha_devolucion_pactada: string | null;
  estado_prestamo: string;
  nombre_bien: string;
  no_serie: string | null;
  persona_nombre: string;
  apellido_paterno: string;
  apellido_materno: string | null;
  nombre_aula: string | null;
}

interface BienReporte {
  cve_bien: number;
  descripcion_bien: string;
  no_serie: string | null;
  estado_fisico: string;
  ultima_ubicacion?: string | null;
  ubicacion_actual?: string | null;
  fecha_alta?: string | null;
  costo_unitario?: number | string | null;
  nombre_modelo?: string | null;
  nombre_marca?: string | null;
}

interface Encabezado {
  nombre?: string;
  apellido_paterno?: string;
  apellido_materno?: string;
  puesto?: string;
  adscripcion?: string;
  numero_resguardo?: string | null;
  fecha_generacion?: string | null;
}

interface Trazabilidad {
  bien: { nombre: string; no_serie: string | null; aula_actual: string | null; estado_fisico: string };
  total_movimientos: number | string;
  historial: Array<{
    fecha: string;
    tipo_movimiento: string;
    responsable: string;
    observaciones: string | null;
  }>;
}

interface MovimientoInterno {
  encabezado: Record<string, string | null>;
  relacion_bienes: Array<Record<string, string | null>>;
}

interface ColumnaPdf {
  clave: string;
  etiqueta: string;
}

interface DatosPdf {
  titulo: string;
  columnas: ColumnaPdf[];
  filas: Record<string, unknown>[];
}

function datosPdf(
  titulo: string,
  nombres: string[],
  valores: Array<Array<string | number | null | undefined>>,
): DatosPdf {
  return {
    titulo,
    columnas: nombres.map((nombre) => ({ clave: nombre, etiqueta: nombre })),
    filas: valores.map((fila) =>
      Object.fromEntries(nombres.map((nombre, indice) => [nombre, fila[indice] ?? ''])),
    ),
  };
}

const PESTANAS: Array<{ id: Seccion; etiqueta: string }> = [
  { id: 'resumen', etiqueta: 'Resumen' },
  { id: 'prestamos', etiqueta: 'Préstamos vigentes' },
  { id: 'bajas', etiqueta: 'Bajas' },
  { id: 'mantenimiento', etiqueta: 'Mantenimiento' },
  { id: 'trazabilidad', etiqueta: 'Trazabilidad' },
  { id: 'resguardo', etiqueta: 'Resguardo' },
  { id: 'movimiento', etiqueta: 'Movimiento interno' },
];

function Tabla({ cabeceras, filas }: { cabeceras: string[]; filas: ReactNode[][] }) {
  if (filas.length === 0) return <EstadoVacio mensaje="No hay datos para este reporte." />;

  return (
    <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
      <table className="w-full text-left text-sm">
        <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
          <tr>
            {cabeceras.map((cabecera) => (
              <th key={cabecera} className="px-3 py-2 font-semibold">
                {cabecera}
              </th>
            ))}
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {filas.map((fila, indice) => (
            <tr key={indice} className="align-top">
              {fila.map((celda, columna) => (
                <td key={columna} className="px-3 py-2 text-slate-700">
                  {celda ?? '—'}
                </td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function Panel({ titulo, children }: { titulo: string; children: ReactNode }) {
  return (
    <section className="space-y-2">
      <h2 className="text-sm font-semibold text-slate-900">{titulo}</h2>
      {children}
    </section>
  );
}

export function ReportesPage() {
  const [seccion, setSeccion] = useState<Seccion>('resumen');
  const [idBien, setIdBien] = useState('');
  const [idPersona, setIdPersona] = useState('');
  const [idPrestamo, setIdPrestamo] = useState('');
  const [generandoPdf, setGenerandoPdf] = useState(false);
  const [errorPdf, setErrorPdf] = useState<string | null>(null);

  const fisico = useQuery({
    queryKey: ['reportes', 'estado-fisico'],
    queryFn: () => api<{ data: Conteo[] }>('/reportes/estadisticas/estado-fisico'),
    enabled: seccion === 'resumen',
  });
  const prestamoEstado = useQuery({
    queryKey: ['reportes', 'estado-prestamo'],
    queryFn: () => api<{ data: Conteo[] }>('/reportes/estadisticas/estado-prestamo'),
    enabled: seccion === 'resumen',
  });
  const valorAula = useQuery({
    queryKey: ['reportes', 'valor-por-aula'],
    queryFn: () => api<{ data: ValorAula[] }>('/reportes/estadisticas/valor-por-aula'),
    enabled: seccion === 'resumen',
  });
  const vigentes = useQuery({
    queryKey: ['reportes', 'prestamos-no-devueltos'],
    queryFn: () => api<{ data: PrestamoNoDevuelto[] }>('/reportes/prestamos/no-devueltos'),
    enabled: seccion === 'prestamos',
  });
  const bajas = useQuery({
    queryKey: ['reportes', 'bajas'],
    queryFn: () => api<{ data: BienReporte[] }>('/reportes/inventario/bajas'),
    enabled: seccion === 'bajas',
  });
  const mantenimiento = useQuery({
    queryKey: ['reportes', 'mantenimiento'],
    queryFn: () => api<{ data: BienReporte[] }>('/reportes/inventario/mantenimiento'),
    enabled: seccion === 'mantenimiento',
  });

  const cveBien = Number(idBien);
  const trazabilidad = useQuery({
    queryKey: ['reportes', 'trazabilidad', cveBien],
    queryFn: () => api<{ data: Trazabilidad }>(`/reportes/trazabilidad/${cveBien}`),
    enabled: seccion === 'trazabilidad' && Number.isInteger(cveBien) && cveBien > 0,
  });

  const cvePersona = Number(idPersona);
  const resguardo = useQuery({
    queryKey: ['reportes', 'resguardo', cvePersona],
    queryFn: async () => {
      const [encabezado, bienes] = await Promise.all([
        api<{ data: Encabezado }>(`/reportes/encabezado/${cvePersona}`),
        api<{ data: BienReporte[] }>(`/reportes/resguardo-individual/${cvePersona}`),
      ]);
      return { encabezado: encabezado.data, bienes: bienes.data };
    },
    enabled: seccion === 'resguardo' && Number.isInteger(cvePersona) && cvePersona > 0,
  });

  const cvePrestamo = Number(idPrestamo);
  const movimiento = useQuery({
    queryKey: ['reportes', 'movimiento', cvePrestamo],
    queryFn: () => api<{ data: MovimientoInterno }>(`/reportes/movimiento-interno/${cvePrestamo}`),
    enabled: seccion === 'movimiento' && Number.isInteger(cvePrestamo) && cvePrestamo > 0,
  });

  const consultas = { resumen: [fisico, prestamoEstado, valorAula], prestamos: [vigentes], bajas: [bajas], mantenimiento: [mantenimiento], trazabilidad: [trazabilidad], resguardo: [resguardo], movimiento: [movimiento] };
  const cargando = consultas[seccion].some((consulta) => consulta.isPending);
  const fallo = consultas[seccion].find((consulta) => consulta.isError);

  const datosParaPdf = (): DatosPdf | null => {
    switch (seccion) {
      case 'resumen': {
        const filas = valorAula.data?.data ?? [];
        if (filas.length === 0) return null;
        return datosPdf('Valor de bienes por aula', ['Aula', 'Bienes', 'Valor total'],
          filas.map((fila) => [fila.nombre_aula, fila.total_bienes, fila.valor_total]));
      }
      case 'prestamos': {
        const filas = vigentes.data?.data ?? [];
        if (filas.length === 0) return null;
        return datosPdf('Préstamos vigentes',
          ['Solicitud', 'Bien', 'Solicitante', 'Aula', 'Devolución', 'Estado'],
          filas.map((fila) => [
            fila.fecha_solicitud,
            fila.nombre_bien,
            `${fila.persona_nombre} ${fila.apellido_paterno} ${fila.apellido_materno ?? ''}`.trim(),
            fila.nombre_aula,
            fila.fecha_devolucion_pactada,
            fila.estado_prestamo,
          ]));
      }
      case 'bajas':
      case 'mantenimiento': {
        const filas = (seccion === 'bajas' ? bajas.data?.data : mantenimiento.data?.data) ?? [];
        if (filas.length === 0) return null;
        return datosPdf(seccion === 'bajas' ? 'Bajas de inventario' : 'Bienes en mantenimiento',
          ['Bien', 'No. serie', 'Estado', 'Ubicación', 'Fecha alta'],
          filas.map((fila) => [
            fila.descripcion_bien,
            fila.no_serie,
            fila.estado_fisico,
            fila.ultima_ubicacion ?? fila.ubicacion_actual,
            fila.fecha_alta,
          ]));
      }
      case 'trazabilidad': {
        const filas = trazabilidad.data?.data.historial ?? [];
        if (filas.length === 0) return null;
        return datosPdf(`Trazabilidad del bien #${cveBien}`,
          ['Fecha', 'Movimiento', 'Responsable', 'Observaciones'],
          filas.map((fila) => [fila.fecha, fila.tipo_movimiento, fila.responsable, fila.observaciones]));
      }
      case 'resguardo': {
        const filas = resguardo.data?.bienes ?? [];
        if (filas.length === 0) return null;
        return datosPdf(`Resguardo - ${cvePersona}`,
          ['Bien', 'No. serie', 'Modelo', 'Marca', 'Estado', 'Costo'],
          filas.map((fila) => [
            fila.descripcion_bien,
            fila.no_serie,
            fila.nombre_modelo,
            fila.nombre_marca,
            fila.estado_fisico,
            fila.costo_unitario,
          ]));
      }
      case 'movimiento': {
        const filas = movimiento.data?.data.relacion_bienes ?? [];
        if (filas.length === 0) return null;
        return datosPdf(`Movimiento interno #${cvePrestamo}`,
          ['No. inventario', 'Descripción', 'Modelo', 'No. serie', 'Ubicación'],
          filas.map((fila) => [
            fila.no_inventario,
            fila.descripcion,
            fila.modelo,
            fila.no_serie,
            fila.ubicacion,
          ]));
      }
    }
  };

  const datos = datosParaPdf();

  async function exportarPdf() {
    if (!datos) return;
    setGenerandoPdf(true);
    setErrorPdf(null);
    try {
      const blob = await apiPdf('/reportes/pdf', datos);
      descargarBlob(blob, 'reporte-inventario.pdf');
    } catch (error) {
      setErrorPdf(mensajeDeError(error));
    } finally {
      setGenerandoPdf(false);
    }
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div>
          <h1 className="text-lg font-semibold text-slate-900">Reportes</h1>
          <p className="text-xs text-slate-500">
            Consultas sobre el inventario, préstamos y movimientos.
          </p>
        </div>
        {datos && (
          <button
            type="button"
            onClick={() => void exportarPdf()}
            disabled={generandoPdf}
            className="rounded-lg bg-marca-500 px-3 py-1.5 text-sm font-semibold text-white hover:bg-marca-700 disabled:opacity-60"
          >
            {generandoPdf ? 'Generando…' : 'Descargar PDF'}
          </button>
        )}
      </div>
      {errorPdf && <MensajeError mensaje={errorPdf} />}

      <div role="tablist" aria-label="Reportes" className="flex gap-1 overflow-x-auto rounded-xl bg-slate-100 p-1">
        {PESTANAS.map((opcion) => (
          <button
            key={opcion.id}
            type="button"
            role="tab"
            aria-selected={seccion === opcion.id}
            onClick={() => setSeccion(opcion.id)}
            className={[
              'whitespace-nowrap rounded-lg px-3 py-1.5 text-sm font-medium transition-colors',
              seccion === opcion.id
                ? 'bg-white text-slate-900 shadow-sm'
                : 'text-slate-600 hover:text-slate-900',
            ].join(' ')}
          >
            {opcion.etiqueta}
          </button>
        ))}
      </div>

      {(seccion === 'trazabilidad' || seccion === 'resguardo' || seccion === 'movimiento') && (
        <form
          onSubmit={(evento) => evento.preventDefault()}
          className="flex items-end gap-2 rounded-xl border border-slate-200 bg-white p-3"
        >
          <label className="flex-1 text-xs font-medium text-slate-600">
            {seccion === 'trazabilidad'
              ? 'Clave del bien'
              : seccion === 'resguardo'
                ? 'Clave de la persona'
                : 'Clave del préstamo'}
            <input
              type="number"
              min="1"
              value={
                seccion === 'trazabilidad' ? idBien : seccion === 'resguardo' ? idPersona : idPrestamo
              }
              onChange={(evento) => {
                if (seccion === 'trazabilidad') setIdBien(evento.target.value);
                else if (seccion === 'resguardo') setIdPersona(evento.target.value);
                else setIdPrestamo(evento.target.value);
              }}
              className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
            />
          </label>
        </form>
      )}

      {cargando && <Cargando texto="Cargando reporte..." />}
      {fallo && <MensajeError mensaje={mensajeDeError(fallo.error)} />}

      {!cargando && !fallo && seccion === 'resumen' && (
        <div className="space-y-5">
          <Panel titulo="Estado físico">
            <Tabla
              cabeceras={['Estado', 'Bienes']}
              filas={(fisico.data?.data ?? []).map((fila) => [fila.estado_fisico ?? '—', fila.total])}
            />
          </Panel>
          <Panel titulo="Estado de préstamo">
            <Tabla
              cabeceras={['Estado', 'Bienes']}
              filas={(prestamoEstado.data?.data ?? []).map((fila) => [fila.estado_prestamo ?? '—', fila.total])}
            />
          </Panel>
          <Panel titulo="Valor por aula">
            <Tabla
              cabeceras={['Aula', 'Bienes', 'Valor total']}
              filas={(valorAula.data?.data ?? []).map((fila) => [
                fila.nombre_aula,
                fila.total_bienes,
                Number(fila.valor_total ?? 0).toLocaleString('es-MX', {
                  style: 'currency',
                  currency: 'MXN',
                }),
              ])}
            />
            {(valorAula.data?.data ?? []).length > 0 && (
              <div className="h-60 rounded-xl border border-slate-200 bg-white p-3">
                <ResponsiveContainer width="100%" height="100%">
                  <BarChart data={valorAula.data?.data ?? []}>
                    <CartesianGrid strokeDasharray="3 3" />
                    <XAxis dataKey="nombre_aula" fontSize={11} />
                    <YAxis fontSize={11} />
                    <Tooltip />
                    <Bar dataKey="valor_total" fill="#0f766e" />
                  </BarChart>
                </ResponsiveContainer>
              </div>
            )}
          </Panel>
        </div>
      )}

      {!cargando && !fallo && seccion === 'prestamos' && (
        <Tabla
          cabeceras={['Solicitud', 'Bien', 'Solicitante', 'Aula', 'Devolución', 'Estado']}
          filas={(vigentes.data?.data ?? []).map((fila) => [
            fila.fecha_solicitud,
            fila.nombre_bien,
            `${fila.persona_nombre} ${fila.apellido_paterno} ${fila.apellido_materno ?? ''}`.trim(),
            fila.nombre_aula,
            fila.fecha_devolucion_pactada,
            fila.estado_prestamo,
          ])}
        />
      )}

      {(seccion === 'bajas' || seccion === 'mantenimiento') && !cargando && !fallo && (
        <Tabla
          cabeceras={['Bien', 'No. serie', 'Estado', 'Ubicación', 'Fecha alta']}
          filas={((seccion === 'bajas' ? bajas.data?.data : mantenimiento.data?.data) ?? []).map(
            (fila) => [
              fila.descripcion_bien,
              fila.no_serie,
              fila.estado_fisico,
              fila.ultima_ubicacion ?? fila.ubicacion_actual,
              fila.fecha_alta,
            ],
          )}
        />
      )}

      {!cargando && !fallo && seccion === 'trazabilidad' && trazabilidad.data && (
        <div className="space-y-3">
          <div className="rounded-xl border border-slate-200 bg-white p-4 text-sm">
            <p className="font-semibold text-slate-900">{trazabilidad.data.data.bien.nombre}</p>
            <p className="text-xs text-slate-500">
              {trazabilidad.data.data.bien.no_serie ?? `#${cveBien}`} — {trazabilidad.data.data.bien.aula_actual}
            </p>
            <p className="mt-2 text-xs text-slate-600">
              {trazabilidad.data.data.total_movimientos} movimientos registrados
            </p>
          </div>
          <Tabla
            cabeceras={['Fecha', 'Movimiento', 'Responsable', 'Observaciones']}
            filas={trazabilidad.data.data.historial.map((fila) => [
              fila.fecha,
              fila.tipo_movimiento,
              fila.responsable,
              fila.observaciones,
            ])}
          />
        </div>
      )}

      {!cargando && !fallo && seccion === 'resguardo' && resguardo.data && (
        <div className="space-y-3">
          <div className="rounded-xl border border-slate-200 bg-white p-4 text-sm">
            <p className="font-semibold text-slate-900">
              {resguardo.data.encabezado.nombre} {resguardo.data.encabezado.apellido_paterno}{' '}
              {resguardo.data.encabezado.apellido_materno}
            </p>
            <p className="text-xs text-slate-500">
              {resguardo.data.encabezado.puesto ?? '—'} · {resguardo.data.encabezado.adscripcion ?? '—'}
              {resguardo.data.encabezado.numero_resguardo
                ? ` · Resguardo ${resguardo.data.encabezado.numero_resguardo}`
                : ''}
            </p>
          </div>
          <Tabla
            cabeceras={['Bien', 'No. serie', 'Modelo', 'Marca', 'Estado', 'Costo']}
            filas={resguardo.data.bienes.map((fila) => [
              fila.descripcion_bien,
              fila.no_serie,
              fila.nombre_modelo,
              fila.nombre_marca,
              fila.estado_fisico,
              fila.costo_unitario,
            ])}
          />
        </div>
      )}

      {!cargando && !fallo && seccion === 'movimiento' && movimiento.data && (
        <div className="space-y-3">
          <div className="rounded-xl border border-slate-200 bg-white p-4 text-xs text-slate-600">
            {Object.entries(movimiento.data.data.encabezado)
              .filter(([, valor]) => valor)
              .map(([clave, valor]) => (
                <p key={clave} className="py-0.5">
                  <span className="font-semibold capitalize">{clave.replaceAll('_', ' ')}:</span>{' '}
                  {valor}
                </p>
              ))}
          </div>
          <Tabla
            cabeceras={['Bien', 'Descripción', 'Modelo', 'No. serie', 'Ubicación']}
            filas={movimiento.data.data.relacion_bienes.map((fila, indice) => [
              fila.no_inventario ?? indice + 1,
              fila.descripcion,
              fila.modelo,
              fila.no_serie,
              fila.ubicacion,
            ])}
          />
        </div>
      )}
    </div>
  );
}
