# Módulo de reportes

Objetivo: reemplazar el stub de Reportes por consultas reales contra el backend. Backend: Supabase (PHP Flight en :8082). Test runner: `npm run typecheck` + llamadas HTTP a los endpoints.

## Specs

S1. "lo de los reportes se tiene que hacer ya que si no esta se tiene que hacer tambien" — la pantalla debe mostrar reportes reales del inventario, préstamos y movimientos, no un listado de "pendiente".
S2. PDF (`_pdf_layout.txt:442-446,526-527,554-555`): directivos consultan reportes generales y distribución/estado de activos; administrativos consultan historial de préstamos, devoluciones e inventario actual; generación de reportes estratégicos.

## Tasks

- T1 (S1, S2) — ✅ `src/pages/ReportesPage.tsx`: 7 secciones con `useQuery` y tablas; gráfico de valor por aula con recharts.
- T2 (S1) — ✅ `ReportesController.php`: corregido `LEFT JOIN clave_siia` → `folio_siia` (tabla inexistente rompía `encabezado` y `movimiento-interno`).
- T3 (S1) — ✅ Endpoint `POST /api/v1/reportes/pdf` con dompdf: genera PDF de los datos ya consultados por la UI (máx 12 columnas y 500 filas, celdas escapadas). Botón *Descargar PDF* en cada sección.
- T4 (S2) — ✅ Director habilitado para `verInventario` y `verReportes` (solo lectura; sin `crearAuditoria` ni `gestionarInventario`), según PDF.

Evidencia: `npm run build` OK; los 11 endpoints JSON responden. Estado físico 2 filas, estado préstamo 2, valor por aula 6, préstamos vigentes 10, trazabilidad OK, encabezado OK, movimiento interno OK, resguardo persona 11 → 7 bienes. Bajas y mantenimiento devuelven 0 filas (no hay bienes en esos estados en los datos de ejemplo). PDF verificado: `%PDF-`, 1681 bytes, `Content-Type: application/pdf`. Capacidades verificadas: Director `verReportes=true`, `verInventario=true`, `crearAuditoria=false`.

## Log

L1. Usuario: "lo de los reportes se tiene que hacer ya que si no esta se tiene que hacer tambien, por eso te di el pdf que esta documentado como debe de estar la pagina".

L2. 2026-11-25 — Los documentos `docs/CONTRATO-API.md` están desactualizados (paths y params distintos a `routes.php`). Fuente de verdad: `routes.php` + SELECT aliases del controlador. `encabezado`, `movimiento-interno`, `resguardo` y estadísticas son todos JSON; la exportación PDF se agregó después como `POST /reportes/pdf` (ver L5).

L3. 2026-11-25 — Los reportes por persona (`resguardo-individual`) requieren un `cve_persona` con préstamos aprobados o aulas a cargo; el admin (persona 1) no tiene ninguno, por eso devuelve vacío. Con persona 11 devuelve 7 bienes.

L4. 2026-11-25 — Usuario: "agrega entonces el endpoint para que funcione y con lo del director ... revisa el pdf". El PDF confirma que es el MISMO módulo de reportes, no uno distinto: Directivo "consulta reportes generales", "consulta general de bienes por edificio o área", "consulta de movimientos", "análisis de responsables", "generar reportes estratégicos", "acceso de solo lectura con privilegios de análisis". Se habilitó `verInventario` + `verReportes` para Director sin permisos de escritura.

L5. 2026-11-25 — Se agregó `dompdf/dompdf` y el endpoint PDF. Durante la instalación el autoload quedó no optimizado y las referencias `app\Lib\...` en minúsculas fallaron; se terminó `composer install` con autoload optimizado ( ahora resuelve las minúsculas ) y se quitó el parche temporal. El body PDF se envía con `Flight::response()->write($pdf, true)`, no con `echo`/`header` (Flight 3 descartaba la salida).
