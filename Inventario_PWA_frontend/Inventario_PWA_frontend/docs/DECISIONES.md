# Bitacora de decisiones

Registro corto de decisiones tecnicas: que se eligio, que se descarto y por que.
Se agrega una entrada nueva al final; no se reescriben las anteriores.

---

## 2026-11-18 - Stack base del frontend

**Contexto**: repositorio vacio. El backend Laravel 12 + Sanctum ya esta terminado
(99 tests) y su documentacion asume una PWA con escaner.

**Decision**: React 19 + TypeScript + Vite + Tailwind 4 + TanStack Query + Zustand +
React Router 7.

**Alternativas descartadas**:
- Vue 3: era la otra opcion que mencionaba la doc del backend, pero el equipo
  trabaja con React.
- Next.js: no hay SSR ni SEO que justifiquen un servidor Node; la app es interna y
  consume una API separada. Ademas complica el despliegue estatico de la PWA.

**Consecuencias**: build estatico (`dist/`) servible desde cualquier hosting; sin
capa de servidor propia.

---

## 2026-11-18 - TanStack Query en lugar de Redux o Context

**Contexto**: ~20 endpoints, listados paginados y mutaciones que invalidan listados
(crear bien, registrar detalle de auditoria).

**Decision**: TanStack Query para todo el estado de servidor. Zustand solo para
`auth` y `auditoriaActiva`.

**Motivo**: Redux obliga a escribir a mano loading, error, cache e invalidacion. Ese
es exactamente el problema que Query resuelve. El estado de servidor no es estado de
la aplicacion: es cache.

**Consecuencias**: prohibido cargar datos con `useEffect` + `useState`.

---

## 2026-11-18 - Token en localStorage

**Contexto**: Sanctum emite un token sin refresh (480 min).

**Decision**: `localStorage` (`inventario.token`).

**Tradeoff**: expone el token a XSS. La alternativa (solo memoria) obliga a
reautenticar en cada apertura de la PWA, inviable en laboratorios. La app no
renderiza HTML de terceros y no usa `dangerouslySetInnerHTML`.

---

## 2026-11-18 - El service worker no cachea la API

**Contexto**: una PWA de inventario podria cachear `/api/bienes` para "funcionar
offline".

**Decision**: precachear solo el shell; `/api` queda fuera del service worker
(`navigateFallbackDenylist`). Sin cache de API.

**Motivo**: mostrar inventario viejo en una auditoria produce discrepancias falsas y
decisiones incorrectas sobre bienes. Es peor que no tener datos.

**Consecuencias**: la app no funciona offline todavia. La solucion correcta es una
cola de escritura en IndexedDB, no cache de lectura (ver pendiente).

---

## 2026-11-18 - html5-qrcode para el escaner

**Contexto**: hay que leer QR y codigos de barras con la camara del celular.

**Decision**: `html5-qrcode`, la libreria que documenta el backend.

**Motivo**: soporta QR + EAN/Code128 con una sola API, sin WASM ni binarios, y ya
esta validada por el equipo del backend.

**Consecuencias**: ~370 kB. Se carga con `React.lazy` solo al abrir `/escaner`.

---

## 2026-11-18 - Ruta `/bienes/:cveBien` es contrato

**Contexto**: el backend genera QR con `FRONTEND_URL/bienes/{cve_bien}` y ademas
acepta la URL completa del QR al consultar `por-codigo`.

**Decision**: la ruta del detalle es exactamente `/bienes/:cveBien`.

**Consecuencias**: cambiarla invalida los QR ya impresos y pegados en los bienes.
Cualquier refactor de rutas debe mantener esa URL o exigir reimpresion.

---

## 2026-11-18 - Mapa de capacidades centralizado

**Contexto**: 4 roles con reglas de acceso distintas y 403 en casi todos los
endpoints.

**Decision**: un solo modulo (`src/lib/capacidades.ts`) con la matriz rol ->
capacidades. Los componentes consultan `puede(rol, capacidad)`.

**Motivo**: `rol === 'Administrador'` disperso en 40 componentes es imposible de
auditar y garantiza inconsistencias entre lo que se muestra y lo que el backend
permite.

