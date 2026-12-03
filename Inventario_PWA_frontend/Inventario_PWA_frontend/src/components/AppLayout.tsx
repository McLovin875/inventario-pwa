import { useCallback, useEffect, useState, type ReactNode } from 'react';
import { NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useAuthStore } from '@/stores/auth';
import { EVENTO_SYNC, useSyncStore } from '@/lib/sync';
import { instalarApp, suscribirseACambios, yaEstaInstalada } from '@/lib/instalar';
import { puede, type Capacidad } from '@/lib/capacidades';
import { api } from '@/lib/api';

interface Enlace {
  a: string;
  etiqueta: string;
  capacidad?: Capacidad;
  icono: ReactNode;
}

const ICONO_INVENTARIO = (
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.75" aria-hidden="true">
    <path
      strokeLinecap="round"
      strokeLinejoin="round"
      d="M3.75 7.5 12 3l8.25 4.5v9L12 21l-8.25-4.5v-9Z"
    />
    <path strokeLinecap="round" strokeLinejoin="round" d="M3.75 7.5 12 12l8.25-4.5M12 12v9" />
  </svg>
);

const ICONO_ESCANER = (
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.75" aria-hidden="true">
    <path
      strokeLinecap="round"
      strokeLinejoin="round"
      d="M4 8V6a2 2 0 0 1 2-2h2M16 4h2a2 2 0 0 1 2 2v2M20 16v2a2 2 0 0 1-2 2h-2M8 20H6a2 2 0 0 1-2-2v-2"
    />
    <path strokeLinecap="round" d="M4 12h16" />
  </svg>
);

const ICONO_PRESTAMOS = (
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.75" aria-hidden="true">
    <path strokeLinecap="round" strokeLinejoin="round" d="M4 8h13m0 0-3-3m3 3-3 3" />
    <path strokeLinecap="round" strokeLinejoin="round" d="M20 16H7m0 0 3-3m-3 3 3 3" />
  </svg>
);

const ICONO_SOLICITAR = (
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.75" aria-hidden="true">
    <path strokeLinecap="round" d="M12 5.25v13.5M5.25 12h13.5" />
  </svg>
);

const ICONO_AUDITORIAS = (
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.75" aria-hidden="true">
    <path
      strokeLinecap="round"
      strokeLinejoin="round"
      d="M9 4.5h6a1.5 1.5 0 0 1 1.5 1.5v.5H18a1.5 1.5 0 0 1 1.5 1.5v11A1.5 1.5 0 0 1 18 20.5H6A1.5 1.5 0 0 1 4.5 19V8A1.5 1.5 0 0 1 6 6.5h1.5V6A1.5 1.5 0 0 1 9 4.5Z"
    />
    <path strokeLinecap="round" strokeLinejoin="round" d="m9 13.5 2 2 4-4" />
  </svg>
);

const ICONO_REPORTES = (
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.75" aria-hidden="true">
    <path strokeLinecap="round" strokeLinejoin="round" d="M4 20h16M7 20v-6M12 20V8M17 20v-9" />
  </svg>
);

const ICONO_NOTIFICACIONES = (
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.75" aria-hidden="true">
    <path
      strokeLinecap="round"
      strokeLinejoin="round"
      d="M6 9a6 6 0 1 1 12 0c0 3.2.8 4.8 1.8 6H4.2C5.2 13.8 6 12.2 6 9Z"
    />
    <path strokeLinecap="round" d="M10 18.5a2.2 2.2 0 0 0 4 0" />
  </svg>
);

const ICONO_MENU = (
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden="true">
    <path strokeLinecap="round" d="M4 7h16M4 12h16M4 17h16" />
  </svg>
);

const ICONO_CERRAR = (
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden="true">
    <path strokeLinecap="round" d="m6 6 12 12M18 6 6 18" />
  </svg>
);

