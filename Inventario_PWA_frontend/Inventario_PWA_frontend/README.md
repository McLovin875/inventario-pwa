# Inventario PWA - Frontend

PWA de control de inventario de bienes (alta, prestamos, auditorias con escaner QR y
reportes). Consume la API Laravel del repositorio `Inventario_PWA_Backend`.

## Stack

React 19 + TypeScript + Vite + Tailwind CSS 4 + TanStack Query + Zustand +
React Router + react-hook-form/zod + vite-plugin-pwa + html5-qrcode.

Detalle de cada decision y por que: [docs/ARQUITECTURA.md](docs/ARQUITECTURA.md).

## Inicio rapido

```bash
npm install
cp .env.example .env.local   # ajustar VITE_API_URL si el backend no esta en :8000
npm run dev
```

La app queda en `http://localhost:5173`. **El puerto no es negociable**: el backend
solo autoriza ese origen por CORS (`backend/config/cors.php`).

El backend debe estar corriendo (`php artisan serve`, puerto 8000) y con
`FRONTEND_URL=http://localhost:5173` en su `.env`.

## Scripts

| Comando | Que hace |
|---|---|
| `npm run dev` | Servidor de desarrollo en `:5173` (strictPort) |
| `npm run build` | Typecheck (`tsc -b`) + build de produccion en `dist/` |
| `npm run typecheck` | Solo tipos, sin emitir |
| `npm run preview` | Sirve `dist/` en `:4173` (incluye el service worker) |
| `npm run lint` | ESLint (pendiente de configurar, ver docs/DECISIONES.md) |

## Documentacion

| Documento | Contenido |
|---|---|
| [docs/INSTALACION.md](docs/INSTALACION.md) | Requisitos, instalacion, variables de entorno, problemas comunes |
| [docs/ARQUITECTURA.md](docs/ARQUITECTURA.md) | Stack, estructura de carpetas, flujos, reglas de la PWA |
| [docs/CONTRATO-API.md](docs/CONTRATO-API.md) | Endpoints, envoltorios, errores y reglas por rol |
| [docs/CONVENCIONES.md](docs/CONVENCIONES.md) | Nombres, idioma del codigo y de la UI, reglas de escritura |
| [docs/DECISIONES.md](docs/DECISIONES.md) | Bitacora de decisiones tecnicas con fecha y motivo |

## Estado actual

Implementado:

- Login con Sanctum y sesion persistente (480 min, sin refresh token).
- Rutas protegidas y mapa de capacidades por rol.
- Listado paginado de bienes, busqueda por codigo y detalle (con foto autenticada).
- Escaner QR / codigo de barras con registro en auditoria.
- Alta y consulta de auditorias con marcado de discrepancias de estado fisico.

Pendiente (ver docs/DECISIONES.md y docs/CONTRATO-API.md):

- Vistas de reportes (9 endpoints ya disponibles en el backend).
- Cola offline en IndexedDB para escaneos sin red.
- ESLint.
- Prestamos (pantallas de solicitud, aceptacion y devolucion).