**Consecuencias**: agregar una pantalla nueva implica declarar su capacidad.

---

## 2026-11-18 - Tailwind 4 sin archivo de config

**Decision**: `@tailwindcss/vite` + `@import 'tailwindcss'` y tokens con `@theme`
en `src/index.css`.

**Motivo**: menos archivos, menos friccion, y es el camino soportado por la version 4.

**Pendiente**: si se adopta shadcn/ui, revisar que los tokens `--color-*` se mapeen
a sus variables.

---

## 2026-11-18 - Sin ESLint en la primera version

**Decision**: no se configura ESLint todavia. La red de seguridad es
`tsc` en modo estricto (`npm run build`).

**Motivo**: evitar un setup de flat config a medias que de ruido sin aportar. Se
priorizo que el build y la PWA funcionen.

**Pendiente**: agregar `eslint` + `typescript-eslint` + `eslint-plugin-react-hooks`
y correrlo en CI. El script `npm run lint` ya existe y hoy falla por falta de config.

---

## 2026-11-18 - Vulnerabilidades moderadas de npm (deuda consciente)

**Contexto**: `npm audit` reporta 4 moderadas en `glob`/`minimatch`, cadena de
`vite-plugin-pwa` -> `workbox-build` (solo build).

**Decision**: no aplicar `npm audit fix --force`.

**Motivo**: el fix baja `vite-plugin-pwa` a 1.1.0, que es un cambio incompatible con
la configuracion actual. `npm audit --omit=dev` da 0 vulnerabilidades: el bundle de
produccion no esta afectado.

**Pendiente**: revisar cuando salga una version parcheada compatible.

---

## 2026-11-18 - Conexion a Supabase: pooler obligatorio

**Contexto**: el login devolvia 500 con
`SQLSTATE[08006] could not translate host name "db.<ref>.supabase.co"`.

**Diagnostico**: el host directo de Supabase publica **solo registro AAAA** (IPv6).
La maquina de desarrollo tiene unicamente IPv6 link-local (`fe80::`), sin salida
global, asi que libpq no encuentra direccion usable. La region se dedujo del rango
`2600:1f18::/33` cruzado con `ip-ranges.amazonaws.com` -> us-east-1.

**Decision**: usar el **session pooler** `aws-0-us-east-1.pooler.supabase.com:5432`
con usuario `postgres.<project-ref>`.

**Motivo**: es el unico camino IPv4 soportado por Supabase hoy. Se descarto el
transaction pooler (6543) porque rompe los prepared statements de PDO/Laravel, y
el add-on de IPv4 porque es pago.

**Consecuencias**: la configuracion de `.env` del backend deja de ser la cadena
"direct connection" del dashboard. Documentado en `docs/INSTALACION.md` 4.1.

---

## 2026-11-18 - Baseline de migraciones en la base de Supabase

**Contexto**: la base se importo con un dump SQL: 25 tablas de dominio existian
pero no habia tabla `migrations` ni `personal_access_tokens`, asi que el login
fallaba al insertar el token.

**Decision**: crear la tabla `migrations` y registrar como aplicadas solo las 5
migraciones cuyas tablas ya existian; luego `php artisan migrate --force` para
crear `cache`, `jobs` y `personal_access_tokens`.

**Motivo**: crear la tabla suelta dejaria la base inconsistente y cualquier
`migrate` futuro fallaria con "relation already exists".

**Consecuencias**: `migrate:status` ahora refleja la realidad. Nota: `sessions` y
`password_reset_tokens` no existen porque `SESSION_DRIVER=file` y no hay reset de
password; si algun dia se cambian esos drivers, hay que crear esas tablas.

---

## 2026-11-19 - Navegacion lateral en lugar de barra superior

**Contexto**: la primera version usaba un `header` con los enlaces en una fila
horizontal debajo del nombre del usuario.

**Decision**: mover la navegacion a un **riel lateral fijo** de 256 px en
escritorio (`lg:` en adelante) y a un **drawer off-canvas** en movil, abierto con
un boton en una barra superior minima.

**Motivo**: el producto crece a 4-5 modulos y una barra horizontal se desborda o
se vuelve un scroll horizontal ilegible. El lateral escala agregando items y
deja el area de trabajo completa a lo ancho.