const ENLACES: Enlace[] = [
  { a: '/bienes', etiqueta: 'Bienes', capacidad: 'verInventario', icono: ICONO_INVENTARIO },
  { a: '/escaner', etiqueta: 'Escanear', capacidad: 'verInventario', icono: ICONO_ESCANER },
  { a: '/prestamos', etiqueta: 'Préstamos', capacidad: 'verPrestamos', icono: ICONO_PRESTAMOS },
  {
    a: '/solicitar',
    etiqueta: 'Solicitar',
    capacidad: 'solicitarPrestamo',
    icono: ICONO_SOLICITAR,
  },
  { a: '/auditorias', etiqueta: 'Auditorías', capacidad: 'verAuditorias', icono: ICONO_AUDITORIAS },
  { a: '/reportes', etiqueta: 'Reportes', capacidad: 'verReportes', icono: ICONO_REPORTES },
  { a: '/notificaciones', etiqueta: 'Notificaciones', icono: ICONO_NOTIFICACIONES },
  {
    a: '/administracion',
    etiqueta: 'Administración',
    capacidad: 'verEstado',
    icono: ICONO_INVENTARIO,
  },
];

function iniciales(nombre?: string): string {
  if (!nombre) return 'IN';
  const partes = nombre.trim().split(/\s+/).filter(Boolean);
  const primera = partes[0]?.[0] ?? '';
  const segunda = partes.length > 1 ? partes[partes.length - 1][0] : '';
  return (primera + segunda).toUpperCase() || 'IN';
}

