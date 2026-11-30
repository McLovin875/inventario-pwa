# Contrato de la API consumida

Fuente de verdad: `Inventario_PWA_Backend` (`app/Http/Resources`, `routes/api.php`,
`docs/frontend-*.md`). Si algo no coincide, gana el backend: se corrige
`src/types/api.ts` y los usos.

## 1. Convenciones generales

- Base: `VITE_API_URL`, por defecto `http://localhost:8000/api`.
- Autenticacion: `Authorization: Bearer <token>` (Sanctum). Sin cookies
  (`supports_credentials: false`).
- Todo viaja en JSON; las respuestas vienen envueltas en `data`.
- Fechas de listados: `d/m/Y`. `fecha_generacion` de encabezados: `Y-m-d H:i:s`.

## 2. Envoltorios

Recurso individual:

```json
{ "data": { "...": "..." }, "message": "opcional" }
```

Coleccion paginada (`Resource::collection`):

```json
{
  "data": [ { "...": "..." } ],
  "links": { "first": "...", "last": "...", "prev": null, "next": "..." },
  "meta": {
    "current_page": 1, "from": 1, "last_page": 3,
    "per_page": 20, "to": 20, "total": 47, "path": "..."
  }
}
```

## 3. Errores

| Codigo | Significado | Manejo en el front |
|---|---|---|
| 401 | Sin token o token vencido | Limpia sesion y redirige a `/login` |
| 403 | Rol sin permiso o recurso ajeno | Mensaje "No tienes permisos para esta accion" |
| 404 | Recurso inexistente | Mensaje del backend |
| 422 | Validacion fallida | `errors.<campo>[0]` se muestra bajo el input |
| 429 | Throttle de login (10/min) | Mensaje de espera |
| 5xx | Falla del servidor | Mensaje generico |

`ApiError` (`src/lib/api.ts`) expone `status`, `message` y `erroresDeValidacion`.

## 4. Autenticacion

```
POST /api/login          { usuario, contrasena }  -> { token, usuario: { cve_usuario, nombre, rol } }
POST /api/logout                                  -> 204
GET  /api/me                                      -> { data: usuario }
```

Roles: `Administrador`, `Profesor`, `Estudiante`, `Director` (el backend puede
devolver otros; el front los normaliza a `Desconocido` sin asumir permisos).

## 5. Bienes

```
GET    /api/bienes?per_page=20&page=1&vista=&cve_aula=&cve_edificio=
GET    /api/bienes/{cve_bien}
GET    /api/bienes/por-codigo/{codigo}
POST   /api/bienes
PUT    /api/bienes/{cve_bien}
DELETE /api/bienes/{cve_bien}                  (papelera)
PUT    /api/bienes/{cve_bien}/restaurar
DELETE /api/bienes/{cve_bien}/purgar
POST   /api/bienes/{cve_bien}/foto             (multipart)
GET    /api/bienes/{cve_bien}/foto             (proxy autenticado de la imagen)
```

`GET /api/bienes/por-codigo/{codigo}` acepta **tres formatos** de escaneo:

| Origen | Ejemplo |
|---|---|
| QR (URL del front) | `http://localhost:5173/bienes/12` |
| Codigo de barras | `EQ-01-0021-0000007` |
| Identificador (no_serie) | `0000007` |

Respuesta: `{ data: Bien, qr_url }`. Errores: `403` bien ajeno (profesor) o alumno,
`404` codigo desconocido.

Listado usa `BienResumenResource` (campos reducidos); el detalle usa `BienResource`.
Estados fisicos validos: `bueno`, `regular`, `deteriorado` (no existe `reparacion`).

## 6. Auditorias

```
GET    /api/auditorias?per_page=50
POST   /api/auditorias                          { observaciones_generales? }
GET    /api/auditorias/{cve_auditoria}
POST   /api/auditorias/{cve_auditoria}/detalles
PUT    /api/auditorias/{cve_auditoria}/detalles/{cve_auditoria_det}
DELETE /api/auditorias/{cve_auditoria}/detalles/{cve_auditoria_det}
```

Alta de detalle:

