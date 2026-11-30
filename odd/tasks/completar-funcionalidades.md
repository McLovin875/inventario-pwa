# Completar funcionalidades pendientes

Objetivo: cerrar las brechas del documento original excepto Kotlin (la entrega es PWA y así se mantiene). Usuario: "comienza a hacer lo que falta menos lo del kotlin ... asi como esta, esta bien pero si completa lo demas".

## Specs

S1. Rediseño visual moderado: "cambiar/darle otro diseño a la pagina ya que se mira muy vacia o simplino, tampoco algo muy exagerado y llamativo pero si algo mas diferente".
S2. NFC: el documento pide lectura NFC; en PWA se implementa con Web NFC donde el navegador lo soporte, con alternativa de QR.
S3. Validación de ubicación durante el escaneo: el backend ya calcula `ubicacion_correcta`, la UI debe mostrarla.
S4. Préstamos: cancelar/editar solicitudes pendientes, aprobar, rechazar, confirmar recepción, confirmar devolución.
S5. Incidencias/daños desde el celular, escribiendo en `bitacora_movimientos`.
S6. Notificaciones: usar datos existentes (solicitudes pendientes, devoluciones pendientes) sin tabla nueva.
S7. Altas, bajas, edición de bienes desde la UI con los endpoints existentes.
S8. Gestión de usuarios y roles (tablas existentes; endpoints nuevos).
S9. Catálogos: escritura donde las tablas existen (aulas, marcas, modelos, tipos, etc.).
S10. Monitoreo/estado del sistema con datos existentes; los respaldos los administra Supabase.

## Tasks

- T1 (S1) — ✅ Rediseño visual en `src/index.css` (riel lateral definido, superficies con sombra suave, jerarquía de títulos, fondo sutil).
- T2 (S2, S3) — ✅ `EscanerPage`: lectura Web NFC donde el navegador lo soporta, campo de aula y aviso de ubicación correcta/incorrecta.
- T3 (S4) — ✅ Backend: cancelar/editar/confirmar recepción en `GestionController`; aprobar/rechazar/confirmar devolución ya existían. Frontend: botones y formulario en `PrestamoDetallePage`.
- T4 (S5) — ✅ Backend: incidencias en `bitacora_movimientos`; frontend: alta y listado en `BienDetallePage`.
- T5 (S6) — ✅ Aviso de préstamos pendientes y por devolver en el riel lateral (`AppLayout`), sin tabla nueva.
- T6 (S7) — ✅ Alta de bienes en `BienesPage`; edición, baja y restauración en `BienDetallePage`.
- T7 (S8) — ✅ Backend + `AdministracionPage`: listado, alta, cambio de rol y activación/desactivación de usuarios; roles.
- T8 (S9) — ✅ Backend + `AdministracionPage`: lectura de catálogos y alta de edificios, tipos, familias, artículos, marcas y modelos.
- T9 (S10) — ✅ `AdministracionPage`: estado del sistema con totales; los respaldos quedan en Supabase.
- T10 — ✅ Verificación final: `npm run build` OK, endpoints nuevos verificados en Fly (con datos de prueba borrados), 8 capturas actualizadas e insertadas en ambos docx. Frontend y backend desplegados.

## Log

L1. Usuario: "comienza a hacer lo que falta menos lo del kotlin ya que como te habia dicho tiene que ser en pwa asi que asi como esta, esta bien pero si completa lo demas".
