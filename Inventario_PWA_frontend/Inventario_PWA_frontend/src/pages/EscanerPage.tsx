import { useCallback, useEffect, useRef, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { Html5Qrcode } from 'html5-qrcode';
import { useQueryClient } from '@tanstack/react-query';
import { api, mensajeDeError } from '@/lib/api';
import { MensajeError } from '@/components/Estados';
import { InsigniaEstado } from '@/components/InsigniaEstado';
import { useAuditoriaStore } from '@/stores/auditoria';
import type { Bien, EstadoFisico, RespuestaPorCodigo } from '@/types/api';

const ID_CONTENEDOR = 'lector-qr';

type EstadoCamara = 'inactivo' | 'iniciando' | 'activo' | 'error';

export function EscanerPage() {
  const navegar = useNavigate();
  const queryClient = useQueryClient();
  const [parametros] = useSearchParams();
  const cveAuditoria = parametros.get('auditoria');

  const marcarCambio = useAuditoriaStore((estado) => estado.marcarCambio);

  const [estadoCamara, setEstadoCamara] = useState<EstadoCamara>('inactivo');
  const [errorCamara, setErrorCamara] = useState<string | null>(null);
  const [errorLectura, setErrorLectura] = useState<string | null>(null);
  const [bienEncontrado, setBienEncontrado] = useState<Bien | null>(null);
  const [estadoEncontrado, setEstadoEncontrado] = useState<EstadoFisico>('bueno');
  const [observaciones, setObservaciones] = useState('');
  const [registrando, setRegistrando] = useState(false);
  const [registrado, setRegistrado] = useState<string | null>(null);
  const [aula, setAula] = useState('');
  const [codigoManual, setCodigoManual] = useState('');
  const [nfcDisponible, setNfcDisponible] = useState(false);
  const [nfcError, setNfcError] = useState<string | null>(null);

  useEffect(() => {
    setNfcDisponible('NDEFReader' in window);
  }, []);

  const escanerRef = useRef<Html5Qrcode | null>(null);
  const deteniendoRef = useRef(false);

  const detener = useCallback(async () => {
    const escaner = escanerRef.current;
    if (!escaner || deteniendoRef.current) return;
    deteniendoRef.current = true;
    try {
      await escaner.stop();
      escaner.clear();
    } catch {
      // Ya estaba detenido o el contenedor se desmonto.
    } finally {
      escanerRef.current = null;
      deteniendoRef.current = false;
      setEstadoCamara('inactivo');
    }
  }, []);

  const alLeerCodigo = useCallback(
    async (texto: string) => {
      await detener();
      setErrorLectura(null);
      try {
        const respuesta = await api<RespuestaPorCodigo>(
          `/bienes/por-codigo/${encodeURIComponent(texto.trim())}${aula ? `?cve_aula=${encodeURIComponent(aula)}` : ''}`,
        );
        setBienEncontrado(respuesta.data);
        setEstadoEncontrado(respuesta.data.estado_fisico);
        setObservaciones('');
        setRegistrado(null);
      } catch (error) {
        setErrorLectura(mensajeDeError(error));
      }
    },
    [detener, aula],
  );

  async function leerNfc() {
    setNfcError(null);
    try {
      const ConstructorNfc = (
        window as unknown as {
          NDEFReader?: new () => {
            scan: () => Promise<void>;
            addEventListener: (
              tipo: string,
              callback: (evento: { data?: { records?: Array<{ data?: unknown }> } }) => void,
            ) => void;
          };
        }
      ).NDEFReader;

      if (!ConstructorNfc) {
        setNfcError('Este navegador no soporta NFC. Usa Chrome en Android con HTTPS.');
        return;
      }

      const lector = new ConstructorNfc();
      lector.addEventListener('reading', (evento) => {
        const texto = String(evento.data?.records?.[0]?.data ?? '').trim();
        if (texto) void alLeerCodigo(texto);
      });
      await lector.scan();
    } catch (error) {
      setNfcError(error instanceof Error ? error.message : 'No se pudo leer la etiqueta NFC.');
    }
  }

  async function encenderCamara() {
    setErrorCamara(null);
    setErrorLectura(null);
    setBienEncontrado(null);
    setEstadoCamara('iniciando');

    try {
      const escaner = new Html5Qrcode(ID_CONTENEDOR, { verbose: false });
      escanerRef.current = escaner;
      await escaner.start(
        { facingMode: 'environment' },
        { fps: 10, qrbox: { width: 250, height: 250 } },
        (texto) => {
          void alLeerCodigo(texto);
        },
        () => {
          // Frames sin lectura: se ignoran a proposito.
        },
      );
      setEstadoCamara('activo');
    } catch (error) {
      escanerRef.current = null;
      setEstadoCamara('error');
      setErrorCamara(
        error instanceof Error && error.message
          ? error.message
          : 'No se pudo abrir la camara. Revisa los permisos del navegador.',
      );
    }
  }

  useEffect(() => {
    return () => {
      void detener();
    };
  }, [detener]);

  async function registrarEnAuditoria() {
    if (!bienEncontrado || !cveAuditoria) return;

    setRegistrando(true);
    setErrorLectura(null);
    try {
      await api(`/auditorias/${cveAuditoria}/detalles`, {
        method: 'POST',
        body: {
          cve_bien: bienEncontrado.cve_bien,
          encontrado: true,
          estado_encontrado: estadoEncontrado,
          observaciones_evidencia: observaciones.trim() || undefined,
        },
      });
      setRegistrado(bienEncontrado.nombre);
      setBienEncontrado(null);
      marcarCambio();
      await queryClient.invalidateQueries({ queryKey: ['auditoria', cveAuditoria] });
    } catch (error) {
      setErrorLectura(mensajeDeError(error));
    } finally {
      setRegistrando(false);
    }
  }

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between gap-2">
        <h1 className="text-lg font-semibold text-slate-900">Escanear bien</h1>
        {cveAuditoria && (
          <span className="rounded-full bg-marca-50 px-3 py-1 text-xs font-semibold text-marca-700">
            Auditoria #{cveAuditoria}
          </span>
        )}
      </div>

      <div className="rounded-2xl border border-slate-200 bg-white p-4">
        <div
          id={ID_CONTENEDOR}
          className="overflow-hidden rounded-xl bg-slate-900/5 [&_video]:w-full"
        />

        {estadoCamara !== 'activo' && (
          <button
            type="button"
            onClick={() => void encenderCamara()}
            disabled={estadoCamara === 'iniciando'}
            className="mt-3 w-full rounded-lg bg-marca-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-marca-700 disabled:opacity-60"
          >
            {estadoCamara === 'iniciando' ? 'Abriendo camara...' : 'Encender camara'}
          </button>
        )}

        {estadoCamara === 'activo' && (
          <button
            type="button"
            onClick={() => void detener()}
            className="mt-3 w-full rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-medium text-slate-700 hover:bg-slate-100"
          >
            Apagar camara
          </button>
        )}

        <p className="mt-3 text-xs text-slate-500">
          Apunta al codigo QR o de barras del bien. La camara requiere HTTPS o localhost.
        </p>

        {errorCamara && <div className="mt-3"><MensajeError mensaje={errorCamara} /></div>}
      </div>

      <div className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4">
        <div className="flex flex-wrap items-end gap-2">
          <label className="min-w-0 flex-1 text-xs font-medium text-slate-600">
            Aula a verificar (opcional)
            <input
              type="number"
              min="1"
              value={aula}
              onChange={(evento) => setAula(evento.target.value)}
              placeholder="Clave del aula"
              className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
            />
          </label>
          <button
            type="button"
            onClick={() => void leerNfc()}
            disabled={!nfcDisponible}
            className="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-50"
          >
            Leer NFC
          </button>
        </div>
        {!nfcDisponible && (
          <p className="text-xs text-slate-500">
            NFC disponible solo en Chrome para Android con HTTPS. En otros dispositivos podés usar el código QR.
          </p>
        )}
        {nfcError && <MensajeError mensaje={nfcError} />}

        <div className="flex flex-wrap items-end gap-2">
          <label className="min-w-0 flex-1 text-xs font-medium text-slate-600">
            Código manual (QR o barras)
            <input
              type="text"
              value={codigoManual}
              onChange={(evento) => setCodigoManual(evento.target.value)}
              placeholder="Escanea o escribe el código del bien"
              className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
            />
          </label>
          <button
            type="button"
            onClick={() => {
              const codigo = codigoManual.trim();
              if (codigo) void alLeerCodigo(codigo);
            }}
            disabled={!codigoManual.trim()}
            className="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-50"
          >
            Buscar
          </button>
        </div>
      </div>

      {errorLectura && <MensajeError mensaje={errorLectura} />}

      {registrado && (
        <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
          Registrado en la auditoria: {registrado}
        </div>
      )}

      {bienEncontrado && (
        <div className="rounded-2xl border border-slate-200 bg-white p-4">
          <div className="flex items-start justify-between gap-3">
            <div className="min-w-0">
              <p className="truncate text-sm font-semibold text-slate-900">
                {bienEncontrado.nombre}
              </p>
              <p className="text-xs text-slate-500">
                {bienEncontrado.identificador ?? `#${bienEncontrado.cve_bien}`}
              </p>
            </div>
            <InsigniaEstado estado={bienEncontrado.estado_fisico} />
          </div>

          {bienEncontrado.ubicacion_correcta !== undefined && (
            <p
              className={[
                'mt-3 rounded-lg px-3 py-2 text-xs font-medium',
                bienEncontrado.ubicacion_correcta
                  ? 'bg-emerald-50 text-emerald-800'
                  : 'bg-amber-50 text-amber-800',
              ].join(' ')}
            >
              {bienEncontrado.ubicacion_correcta
                ? 'Ubicación correcta: el bien está en el aula indicada.'
                : 'El bien NO está en el aula indicada. Revisá su ubicación.'}
            </p>
          )}

          {cveAuditoria ? (
            <div className="mt-4 space-y-3">
              <div>
                <label
                  htmlFor="estado-encontrado"
                  className="mb-1 block text-xs font-medium text-slate-600"
                >
                  Estado fisico encontrado
                </label>
                <select
                  id="estado-encontrado"
                  value={estadoEncontrado}
                  onChange={(evento) =>
                    setEstadoEncontrado(evento.target.value as EstadoFisico)
                  }
                  className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                >
                  <option value="bueno">Bueno</option>
                  <option value="regular">Regular</option>
                  <option value="deteriorado">Deteriorado</option>
                </select>
              </div>

              <div>
                <label
                  htmlFor="observaciones"
                  className="mb-1 block text-xs font-medium text-slate-600"
                >
                  Observaciones (opcional, max. 500)
                </label>
                <textarea
                  id="observaciones"
                  value={observaciones}
                  maxLength={500}
                  rows={3}
                  onChange={(evento) => setObservaciones(evento.target.value)}
                  className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                />
              </div>

              <div className="flex gap-2">
                <button
                  type="button"
                  onClick={() => void registrarEnAuditoria()}
                  disabled={registrando}
                  className="flex-1 rounded-lg bg-marca-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-marca-700 disabled:opacity-60"
                >
                  {registrando ? 'Registrando...' : 'Registrar en auditoria'}
                </button>
                <button
                  type="button"
                  onClick={() => setBienEncontrado(null)}
                  className="rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-medium text-slate-700 hover:bg-slate-100"
                >
                  Descartar
                </button>
              </div>
            </div>
          ) : (
            <button
              type="button"
              onClick={() => navegar(`/bienes/${bienEncontrado.cve_bien}`)}
              className="mt-4 w-full rounded-lg bg-marca-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-marca-700"
            >
              Ver detalle del bien
            </button>
          )}
        </div>
      )}
    </div>
  );
}