**Consecuencias**:

- El contenido se desplaza con `lg:pl-64`; el riel usa `fixed`, no `sticky`, para
  no competir con el scroll de la pagina.
- En movil el drawer se cierra al navegar (efecto sobre `pathname`), con `Escape`
  y al tocar el fondo. Mientras esta abierto, `body` no scrollea.
- Los iconos son SVG inline: no se agrego ninguna libreria de iconos.
- Los enlaces siguen saliendo de `lib/capacidades.ts`; un rol sin modulos ve un
  mensaje en lugar de un menu vacio.

---

## 2026-11-19 - Modulo de prestamos y aterrizaje por rol

**Contexto**: Director y Estudiante solo tenian la capacidad `verPrestamos`, pero
no existia ninguna pantalla. Peor: `LoginPage` mandaba a todos a `/bienes`, que
responde 403 a esos dos roles, asi que entraban directo a "Sin acceso". El enlace
"Volver al inicio" de esa pantalla apuntaba otra vez a `/bienes`: bucle infinito.

**Decision**:

1. `rutaInicial(rol)` en `lib/capacidades.ts` devuelve la primera ruta que el rol
   puede abrir (`/bienes` para Administrador y Profesor, `/prestamos` para
   Director y Estudiante, `null` si no tiene ninguna).
2. La ruta indice `/` redirige con esa funcion, y el login aterriza en `/`.
3. `SinPermisoPage` enlaza a `rutaInicial`, no a `/bienes`.
4. Nueva seccion `/prestamos` con tres pantallas: listado con pestanas
   (`Mis solicitudes` / `A mi cargo` / `Todos` solo admin), formulario de
   solicitud y detalle con la accion de devolver.

**Motivo**: es el unico modulo que le da pantalla a dos de los cuatro roles. El
backend ya lo soportaba completo.

**Consecuencias**:

- Las pestanas se derivan de la capacidad, no del rol escrito a mano: `general`
  solo aparece con `gestionarInventario` porque responde 403 al resto.
- El boton "Registrar devolucion" solo se muestra si el prestamo esta `aprobado`
  **y** el usuario figura como solicitante. El detalle no trae el `cve_persona`
  de la sesion, asi que se comprueba contra el listado `solicitados`.
- Un prestamo en estado legacy `activo` muestra una explicacion en vez del boton:
  el backend exige `aprobado` para devolver.
- Pendiente para otra entrega: `aceptar` y `confirmar-devolucion` (acciones del
  encargado), y las vistas de reportes.

---

## 2026-11-22 - Alcance real del rol Estudiante

**Contexto**: el PDF de diseno original (54 paginas) define 13 procesos para el
alumno y describe `alumnos.inscrito` como "filtro critico en la logica de negocio
para permitir o denegar prestamos". Se comparo contra el backend real.

**Hallazgo**: `alumnos.inscrito` y `alumnos.activo` **no se leen en ningun lado**.
`PrestamosService::solicitar()` valida seis condiciones del bien y ninguna del
alumno, asi que un estudiante con `inscrito = false` puede pedir prestado igual.
`matricula` tampoco se usa: el login es por `usuario` y el prestamo por `cve_bien`.

**Decision**: no se inventa la regla en el front. Se documenta como deuda de
backend y se ajusta solo lo que el contrato actual permite.

**Ajustes aplicados**:

1. La pestana "A mi cargo" se oculta al rol Estudiante. Un alumno nunca es
   encargado de bienes; los 20 registros que veia vienen de un dato mal cargado
   del dump.
2. El enlace "Ver ficha del bien" del detalle se muestra solo con
   `verInventario`. Antes apuntaba a `/bienes/{id}`, que responde 403 al alumno:
   era un callejon sin salida.
3. "Observaciones" pasa a "Motivo del prestamo" en el formulario y "Motivo" en el
   detalle, alineado con el proceso 04 del PDF. El campo de la API sigue siendo
   `observaciones`.