```json
{
  "cve_bien": 12,
  "encontrado": true,
  "estado_encontrado": "regular",
  "observaciones_evidencia": "texto, max 500"
}
```

- `201` al registrar. `422` si el bien ya esta en esa auditoria.
- Si `estado_encontrado` difiere del estado del bien, el backend actualiza
  `bienes.estado_fisico` y deja bitacora "Revision de Inventario".
- El detalle devuelve `coincide_estado`: `false` = discrepancia (se pinta en rojo).

Reglas de acceso: Profesor crea y ve solo sus auditorias y registra solo bienes
donde es encargado; Administrador ve todas; Director crea propias pero no ve ajenas;
Estudiante recibe 403.

## 7. Reportes (endpoints listos, vistas pendientes)

```
GET /api/reportes/resguardo-individual/{persona}?cve_aula=
GET /api/reportes/encabezado-reporte/{persona}
GET /api/reportes/encabezado-direccion/{persona}
GET /api/reportes/movimiento-interno/{prestamo}
GET /api/reportes/bajas?cve_adscripcion=
GET /api/reportes/mantenimiento?estado_fisico=deteriorado
GET /api/reportes/trazabilidad/{bien}
GET /api/reportes/valor-por-aula
GET /api/reportes/prestamos-no-devueltos
GET /api/reportes/conteo-estado-fisico
GET /api/reportes/conteo-estado-prestamo
```

Notas:
- `cve_adscripcion` solo tiene efecto para el administrador.
- Los reportes por persona solo los pide el propio dueno o el administrador.
- Los conteos devuelven `[{ valor, total }]` sobre bienes activos.

## 8. Catalogos (informacion)

```
GET /api/informacion/aulas
GET /api/informacion/edificios
GET /api/informacion/tipos-aula
GET /api/informacion/tipos-bien
GET /api/informacion/familias/tipo/{tipo}
GET /api/informacion/articulos/familia/{familia}
GET /api/informacion/marcas
GET /api/informacion/modelos
GET /api/informacion/profesores
GET /api/informacion/personal/carrera/{carrera}
GET /api/informacion/bienes
GET /api/informacion/bienes/disponibles
GET /api/informacion/bien/qr/{bien}
GET /api/informacion/aulas/edificio/{edificio}
GET /api/informacion/valor-bienes-cargo/{aula}
GET /api/informacion/valor-bienes-cargo-detalle/{aula}
GET /api/informacion/bienes-por-aula/{aula}
```

Estos son candidatos a cache de larga duracion en el cliente: cambian poco y se
piden una vez por sesion.

## 9. Prestamos

Flujo de tres estados utiles: `pendiente` (solicitado) -> `aprobado` (aceptado por
el encargado) -> `por_devolver` (el solicitante devolvio) -> `devuelto`
(confirmado por el encargado). El administrador salta pasos: aprueba al crear y
cierra al devolver.

### `GET /api/prestamos?vista=&per_page=&page=`

- `vista`: `solicitados` (**default**) | `recibidos` | `general`.
- `solicitados` = pedidos por el actor. `recibidos` = prestamos sobre bienes de
  los que el actor es encargado. `general` = historial completo, **solo
  administrador** (403 al resto).
- Devuelve `PrestamoResumenResource::collection()`:

```json
{
  "data": [
    {
      "cve_prestamo": 5,
      "estado_prestamo": "aprobado",
      "bien": {
        "cve_bien": 39,
        "identificador": "SN-039-730",
        "nombre": "0130 - PONCHERAS DE ACERO CON TAZAS",
        "encargado": { "cve_persona": 2, "nombre": "Maria Lopez" }
      },
      "solicitante": { "cve_persona": 8, "nombre": "Sofia Hernandez" }
    }
  ],
  "links": {},
  "meta": {}
}
```

**El resumen no trae fechas.** Las fechas solo existen en el detalle.

### `GET /api/prestamos/{cve_prestamo}`

Acceso: solicitante, encargado del bien o administrador. Devuelve
`PrestamoResource` con `fecha_solicitud`, `fecha_devolucion_pactada`,
`fecha_devolucion_real`, `observaciones`, `bien.estado_fisico` y `solicitante`.

### `POST /api/prestamos`

