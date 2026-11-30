# Préstamos — flujo del alumno

Objetivo: que el rol Estudiante pueda ver sus solicitudes, pedir un préstamo y registrar la devolución.
Branch: `main` (sin commits) · Entrega: un solo PR · Runner: `npm run build` + verificación manual contra la API.

## Specs

**S1 — Aterrizaje por rol.** Después del login, cada rol debe caer en una ruta que puede abrir. Hoy `LoginPage` manda a `/bienes`, que da 403 al Estudiante y al Director. El Estudiante debe aterrizar en `/prestamos`.

**S2 — Listado de solicitudes propias.** `GET /prestamos?vista=solicitados&per_page=20` devuelve `{ data, links, meta }` con items `PrestamoResumen`:
`cve_prestamo`, `estado_prestamo`, `bien: { cve_bien, identificador, nombre, encargado: { cve_persona, nombre } | null }`, `solicitante: { cve_persona, nombre } | null`.
El resumen **no incluye fechas**; las fechas solo vienen en el detalle.

**S3 — Solicitar un préstamo.** Formulario con:
- bien elegido de `GET /informacion/bienes/disponibles` (devuelve `cve_bien`, `no_serie`, `nombre`, `codigo_qr`, `nombre_modelo`, `nombre_marca`, `nombre_encargado`; sin filtro de propiedad, accesible al Estudiante);
- `fecha_devolucion_pactada` opcional, `date` y `after:now`;
- `observaciones` opcional, máximo 500 caracteres.
`POST /prestamos` → 201 con `message: "Solicitud de préstamo registrada, pendiente de aceptación."` y `data: Prestamo`.

**S4 — Registrar devolución.** `POST /prestamos/{id}/devolver` solo funciona si `estado_prestamo === 'aprobado'` (si no, 422 "Solo se pueden devolver préstamos aprobados.") y solo el solicitante (si no, 403). Respuesta: `message: "Devolución registrada, pendiente de confirmación del encargado."`

**S5 — Estados legacy.** La base tiene valores fuera del enum documentado (`activo`, `devuelto`). Un préstamo `activo` **no se puede devolver** (el backend exige `aprobado`). La UI no debe ofrecer el botón en ese caso y debe explicar el motivo en vez de mostrar un 422.

**S6 — Vistas por rol.** `vista` acepta `solicitados` | `recibidos` | `general`. `general` responde 403 a todo el que no sea Administrador. La pantalla muestra pestañas solo para las vistas que el rol puede pedir: "Mis solicitudes" y "A mi cargo" para todos; "Todos" solo para Administrador.

**S7 — Navegación.** El menú lateral muestra "Préstamos" a todo rol con la capacidad `verPrestamos` (Administrador, Profesor, Director, Estudiante).

## Tasks

| ID | Spec | Ruta | Estado |
|---|---|---|---|
| T1 | S2, S3, S5 | inline | hecho — `PrestamoResumen`, `Prestamo`, `BienDisponible`, `VistaPrestamos` y `activo` en el union |
| T2 | S2, S6, S7 | inline | hecho — `PrestamosPage` con pestanas + enlace "Préstamos" en el menú |
| T3 | S3 | inline | hecho — `SolicitarPrestamoPage` con busqueda sobre los 54 disponibles |
| T4 | S4, S5 | inline | hecho — `PrestamoDetallePage` + `InsigniaPrestamo` |
| T5 | S1 | inline | hecho — `rutaInicial()` + `Inicio` + `SinPermisoPage` sin bucle |
| T6 | todas | inline | hecho — build OK y contrato verificado contra la API |

## Log

**L1** — *"ok aver hay quet termina lode alumno premro ok?"* — autoriza implementar el flujo del alumno antes que el resto.

**L2** — Contrato verificado leyendo `PrestamoController`, `StorePrestamoRequest`, `PrestamoResource`, `PrestamoResumenResource`, `PrestamosService::devolver` y `InformacionService::bienesDisponibles`.

**L3** — Medido con el usuario `alumno` contra la API real: 5 solicitudes (3 `aprobado`, 2 `pendiente`), 20 recibidos, 54 bienes disponibles. El detalle #5 trae `fecha_solicitud`, `fecha_devolucion_pactada` y `solicitante`.

**L4** — Verificacion sin mutar datos:
- `POST /prestamos` con `cve_bien: 999999` -> 422 `"El bien indicado no existe."` (el payload llega al validador y no se crea nada).
- `POST /prestamos/2/devolver` (estado `pendiente`) -> 422 `"Solo se pueden devolver prestamos aprobados."` (confirma la condicion que usa la UI).
- El camino feliz de crear y devolver **no se ejecuto contra la base compartida** para no dejar registros de prueba.

**L5** — Analisis del PDF `Aplicacion de inventario doc.docx.pdf` (54 paginas) contra el esquema real:
- La tabla `alumnos` del PDF y la migracion son identicas.
- `alumnos.inscrito` (que el PDF llama "filtro critico para permitir o denegar prestamos") **no se lee en ningun lado**: `PrestamosService::solicitar()` valida seis condiciones del bien y ninguna del alumno. Igual con `alumnos.activo` y `matricula`.
- `GET /informacion/bienes/disponibles` devuelve 7 campos y **no** trae `estado_fisico`, `cve_aula` ni tipo: los procesos 02 y 03 del PDF no son alcanzables desde el front.
- El PDF no tiene `por_devolver`: su trigger cierra el prestamo cuando el alumno devuelve. El backend agrego el paso intermedio y movio la confirmacion al encargado. Ahi nace el conflicto del proceso 11.

**L6** — Ajustes de alcance autorizados por el usuario (`"si"`):
- Pestana "A mi cargo" oculta para el rol Estudiante (los 20 registros eran un dato mal cargado).
- "Ver ficha del bien" condicionado a `verInventario`: apuntaba a `/bienes/{id}`, que da 403 al alumno.
- "Observaciones" -> "Motivo del prestamo" (formulario) y "Motivo" (detalle).
- Verificado: `npm run build` OK, `impeccable detect` -> `[]`.

**L7** — El usuario pidio que "solicitar los prestamos tenga su modulo que sea aparte". Implementado:
- Capacidad `solicitarPrestamo` en `lib/capacidades.ts`, asignada a los 4 roles.
- Ruta `/solicitar` (antes `/prestamos/nuevo`), con `RutaProtegida capacidad="solicitarPrestamo"`.
- Entrada "Solicitar" en el menu lateral con icono propio.
- `/prestamos/nuevo` redirige a `/solicitar`.
- Textos de UI pasados a español neutro (se elimino el voseo: "Elegí" -> "Elige", "Todavía no pediste" -> "Aún no has solicitado").
- Verificado: build OK, `impeccable detect` -> `[]`.

**L8** — El usuario pidio que "no se pueda escribir caracteres especiales". Implementado en `src/lib/texto.ts`:
- `limpiarTexto()` permite letras con acentos y enie, numeros, espacio, salto de linea y puntuacion basica; descarta simbolos.
- Aplicado al buscador y al motivo del formulario, al escribir y otra vez antes de enviar.
- Se agrego la leyenda "Solo letras, números y puntuación básica." debajo del motivo.
- Probado con node: acentos y `¿?¡!` intactos, `@ < > /` y emoji descartados, saltos de linea conservados.
- Verificado: build OK (221 modulos), `impeccable detect` -> `[]`.