export function AppLayout() {
  const sesion = useAuthStore((estado) => estado.sesion);
  const salir = useAuthStore((estado) => estado.salir);
  const navegar = useNavigate();
  const ubicacion = useLocation();
  const queryClient = useQueryClient();
  const [menuAbierto, setMenuAbierto] = useState(false);
  const [instalable, setInstalable] = useState(() => !yaEstaInstalada());
  const [ayudaInstalacion, setAyudaInstalacion] = useState(false);
  const conectado = useSyncStore((estado) => estado.conectado);
  const pendientes = useSyncStore((estado) => estado.pendientes);
  const sincronizando = useSyncStore((estado) => estado.sincronizando);
  const ultimoError = useSyncStore((estado) => estado.ultimoError);
  const sincronizar = useSyncStore((estado) => estado.sincronizar);
  const iniciarSync = useSyncStore((estado) => estado.iniciar);

  useEffect(() => iniciarSync(), [iniciarSync]);

  useEffect(() => suscribirseACambios(() => setInstalable(true)), []);

  useEffect(() => {
    const alSincronizar = () => void queryClient.invalidateQueries();
    window.addEventListener(EVENTO_SYNC, alSincronizar);
    return () => window.removeEventListener(EVENTO_SYNC, alSincronizar);
  }, [queryClient]);

  const cerrarMenu = useCallback(() => setMenuAbierto(false), []);

  // La navegación por enlaces deja el drawer abierto si no se cierra explícitamente.
  useEffect(() => {
    cerrarMenu();
  }, [ubicacion.pathname, cerrarMenu]);

  // Escape cierra el drawer y, mientras está abierto, el fondo no scrollea.
  useEffect(() => {
    if (!menuAbierto) return;

    const alPresionarTecla = (evento: KeyboardEvent) => {
      if (evento.key === 'Escape') cerrarMenu();
    };
    const overflowOriginal = document.body.style.overflow;

    document.addEventListener('keydown', alPresionarTecla);
    document.body.style.overflow = 'hidden';

    return () => {
      document.removeEventListener('keydown', alPresionarTecla);
      document.body.style.overflow = overflowOriginal;
    };
  }, [menuAbierto, cerrarMenu]);

  const enlacesVisibles = ENLACES.filter(
    (enlace) => !enlace.capacidad || puede(sesion?.rol, enlace.capacidad),
  );

  async function cerrarSesion() {
    // El logout del backend invalida el token; si falla, igual se limpia local.
    try {
      await api('/logout', { method: 'POST' });
    } catch {
      // Sin conexion o token ya vencido: no bloquea la salida.
    }
    queryClient.clear();
    salir();
    navegar('/login', { replace: true });
  }

  const navegacion = (
    <nav className="flex-1 overflow-y-auto px-3 py-4" aria-label="Navegación principal">
      <p className="px-3 pb-2 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
        Módulos
      </p>
      <ul className="space-y-1">
        {enlacesVisibles.map((enlace) => (
          <li key={enlace.a}>
            <NavLink
              to={enlace.a}
              onClick={cerrarMenu}
              className={({ isActive }) =>
                [
                  'group flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition-colors',
                  isActive
                    ? 'bg-marca-500 text-white shadow-sm shadow-marca-500/25'
                    : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900',
                ].join(' ')
              }
            >
              {({ isActive }) => (
                <>
                  <span
                    className={[
                      'grid size-5 shrink-0 place-items-center',
                      isActive ? 'text-white' : 'text-slate-400 group-hover:text-marca-700',
                    ].join(' ')}
                  >
                    {enlace.icono}
                  </span>
                  <span className="truncate">{enlace.etiqueta}</span>
                </>
              )}
            </NavLink>
          </li>
        ))}
      </ul>

      {enlacesVisibles.length === 0 && (
        <p className="px-3 py-6 text-sm leading-relaxed text-slate-500">
          Tu rol todavía no tiene módulos asignados.
        </p>
      )}
    </nav>
  );

  const avisos = useQuery({
    queryKey: ['avisos'],
    queryFn: () =>
      api<{ data: Array<{ cve_prestamo: number; estado_prestamo: string }> }>(
        '/prestamos?vista=solicitados&per_page=100',
      ),
    staleTime: 30_000,
  });
  const cantidadAvisos = (avisos.data?.data ?? []).filter(
    (prestamo) =>
      prestamo.estado_prestamo === 'pendiente' || prestamo.estado_prestamo === 'por_devolver',
  ).length;

  const notificaciones = useQuery({
    queryKey: ['notificaciones', 'no-leidas'],
    queryFn: () =>
      api<{ data: Array<{ cve_notificacion: number }> }>(
        '/notificaciones?no_leidas=1&limit=200',
      ),
    staleTime: 30_000,
  });
  const cantidadNotificaciones = notificaciones.data?.data.length ?? 0;

  const pie = (
    <div className="border-t border-slate-200 p-3">
      {cantidadNotificaciones > 0 && (
        <NavLink
          to="/notificaciones"
          className="mb-2 flex items-center gap-2 rounded-xl bg-marca-500/10 px-3 py-2 text-xs font-semibold text-marca-700 hover:bg-marca-500/20"
        >
          <span className="grid size-5 place-items-center rounded-full bg-marca-500 text-white">
            {cantidadNotificaciones}
          </span>
          Notificaciones
        </NavLink>
      )}
      {cantidadAvisos > 0 && (
        <NavLink
          to="/prestamos"
          className="mb-2 flex items-center gap-2 rounded-xl bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-800 hover:bg-amber-100"
        >
          <span className="grid size-5 place-items-center rounded-full bg-amber-200 text-amber-900">
            {cantidadAvisos}
          </span>
          Avisos de préstamos
        </NavLink>
      )}
      <div className="flex items-center gap-3 rounded-xl bg-slate-50 p-2.5">
        <span className="grid size-9 shrink-0 place-items-center rounded-full bg-marca-500 text-xs font-bold text-white">
          {iniciales(sesion?.nombre)}
        </span>
        <div className="min-w-0 flex-1">
          <p className="truncate text-sm font-semibold text-slate-900">
            {sesion?.nombre ?? 'Inventario'}
          </p>
          <p className="truncate text-xs text-slate-500">{sesion?.rol ?? ''}</p>
        </div>
      </div>
      <button
        type="button"
        onClick={() => void cerrarSesion()}
        className="mt-2 w-full rounded-xl px-3 py-2 text-left text-sm font-medium text-slate-600 transition-colors hover:bg-red-50 hover:text-red-700"
      >
        Cerrar sesión
      </button>
    </div>
  );

  return (
    <div className="flex min-h-full">
      {/* Riel lateral fijo en escritorio */}
      <aside className="fixed inset-y-0 left-0 z-30 hidden w-64 flex-col border-r border-slate-200 bg-white lg:flex">
        <div className="flex items-center gap-2.5 px-5 py-5">
          <span className="grid size-9 place-items-center rounded-xl bg-marca-900 text-sm font-bold text-white">
            IN
          </span>
          <div className="min-w-0">
            <p className="truncate text-sm font-semibold leading-tight text-slate-900">
              Inventario
            </p>
            <p className="text-[11px] leading-tight text-slate-400">Control de bienes</p>
          </div>
        </div>
        {navegacion}
        {pie}
      </aside>

      {/* Drawer lateral en móvil */}
      <div
        className={[
          'fixed inset-0 z-40 lg:hidden',
          menuAbierto ? 'pointer-events-auto' : 'pointer-events-none',
        ].join(' ')}
        // Fuera de pantalla los enlaces siguen siendo focusables; `inert` los
        // saca del arbol de accesibilidad y del orden de tabulacion.
        inert={!menuAbierto}
      >
        <button
          type="button"
          aria-label="Cerrar menú"
          onClick={cerrarMenu}
          className={[
            'absolute inset-0 bg-slate-900/40 transition-opacity duration-200',
            menuAbierto ? 'opacity-100' : 'opacity-0',
          ].join(' ')}
        />
        <aside
          className={[
            'absolute inset-y-0 left-0 flex w-72 max-w-[85vw] flex-col bg-white shadow-xl transition-transform duration-200 ease-out motion-reduce:transition-none',
            menuAbierto ? 'translate-x-0' : '-translate-x-full',
          ].join(' ')}
          aria-label="Menú lateral"
        >
          <div className="flex items-center justify-between px-4 py-4">
            <div className="flex items-center gap-2.5">
              <span className="grid size-9 place-items-center rounded-xl bg-marca-900 text-sm font-bold text-white">
                IN
              </span>
              <div>
                <p className="text-sm font-semibold leading-tight text-slate-900">Inventario</p>
                <p className="text-[11px] leading-tight text-slate-400">Control de bienes</p>
              </div>
            </div>
            <button
              type="button"
              onClick={cerrarMenu}
              aria-label="Cerrar menú"
              className="grid size-9 place-items-center rounded-lg text-slate-500 hover:bg-slate-100 hover:text-slate-900"
            >
              <span className="size-5">{ICONO_CERRAR}</span>
            </button>
          </div>
          {navegacion}
          {pie}
        </aside>
      </div>

      {/* Contenido */}
      <div className="flex min-w-0 flex-1 flex-col lg:pl-64">
        <header className="sticky top-0 z-20 flex items-center gap-3 border-b border-slate-200 bg-white/95 px-4 py-3 backdrop-blur lg:hidden">
          <button
            type="button"
            onClick={() => setMenuAbierto(true)}
            aria-label="Abrir menú"
            aria-expanded={menuAbierto}
            className="grid size-10 shrink-0 place-items-center rounded-xl border border-slate-200 text-slate-700 hover:bg-slate-100"
          >
            <span className="size-5">{ICONO_MENU}</span>
          </button>
          <p className="truncate text-sm font-semibold text-slate-900">
            {sesion?.nombre ?? 'Inventario'}
          </p>
        </header>

        {(!conectado || pendientes > 0 || ultimoError) && (
          <div
            role="status"
            className="flex flex-wrap items-center gap-x-2 gap-y-1 border-b border-amber-200 bg-amber-50 px-4 py-2 text-xs text-amber-900 lg:px-8"
          >
            <span className="font-semibold">
              {!conectado
                ? 'Sin conexión'
                : sincronizando
                  ? 'Sincronizando…'
                  : `${pendientes} cambio(s) pendiente(s)`}
            </span>
            {ultimoError && <span className="text-amber-800">{ultimoError}</span>}
            {conectado && !sincronizando && pendientes > 0 && (
              <button
                type="button"
                onClick={() => void sincronizar()}
                className="rounded-md border border-amber-300 px-2 py-0.5 font-semibold hover:bg-amber-100"
              >
                Sincronizar ahora
              </button>
            )}
          </div>
        )}

        <main className="mx-auto w-full max-w-5xl flex-1 px-4 py-5 lg:px-8 lg:py-8">
          <Outlet />
        </main>

        <footer className="border-t border-slate-200 px-4 py-3 text-center text-xs text-slate-400">
          <div className="flex flex-wrap items-center justify-center gap-x-3 gap-y-1">
            <span>Inventario PWA</span>
            {instalable && (
              <button
                type="button"
                onClick={() => {
                  void instalarApp().then((resultado) => {
                    if (resultado === 'instrucciones') setAyudaInstalacion(true);
                  });
                }}
                className="inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 font-medium text-slate-500 hover:bg-slate-100 hover:text-slate-700"
              >
                <svg viewBox="0 0 24 24" className="size-3.5" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden="true">
                  <path strokeLinecap="round" strokeLinejoin="round" d="M12 3v12m0 0 4-4m-4 4-4-4M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2" />
                </svg>
                Instalar app
              </button>
            )}
          </div>
          {ayudaInstalacion && (
            <p className="mx-auto mt-1 max-w-md text-[11px] leading-relaxed">
              En iPhone: menú de Safari → «Agregar a pantalla de inicio». En Android: menú de Chrome →
              «Instalar app».
            </p>
          )}
        </footer>
      </div>
    </div>
  );
}
