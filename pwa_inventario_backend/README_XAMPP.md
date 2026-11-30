# Levantar SIEst en XAMPP (Windows)

## Requisitos

- XAMPP con PHP 8.2 o superior.
- PostgreSQL local.
- Composer.
- Apache con `mod_rewrite`, `mod_headers` y `AllowOverride All`.

## Configuración

1. Copie `.env.example` a `.env`.
2. Configure `PG16_HOST`, `PG16_PORT=5432`, `PG16_NAME=siest_pwa`,
   `PG16_USER` y `PG16_PASS`.
3. Configure `API_KEY` con una cadena aleatoria de al menos 32 caracteres.
4. Configure `FRONTEND_URL=http://localhost:4200`.
5. Deje SQL Server y Google Drive vacíos si no se usan.
6. Instale dependencias:

```powershell
cd C:\xampp\htdocs\pwa_inventario_backend
composer install
```

## Base de datos

```powershell
& "C:\Program Files\PostgreSQL\18\bin\psql.exe" -h localhost -p 5432 -U postgres -c "CREATE DATABASE siest_pwa;"
& "C:\Program Files\PostgreSQL\18\bin\psql.exe" -h localhost -p 5432 -U postgres -d siest_pwa -f db/bd.sql
& "C:\Program Files\PostgreSQL\18\bin\psql.exe" -h localhost -p 5432 -U postgres -d siest_pwa -f db/migrations/004_sync_offline.sql
```

Si `siest_pwa` ya existe, ejecutar solo `db/bd.sql` o la migración 004 según el estado.

## Apache

Confirme `mod_rewrite.so`, `mod_headers.so` y `AllowOverride All` en `httpd.conf`.
El proyecto debe quedar en `C:\xampp\htdocs\pwa_inventario_backend`.
Verifique:

```text
http://localhost/pwa_inventario_backend/
```

## Pruebas

```powershell
php -l app/controllers/SyncController.php
php tests/sync_smoke.php
curl.exe -H "Origin: http://localhost:4200" -X OPTIONS ^
  -H "Access-Control-Request-Method: POST" ^
  -H "Access-Control-Request-Headers: Authorization, X-Client-Op-Id" ^
  http://localhost/pwa_inventario_backend/api/v1/sync/push
```

Producción debe usar HTTPS. Localhost es seguro para desarrollo PWA.