**Consecuencias**: las pestanas se calculan con una lista derivada del rol y una
vista activa que cae a la primera permitida si el rol cambia, en vez de pedir un
403. De los 13 procesos del PDF, los cerrables solo con front ya estan; el resto
necesita backend (ver Pendientes).

---

## 2026-11-22 - "Solicitar" como modulo propio

**Contexto**: el formulario de solicitud vivia en `/prestamos/nuevo`, una sub-ruta
del modulo de prestamos.

**Decision**: pasa a ser un modulo de primer nivel.

1. Capacidad nueva `solicitarPrestamo`. La tienen los cuatro roles porque
   `POST /prestamos` no valida rol: cualquier usuario autenticado puede pedir.
2. Ruta `/solicitar`, protegida con esa capacidad.
3. Entrada "Solicitar" en el menu lateral, inmediatamente despues de "Préstamos".
4. `/prestamos/nuevo` queda como redireccion a `/solicitar` para no romper
   enlaces viejos.

**Consecuencias**:

- El modulo `Préstamos` queda como consulta: listado con pestanas y detalle.
- El alta de solicitudes es un modulo aparte con su propia entrada en el menu.
- El boton "Solicitar" del listado se mantiene como atajo hacia el modulo; no es
  el modulo.
- De paso se corrigio el voseo que habia quedado en textos de UI: "Elegí" ->
  "Elige", "Todavía no pediste" -> "Aún no has solicitado". La UI usa español
  neutro; el voseo es solo para la conversacion.

---

## 2026-11-22 - Texto libre sin caracteres especiales

**Contexto**: el campo "Motivo del préstamo" aceptaba cualquier caracter, incluidos
simbolos y etiquetas.

**Decision**: una regla unica en `src/lib/texto.ts` (`limpiarTexto`), aplicada al
escribir y otra vez antes de enviar. Permite letras con acentos y enie, numeros,
espacio, salto de linea y puntuacion basica: `. , ; : ( ) ¿ ? ¡ ! " ' -`.
Descarta todo lo demas.

**Motivo**: evitar simbolos (`@ # $ % & * + = _ | { } [ ] < > \ ^ ~ /`) y
etiquetas en un campo de texto libre, sin bloquear el espanol.

**Consecuencias**:

- Se aplica al buscador y al motivo. El caracter simplemente no aparece: no hay
  error que corregir ni mensaje que explique un rechazo.
- La barra `/` tambien se descarta, asi que "3/4" queda "34". Si hace falta, se
  agrega a la lista de permitidos.
- Es UX, **no seguridad**: el backend sigue siendo la autoridad y debe validar
  por su cuenta. El front no reemplaza esa validacion.
- La funcion es reutilizable: cualquier formulario nuevo puede importarla.

---

## Pendientes priorizados

1. **Cola offline de escaneos (IndexedDB + Dexie)**: es el riesgo real del producto.
   Los laboratorios no tienen red confiable y el backend no tiene alta masiva.
   Diseno: encolar `POST /auditorias/{id}/detalles`, reintentar al recuperar
   conexion, mostrar contador de pendientes en la UI.
2. **Vistas de reportes** (9 endpoints): empezar por resguardo individual y
   movimiento interno con `react-to-print`.
3. **ESLint** en CI.
4. **Prestamos**: faltan las acciones del encargado (`aceptar`,
   `confirmar-devolucion`). Solicitud y devolucion del alumno ya estan.
5. **Graficas** de conteo con Recharts (ya instalado).
6. **Backend — validar al alumno en `solicitar()`**: `alumnos.inscrito` y
   `alumnos.activo` no se leen. Es el "filtro critico" del PDF.
7. **Backend — payload de `bienesDisponibles`**: agregar `estado_fisico`,
   `cve_aula` y tipo. Sin eso no se pueden cumplir los procesos 02 y 03 del PDF
   (filtrar por tipo/ubicacion, ver estado fisico).
8. **Backend — modelo de devolucion**: decidir si se mantiene `por_devolver` con
   confirmacion del encargado o se vuelve al cierre directo del alumno que
   describe el PDF (proceso 11).
9. **Backend — `PUT`/`DELETE /prestamos/{id}`** para editar o cancelar una
   solicitud pendiente (proceso 05), y un estado `recibido` (proceso 07).
