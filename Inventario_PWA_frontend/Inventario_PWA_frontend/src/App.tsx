import { Suspense, lazy } from 'react';
import { Navigate, Route, Routes } from 'react-router-dom';
import { AppLayout } from '@/components/AppLayout';
import { RutaProtegida } from '@/components/RutaProtegida';
import { Cargando } from '@/components/Estados';
import { useAuthStore } from '@/stores/auth';
import { rutaInicial } from '@/lib/capacidades';
import { LoginPage } from '@/pages/LoginPage';
import { BienesPage } from '@/pages/BienesPage';
import { BienDetallePage } from '@/pages/BienDetallePage';
import { PrestamosPage } from '@/pages/PrestamosPage';
import { PrestamoDetallePage } from '@/pages/PrestamoDetallePage';
import { SolicitarPrestamoPage } from '@/pages/SolicitarPrestamoPage';
import { AuditoriasPage } from '@/pages/AuditoriasPage';
import { AuditoriaDetallePage } from '@/pages/AuditoriaDetallePage';
import { ReportesPage } from '@/pages/ReportesPage';
import { AdministracionPage } from '@/pages/AdministracionPage';
import { NotificacionesPage } from '@/pages/NotificacionesPage';
import { SinPermisoPage } from '@/pages/SinPermisoPage';
import { NoEncontradoPage } from '@/pages/NoEncontradoPage';

// html5-qrcode pesa ~300 kB: se carga solo cuando el usuario abre el escaner.
const EscanerPage = lazy(() =>
  import('@/pages/EscanerPage').then((modulo) => ({ default: modulo.EscanerPage })),
);

/**
 * Mapa de rutas.
 *
 * IMPORTANTE: `/bienes/:cveBien` es parte del contrato con el backend. El QR
 * que genera el backend apunta a `<FRONTEND_URL>/bienes/{cve_bien}`
 * (ver backend docs/frontend-escaner-auditorias.md). Cambiar esta ruta
 * invalida todos los QR ya impresos.
 */
/**
 * Entrada de la app: manda a cada rol a la primera ruta que puede abrir.
 *
 * Antes esto era un `Navigate` fijo a `/bienes`, que dejaba al Director y al
 * Estudiante en una pantalla de "Sin acceso" apenas entraban.
 */
function Inicio() {
  const rol = useAuthStore((estado) => estado.sesion?.rol);
  const destino = rutaInicial(rol);

  if (destino === null) return <SinPermisoPage />;
  return <Navigate to={destino} replace />;
}

export function App() {
  return (
    <Routes>
      <Route path="/login" element={<LoginPage />} />

      <Route
        element={
          <RutaProtegida>
            <AppLayout />
          </RutaProtegida>
        }
      >
        <Route index element={<Inicio />} />

        <Route
          path="/bienes"
          element={
            <RutaProtegida capacidad="verInventario">
              <BienesPage />
            </RutaProtegida>
          }
        />
        <Route
          path="/bienes/:cveBien"
          element={
            <RutaProtegida capacidad="verInventario">
              <BienDetallePage />
            </RutaProtegida>
          }
        />
        <Route
          path="/escaner"
          element={
            <RutaProtegida capacidad="verInventario">
              <Suspense fallback={<Cargando texto="Cargando escaner..." />}>
                <EscanerPage />
              </Suspense>
            </RutaProtegida>
          }
        />

        <Route
          path="/prestamos"
          element={
            <RutaProtegida capacidad="verPrestamos">
              <PrestamosPage />
            </RutaProtegida>
          }
        />
        <Route
          path="/solicitar"
          element={
            <RutaProtegida capacidad="solicitarPrestamo">
              <SolicitarPrestamoPage />
            </RutaProtegida>
          }
        />
        {/* Ruta vieja: el formulario vivia dentro de Prestamos. */}
        <Route path="/prestamos/nuevo" element={<Navigate to="/solicitar" replace />} />
        <Route
          path="/prestamos/:cvePrestamo"
          element={
            <RutaProtegida capacidad="verPrestamos">
              <PrestamoDetallePage />
            </RutaProtegida>
          }
        />

        <Route
          path="/auditorias"
          element={
            <RutaProtegida capacidad="verAuditorias">
              <AuditoriasPage />
            </RutaProtegida>
          }
        />
        <Route
          path="/auditorias/:cveAuditoria"
          element={
            <RutaProtegida capacidad="verAuditorias">
              <AuditoriaDetallePage />
            </RutaProtegida>
          }
        />

        <Route
          path="/reportes"
          element={
            <RutaProtegida capacidad="verReportes">
              <ReportesPage />
            </RutaProtegida>
          }
        />

        <Route
          path="/administracion"
          element={
            <RutaProtegida capacidad="verEstado">
              <AdministracionPage />
            </RutaProtegida>
          }
        />
        <Route
          path="/notificaciones"
          element={
            <RutaProtegida>
              <NotificacionesPage />
            </RutaProtegida>
          }
        />

        <Route path="*" element={<NoEncontradoPage />} />
      </Route>
    </Routes>
  );
}
