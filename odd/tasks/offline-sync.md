# Offline sync para la PWA de inventario

Objetivo: lectura y escritura offline sin pérdida, con sincronización al volver online. Backend: Supabase (PHP Flight en :8082). Test runner: `npm run typecheck` + script de verificación con Node contra la API real.

## Specs

S1. "se que lo del offline no esta por eso te dije que se debe de implementar" — las pantallas deben seguir funcionando sin red (lectura desde caché) y las ediciones hechas offline no se pierden: se encolan y se envían al reconectar.
S2. "hacerla pwa" — la app ya instala como PWA; hay que completar el comportamiento offline (caché de la app shell y de las respuestas de API).
S3. "asi que ok" (sobre "que quede fijo") — la conexión a Supabase queda escrita en `.env`, no solo en variables del proceso.

## Tasks

- T1 (S1, S2) — ✅ `src/lib/db.ts`: caché IndexedDB con Dexie y cola de operaciones con `client_op_id`.
- T2 (S1) — ✅ `src/lib/sync.ts` + `src/lib/operaciones.ts`: motor push contra `/api/v1/sync/push`, con `fecha_cliente`, conflictos y tope de 5 reintentos. `SyncService.php` acepta el tipo nuevo `auditoria.detalle.registrar`.
- T3 (S1) — ✅ Integración en `src/lib/api.ts`: GET sirve desde caché si no hay red; mutaciones fallidas por red se encolan.
- T4 (S1) — ✅ Indicador de conexión/pendientes en `AppLayout` y disparo de sincronización al volver online (`online` event + botón manual).
- T5 (S2) — ✅ `.env` con Supabase y `FRONTEND_URL` con :5173 y :4173. Verificado con `php -S` sin flags.

Evidencia: `npm run build` OK (SW generado, 10 entradas precache), `node --experimental-strip-types check-operaciones.mjs` 6/6, push real verificado (aplicada, duplicada/idempotencia, conflicto de validación) y datos de prueba borrados. Sin verificar: el flujo completo dentro de un navegador con la red cortada (no hay automatización de navegador en este entorno).

## Log

L1. Usuario: "se que lo del offline no esta por eso te dije que se debe de implementar ademas de hacerla pwa ... y la conexion que quede fijo, asi que ok".

L2. 2026-11-25 — Decisión: usar el motor `SyncService` del backend (idempotencia por `client_op_id`) en vez de repetir peticiones HTTP crudas. Para no perder escaneos de auditoría hechos offline se agregó el tipo `auditoria.detalle.registrar` al backend; los tipos existentes cubren solicitar/devolver préstamo y crear auditoría. No se aplica `/sync/pull`: al reconectar se invalidan las queries y se refetch desde el servidor, que es la fuente de verdad y evita un mapa de entidades a formas de página.

L3. 2026-11-25 — El service worker solo se genera en producción (`devOptions.enabled: false`), así que para probar offline se usa `vite preview` en :4173 (build real) en vez del dev server :5173.

L4. 2026-11-25 — PWA instalable: manifest con iconos PNG 192/512 (any + maskable) y apple-touch-icon 180, metas de iOS, SW con 18 entradas precacheadas. Botón discreto de instalación en el footer con fallback de instrucciones para iOS. HTTPS y URL alcanzable resueltos en L5.

L5. 2026-11-25 — Deploy permanente: frontend en Vercel (`inventario-pwa`, https://inventario-pwa-opal.vercel.app) con `VITE_API_URL=https://inventario-pwa-backend.fly.dev/api/v1` como variable de entorno; backend PHP en Fly.io (`inventario-pwa-backend`, región ord, Dockerfile con PHP 8.2 + pdo_pgsql + mbstring, secretos desde .env). Se usó un túnel cloudflared solo durante la transición; ya está cerrado. Fly también necesita cargar `app/Lib/*.php` explícitamente porque el autoload del contenedor no resuelve `app\Lib\...` en minúsculas.
