# Progreso PWA offline-first

- [x] Fase 0 - Auditoría inicial
- [x] Fase 1 - Entorno XAMPP / Windows
- [x] Fase 2 - Migración SQL
- [x] Fase 3 - Endpoints de sincronización
- [x] Fase 4 - Fotos diferidas
- [x] Fase 5 - CORS, auth y seguridad
- [x] Fase 6 - Pruebas
- [x] Fase 7 - Documentación

## Diagnóstico inicial

- PHP 8.2.12 instalado con PDO PostgreSQL, pgsql, mbstring, OpenSSL, curl, fileinfo y GD.
- Apache responde con sintaxis válida (`httpd -t`).
- PostgreSQL 18 está instalado y escucha en el puerto local 5432; el `.env` existente usa 5434 y debe corregirse.
- Ya existen una migración offline, `SyncController`, `SyncService`, pruebas smoke y rutas `/api/v1/sync/*`.
- Git no tenía commits ni rama de trabajo; se creó `feature/pwa-offline-sync`.
- Auditoría cerrada: fotos reciben `X-Client-Op-Id`, rutas `/administrador/*` revisadas y protegidas,
  CORS dinámico activo, pruebas realizadas y documentación creada.

## Verificación final

- Migración `004_sync_offline.sql` aplicada exitosamente en `siest_pwa`.
- `tests/sync_smoke.php` pasa lote aplicado, duplicada, conflicto de préstamos, conflicto de versión,
  pull, filtro por rol, estado y referencias temporales.
- Apache iniciado y probado en `http://localhost/pwa_inventario_backend/`.
- Preflight OPTIONS probado desde `http://localhost:4200`.
- Login JSON, login por formulario y `GET /sync/estado` con JWT probados sobre Apache.
- `php -l` ejecutado en los 32 archivos PHP rastreados; sin errores.

## Correcciones completadas

- [x] Incluir `mapeo_ids` en resultados aplicados y duplicados; prueba de reintento.
- [x] Definir permisos de lectura para Director y proteger rutas de información.
- [x] Emitir y probar tombstones al borrar físicamente entidades sincronizables.
- [x] Limpiar los registros y tombstones creados por `tests/sync_smoke.php`.

## Evidencia de correcciones

- `tests/sync_smoke.php` termina en `TODO OK`; verifica `mapeo_ids` aplicado y repetido,
  además de tombstone incremental por borrado físico.
- Tras el smoke test, no quedan operaciones, bienes ni tombstones de prueba.
- HTTP verifica push/reintento del lote temporal, actualización, devolución y borrado en papelera con pull incremental.
- JWTs reales de los cuatro roles verifican la matriz de rutas y la continuidad de los contextos Profesor/Estudiante.
- OAuth: `google-auth` requiere Administrador; callback público probado con ambos formatos de URL y error controlado 400.
- `POST /api/v1/administrador/auditorias` no está registrado; la ruta existente para auditorías es `/api/v1/auditorias/registrar`.
- El flujo OAuth completo no se pudo probar porque Google Drive no está configurado.