```json
{ "cve_bien": 76, "fecha_devolucion_pactada": "2026-12-01", "observaciones": "opcional" }
```

- `cve_bien` obligatorio y existente.
- `fecha_devolucion_pactada` opcional, `date` y **`after:now`**.
- `observaciones` opcional, maximo 500 caracteres.
- 201. El estado resultante es `aprobado` si el solicitante es administrador y
  `pendiente` en cualquier otro caso.
- Rechazos 422: bien en papelera, no disponible, sin encargado, propio bien, o
  con un prestamo en curso.

### `POST /api/prestamos/{id}/devolver`

Solo el **solicitante** (403 si no) y solo si el estado es **`aprobado`** (422 si
no: `"Solo se pueden devolver prestamos aprobados."`). Pasa a `por_devolver`; el
administrador lo cierra directo en `devuelto`.

### `POST /api/prestamos/{id}/aceptar` y `/confirmar-devolucion`

Solo administrador o **encargado del bien**. `aceptar` lleva `pendiente ->
aprobado`; `confirmar-devolucion` lleva `por_devolver -> devuelto`.

### `GET /api/informacion/bienes/disponibles`

Unico catalogo de bienes accesible al Estudiante: devuelve los bienes con
`estado_prestamo = 'disponible'` y `activo = true`, **sin filtro de propiedad**.
Campos: `cve_bien`, `no_serie`, `nombre`, `codigo_qr`, `nombre_modelo`,
`nombre_marca`, `nombre_encargado`.

### Estados reales en la base

Ademas de `pendiente`, `aprobado`, `por_devolver`, `devuelto`, `rechazado` y
`cancelado`, el dump original dejo valores **`activo`** y **`devuelto`** sin
`CHECK CONSTRAINT`. Un prestamo `activo` **no se puede devolver** porque el
servicio exige `aprobado`.

## 10. Matriz de aislamiento por rol (verificada 2026-11-19)

Ejecutada contra la API real con cada usuario demo (`password`). `ok:N` = 200 con
N resultados; `403` = sin permiso.

| Usuario | Rol | bienes | auditorias | prestamos | reportes | catalogos |
|---|---|---|---|---|---|---|
| admin | Administrador | ok:100 | ok:2 | ok:0 (solicitados) | ok:0 | ok:6 |
| director | Director | 403 | 403 | ok:0 (solicitados) | 403 | ok:6 |
| profesor | Profesor | ok:54 | ok:0 | ok:2 | ok:0 | ok:6 |
| alumno | Estudiante | 403 | 403 | ok:5 | 403 | ok:6 |
| jorge.rivas | Profesor | ok:20 | ok:0 | ok:0 | ok:0 | ok:6 |
| diana.vargas | Profesor | ok:0 | ok:0 | ok:0 | ok:0 | ok:3 |

Vistas de prestamos (`?vista=`):

| Usuario | solicitados | recibidos | general |
|---|---|---|---|
| admin | 0 | 57 | 57 |
| director | 0 | 6 | 403 |
| profesor | 2 | 20 | 403 |
| alumno | 5 | 20 | 403 |

Conclusiones:

- El aislamiento **funciona**: el profesor ve 54 de 100 bienes (los suyos), el
  alumno ve 5 prestamos (los suyos) y 403 en inventario.
- `?vista=` por defecto es `solicitados`. Para el listado completo el admin usa
  `general`; profesor y alumno reciben 403 en `general`.
- Los catalogos tambien se filtran: `diana.vargas` ve 3 aulas, no 6.
- **Discrepancia con la doc del backend**: dice que el Director crea auditorias;
  el codigo responde 403. El front sigue al codigo.

## 11. Supuestos a validar con el backend

1. El rol `Estudiante` puede consultar **sus propios** prestamos. **Verificado**
   el 2026-11-19: `?vista=solicitados` devuelve 5 para el alumno demo.
2. `GET /api/me` devuelve `{ data: { cve_usuario, nombre, rol } }` con la misma
   forma que el login. El front no depende de el todavia (usa la sesion guardada).
3. No hay endpoint de alta masiva de detalles de auditoria: cada escaneo es un
   `POST` individual. Por eso la cola offline (pendiente) debe serializar los POST.
