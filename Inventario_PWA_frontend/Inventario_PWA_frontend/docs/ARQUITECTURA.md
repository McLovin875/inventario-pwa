# Arquitectura del frontend

## 1. Stack y por que

| Pieza | Eleccion | Motivo |
|---|---|---|
| Framework | React 19 | Stack del equipo |
| Build | Vite 8 | Arranque instantaneo, HMR, y el backend ya asume `:5173` |
| Lenguaje | TypeScript (strict) | El contrato de la API es rico y cambia: los tipos evitan errores en runtime |
| Estado de servidor | TanStack Query 5 | Cache, deduplicacion, reintentos y invalidacion sin `useEffect` manual |
| Estado de UI/sesion | Zustand 5 | Solo `auth` y `auditoriaActiva`; no reemplaza a Query |
| Ruteo | React Router 7 | `BrowserRouter` + rutas anidadas con layout |
| Formularios | react-hook-form + zod | Formularios densos (15+ campos) sin re-render por tecla |
| Estilos | Tailwind CSS 4 (`@tailwindcss/vite`) | Sin archivo de config: los tokens viven en `src/index.css` con `@theme` |
| PWA | vite-plugin-pwa 2 | Manifest, service worker y precache del shell |
| Escaner | html5-qrcode | QR + Code128/EAN con camara trasera; es lo que documenta el backend |
| Offline (pendiente) | Dexie (IndexedDB) | Cola de escaneos para laboratorios sin red |
| Graficas (pendiente) | Recharts | Los 2 endpoints de conteo |

## 2. Estructura de carpetas

```
src/
  components/     Piezas de UI reutilizables (layout, estados, insignias)
  hooks/          Hooks con logica reutilizable (imagen protegida)
  lib/            Infraestructura: api, token, capacidades, queryClient
  pages/          Una carpeta por pantalla, sin logica de red fuera de useQuery
  stores/         Zustand: auth y auditoria activa
  types/          Tipos del contrato de la API
  App.tsx         Mapa de rutas
  main.tsx        Providers, service worker y manejo de 401
```

Regla: `lib/` no importa de `pages/` ni de `components/`. El flujo va en un solo
sentido: `pages` -> `hooks`/`stores` -> `lib` -> `types`.

## 3. Flujo de datos

```
Componente (useQuery/useMutation)
        |
        v
lib/api.ts  (fetch + Bearer + manejo de errores)
        |
        v
API Laravel  ->  { data: ... } o { data: [...], links, meta }
```

- **Toda** llamada HTTP pasa por `lib/api.ts`. No hay `fetch` suelto en componentes.
- El token se inyecta automaticamente desde `lib/token.ts`.
- `401` -> se borra el token, se limpia la cache y se redirige a `/login`
  (registrado en `main.tsx`).
- `422` -> `ApiError.erroresDeValidacion` expone `errors` por campo.
- Las imagenes autenticadas usan `apiBlob` + `useImagenProtegida` porque el proxy
  de foto exige `Authorization`: un `<img src>` directo devolveria 401.

## 4. Autenticacion

1. `POST /api/login` con `usuario` + `contrasena` -> `{ token, usuario }`.
2. El token Sanctum se guarda en `localStorage` (`inventario.token`) y el usuario
   normalizado en `inventario.sesion`.
3. Cada request agrega `Authorization: Bearer <token>`.
4. El backend expira el token a los 480 min (`SANCTUM_TOKEN_EXPIRATION`). No hay
   refresh token: al vencer, cualquier llamada devuelve 401 y la app vuelve al login.
5. `POST /api/logout` invalida el token en el servidor; si falla (sin red), la
   sesion local se limpia igual.

**Tradeoff aceptado**: guardar el token en `localStorage` lo expone a XSS. La
alternativa (memoria) obligaria a loguearse cada vez que se cierra la PWA, lo que
es inviable en campo. La app no renderiza HTML de terceros.

## 5. Roles y capacidades

`src/lib/capacidades.ts` es el unico lugar donde se decide que ve cada rol:

| Rol | Inventario | Auditorias | Reportes | Prestamos |
|---|---|---|---|---|
| Administrador | ver + gestionar | todas | todos | todos |
| Profesor | ver (solo suyos) | propias | propios | solicitudes + recibidos |
| Director | - | - | - | recibidos (solo sus bienes) |
| Estudiante | - | - | - | solicitudes propias |

Verificado contra la API real el 2026-11-19: el Director recibe **403** en
`/bienes`, `/auditorias`, `/reportes` y en `?vista=general` de prestamos. La
documentacion del backend dice que el Director puede crear auditorias; el codigo
dice lo contrario (`abort(403, 'Solo profesores y administradores...')`). Manda
el codigo.

Esto es **UX, no seguridad**. El backend valida cada request y responde 403. Un
componente nunca compara el rol a mano: llama a `puede(rol, 'capacidad')`.

## 6. PWA: que se cachea y que no

- El service worker (`vite-plugin-pwa`, estrategia `generateSW`) precachea
  **solo el shell**: HTML, JS, CSS, SVG y fuentes.
- **Nunca** se cachean respuestas de `/api`. `navigateFallbackDenylist: [/^\/api\//]`
  lo garantiza. Un `/api/bienes` cacheado mostraria inventario viejo y haria perder
  auditorias.
- `registerType: 'autoUpdate'`: al publicar, la version nueva se activa sola.
- La app no funciona offline todavia: las pantallas fallan sin red. La unica
  mitigacion pendiente es la cola de escaneos en IndexedDB.

## 7. Rendimiento

- `EscanerPage` se carga con `React.lazy`: `html5-qrcode` (~370 kB) solo se
  descarga al abrir el escaner.
- Bundle inicial ~440 kB (136 kB gzip).
- `staleTime` 30 s y `refetchOnWindowFocus: false`: en movil, volver a la app no
  dispara una rafaga de peticiones.
- Los errores 4xx no se reintentan (reintentar un 403 no lo arregla).

## 8. Decisiones de diseno relevantes

- **Un solo cliente HTTP**: centralizar permite agregar headers, reintentos o
  logging sin tocar componentes.
- **Tipos espejo del backend**: `src/types/api.ts` refleja los `*Resource` de
  Laravel. Si el backend cambia, el compilador marca todos los usos.
- **Ruta `/bienes/:cveBien` es contrato**: el QR impreso apunta ahi. Cambiarla
  invalida los QR ya pegados en los bienes.
- **Una pantalla = un archivo de page**: sin capas vacias de "services" que solo
  reenvian llamadas.
