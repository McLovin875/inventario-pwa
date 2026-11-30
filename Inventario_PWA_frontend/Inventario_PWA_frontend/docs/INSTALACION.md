# Instalacion y entorno

## 1. Requisitos

| Herramienta | Version usada | Nota |
|---|---|---|
| Node.js | 24.15.0 (minimo 20.19) | Vite 8 no corre en versiones anteriores |
| npm | 11.x | Se usa npm; no hay lockfile de otro gestor |
| Backend Laravel | 12 + Sanctum | Debe estar corriendo en `http://localhost:8000` |
| Navegador | Chrome / Edge / Safari actuales | El escaner necesita `getUserMedia` |

PHP, Composer y la base de datos son del repositorio `Inventario_PWA_Backend`.

## 2. Instalacion

```bash
npm install
```

Dependencias de produccion instaladas:

```
react, react-dom, react-router-dom, @tanstack/react-query, zustand,
react-hook-form, zod, @hookform/resolvers, html5-qrcode, dexie, recharts
```

Dependencias de desarrollo:

```
vite, @vitejs/plugin-react, typescript, @types/react, @types/react-dom,
@types/node, tailwindcss, @tailwindcss/vite, vite-plugin-pwa
```

`dexie` esta instalado para la cola offline (aun no se usa) y `recharts` para las
graficas de reportes (aun no se usan).

## 3. Variables de entorno

Vite solo expone variables con prefijo `VITE_`.

| Variable | Default en codigo | Descripcion |
|---|---|---|
| `VITE_API_URL` | `http://localhost:8000/api` | URL base de la API, **incluyendo** `/api` |

Crear el archivo local (no se versiona):

```bash
cp .env.example .env.local
```

`.env.local` esta en `.gitignore`. En produccion se define en el pipeline de build:
Vite inyecta el valor en tiempo de compilacion, no en tiempo de ejecucion.

## 4. Backend requerido

Antes de levantar el front:

```bash
cd ../Inventario_PWA_Backend/backend
php artisan serve          # http://localhost:8000
```

En el `.env` del backend:

```env
FRONTEND_URL=http://localhost:5173
```

Con `APP_ENV=local` el backend ya autoriza `http://localhost:5173` y
`http://127.0.0.1:5173` sin tocar nada (`backend/config/cors.php`). Para otros
origenes usar `FRONTEND_URLS` (lista separada por comas).

### 4.1 Base de datos: usar el pooler, no la conexion directa

**Esto es obligatorio en redes sin IPv6.** Supabase descontinuo IPv4 en las
conexiones directas: `db.<ref>.supabase.co` hoy publica **solo registro AAAA**.
Si la maquina no tiene IPv6 global, PHP responde:

```
SQLSTATE[08006] could not translate host name "db.<ref>.supabase.co" to address: Unknown host
```

y **todo** el backend devuelve 500 (el login es la primera ruta que lo sufre).

Configuracion correcta en `backend/.env`:

```env
DB_CONNECTION=pgsql
DB_HOST=aws-0-us-east-1.pooler.supabase.com
DB_PORT=5432
DB_DATABASE=postgres
DB_USERNAME=postgres.<project-ref>
DB_PASSWORD=<password del proyecto>
DB_SSLMODE=require
```

- **Puerto 5432 (session pooler)**, no 6543. El modo transaction rompe los
  prepared statements que usa PDO/Laravel.
- El usuario lleva el sufijo `.<project-ref>`; sin el, el pooler responde
  `tenant/user not found`.
- La region se obtiene en Dashboard -> Connect -> Session pooler. Tambien se puede
  deducir del rango IPv6 del host cruzandolo con
  `https://ip-ranges.amazonaws.com/ip-ranges.json`.

### 4.2 Esquema: la base viene de un dump, no de migraciones

La base de Supabase se importo con un dump SQL, asi que las tablas de dominio
existen pero no habia tabla `migrations`. Para que `php artisan migrate` no
intente recrear todo:

```bash
php artisan migrate:status   # debe listar las 8 migraciones como "Ran"
php artisan migrate --force  # solo si queda alguna pendiente
```

Si alguna vez se ve `relation "personal_access_tokens" does not exist` al hacer
login, falta aplicar la migracion de Sanctum:

```bash
php artisan migrate --force
```

## 5. Levantar el front

```bash
npm run dev
```

`vite.config.ts` fija `port: 5173` con `strictPort: true`. Si el puerto esta
ocupado, el servidor falla en vez de moverse a 5174: un puerto distinto rompe el
CORS y ademas invalida los QR que el backend genera con `FRONTEND_URL`.

## 6. Verificacion

```bash
npm run typecheck   # tipos
npm run build       # tipos + build de produccion
npm run preview     # sirve dist/ en :4173
```

`npm run build` debe terminar sin errores. La advertencia de chunk > 500 kB es
esperada: `html5-qrcode` va en un chunk aparte que solo se descarga al abrir el
escaner.

## 7. PWA: HTTPS o localhost

`getUserMedia` (camara) y el service worker solo funcionan en contexto seguro:

- `http://localhost` y `http://127.0.0.1` cuentan como seguros.
- Para probar desde el celular en la red local hace falta HTTPS. Opciones:
  - `vite --host` + tunel HTTPS (ngrok, cloudflared).
  - Certificado local con `mkcert`.
- Sin HTTPS la camara falla y la PWA no se puede instalar.

## 8. Problemas comunes

| Sintoma | Causa | Solucion |
|---|---|---|
| `500` en `/api/login` con `could not translate host name` | La conexion directa de Supabase es solo IPv6 y la red no tiene IPv6 | Usar el pooler (ver 4.1) |
| `500` en `/api/login` con `relation "personal_access_tokens" does not exist` | Falta la migracion de Sanctum | `php artisan migrate --force` en el backend |
| `FATAL: tenant/user not found` al conectar | Falta el sufijo `.<project-ref>` en `DB_USERNAME` | `DB_USERNAME=postgres.<project-ref>` |
| `CORS policy: No 'Access-Control-Allow-Origin'` | Front en otro puerto u origen distinto de `FRONTEND_URL` | Correr en `:5173` o agregar el origen en `FRONTEND_URLS` del backend |
| Todo responde 401 | Token vencido (480 min) o inexistente | Volver a iniciar sesion |
| 403 al listar bienes | Sesion con rol `Estudiante` | Es correcto: el alumno no consulta inventario |
| La camara no abre | Contexto no seguro (IP sin HTTPS) o permiso denegado | Usar localhost o HTTPS; revisar permisos del navegador |
| La app muestra datos viejos | `staleTime` de 30 s en TanStack Query | Refrescar la pantalla o esperar; el SW nunca cachea `/api` |
| `Port 5173 is already in use` | Otro proceso en el puerto | Cerrar el proceso anterior; no cambiar el puerto |
| El service worker no se actualiza | Se sirve `dist/` viejo | `npm run build` y recargar; el SW usa `autoUpdate` |

## 9. Nota de seguridad (npm audit)

`npm audit` reporta 4 vulnerabilidades **moderadas en dependencias de desarrollo**
(cadena `vite-plugin-pwa` -> `workbox-build` -> `glob`/`minimatch`). No afectan el
bundle de produccion (`npm audit --omit=dev` da 0). El fix automatico exige bajar
`vite-plugin-pwa` a 1.1.0, lo que rompe la configuracion actual; se deja como deuda
consciente hasta que exista una version parcheada compatible.
