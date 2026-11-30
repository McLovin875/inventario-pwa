# Endpoints Completos - SIEst API v1

## Base URL
```
Desarrollo Apache: http://localhost/pwa_inventario_backend/api/v1
Desarrollo Composer: http://localhost:8082/api/v1
```

---

## Authentication

| Método | Endpoint | Auth | Descripción |
|--------|----------|------|-------------|
| POST | `/api/v1/login` | No | Iniciar sesión |
| POST | `/api/v1/refresh-token` | No | Renovar token |

## Sincronización offline-first

| Método | Endpoint | Auth | Descripción |
|--------|----------|------|-------------|
| POST | `/api/v1/sync/push` | Sí | Aplicar lote idempotente |
| GET | `/api/v1/sync/pull` | Sí | Descargar cambios o estado completo |
| GET | `/api/v1/sync/estado` | Sí | Consultar conteos de sincronización |
| POST | `/api/v1/bienes/{id}/foto` | Sí | Subir foto diferida con `X-Client-Op-Id` |

---

## Alumno

| Método | Endpoint | Auth | Descripción |
|--------|----------|------|-------------|
| POST | `/api/v1/prestamos/solicitar` | Sí | Solicitar préstamo |
| GET | `/api/v1/prestamos/no-devueltos/@cve_persona` | Sí | Mis préstamos no devueltos |
| GET | `/api/v1/prestamos/aceptados/persona/@id` | Sí | Préstamos aceptados |

---

## Profesor

| Método | Endpoint | Auth | Descripción |
|--------|----------|------|-------------|
| POST | `/api/v1/profesor/inventario` | Sí | Registrar bien |
| GET | `/api/v1/profesor/aulas` | Sí | Aulas encargadas |
| GET | `/api/v1/profesor/aulas/@id` | Sí | Detalle aula |
| POST | `/api/v1/prestamos/solicitar` | Sí | Solicitar préstamo |
| GET | `/api/v1/profesor/inventario` | Sí | Bienes de mis aulas |

---

## Administrador

### Inventario
| Método | Endpoint | Auth | Descripción |
|--------|----------|------|-------------|
| GET | `/api/v1/administrador/inventario` | JWT; Administrador/Director | Lista bienes |
| POST | `/api/v1/administrador/inventario` | JWT; Administrador | Registrar bien |
| GET | `/api/v1/administrador/inventario/detalle/@id` | JWT; Administrador | Detalle bien |
| GET | `/api/v1/administrador/inventario/por-aula` | JWT; Administrador | Bienes por aula |

### Aulas
| Método | Endpoint | Auth | Descripción |
|--------|----------|------|-------------|
| POST | `/api/v1/administrador/aulas` | JWT; Administrador | Registrar aula |

### Auditorías
| Método | Endpoint | Auth | Descripción |
|--------|----------|------|-------------|
| GET | `/api/v1/administrador/auditorias` | JWT; Administrador/Director | Lista auditorías |

### Estadísticas
| Método | Endpoint | Auth | Descripción |
|--------|----------|------|-------------|
| GET | `/api/v1/administrador/estadisticas/estado-fisico` | JWT; Administrador/Director | Conteo por estado |

El registro de auditoría existe en `POST /api/v1/auditorias/registrar`; no está
registrado `POST /api/v1/administrador/auditorias`. Los préstamos usan las rutas
`/api/v1/prestamos/*`, no `/api/v1/administrador/prestamos/*`.

---

## Auditorías

| Método | Endpoint | Auth | Descripción |
|--------|----------|------|-------------|
| GET | `/api/v1/auditorias/buscar-nfc/@nfc` | No* | Buscar por NFC |
| GET | `/api/v1/auditorias/buscar-qr/@qr` | No* | Buscar por QR |
| GET | `/api/v1/barcodes/buscar/@codigo` | No* | Buscar por código barras |

---

## Reportes

| Método | Endpoint | Auth | Descripción |
|--------|----------|------|-------------|
| GET | `/api/v1/reportes/resguardo-individual/@id_persona` | No* | Resguardo personal |
| GET | `/api/v1/reportes/encabezado-direccion/@id_persona` | No* | Encabezado dirección |
| GET | `/api/v1/reportes/movimiento-interno/@id_prestamo` | No* | Movimiento interno |
| GET | `/api/v1/reportes/prestamos/no-devueltos` | No* | Préstamos no devueltos |
| GET | `/api/v1/reportes/inventario/bajas` | No* | Bienes dados de baja |
| GET | `/api/v1/reportes/inventario/mantenimiento` | No* | Bienes en mantenimiento |
| GET | `/api/v1/reportes/trazabilidad/@id_bien` | No* | Trazabilidad del bien |
| GET | `/api/v1/reportes/estadisticas/valor-por-aula` | No* | Valor monetario por aula |
| GET | `/api/v1/reportes/estadisticas/estado-fisico` | No* | Bienes por estado físico |
| GET | `/api/v1/reportes/estadisticas/estado-prestamo` | No* | Préstamos por estado |

---

## Etiquetas

| Método | Endpoint | Auth | Descripción |
|--------|----------|------|-------------|
| GET | `/api/v1/aulas` | No* | Todas las aulas |
| GET | `/api/v1/barcodes/etiquetas/datos/aula/@cve_aula` | No* | Barcodes por aula |
| GET | `/api/v1/barcodes/etiquetas/qr/datos/aula/@cve_aula` | No* | QR por aula |

---

## Papelera

| Método | Endpoint | Auth | Descripción |
|--------|----------|------|-------------|
| GET | `/api/v1/papelera/bienes` | No* | Bienes inactivos |
| PUT | `/api/v1/papelera/desactivar/@id` | No* | Mover a papelera |
| PUT | `/api/v1/papelera/restaurar/@id` | No* | Restaurar bien |
| DELETE | `/api/v1/papelera/eliminar/@id` | No* | Eliminar permanentemente |
| GET | `/api/v1/papelera/bienes/persona/@cve_persona` | No* | Por persona |
| GET | `/api/v1/papelera/bienes/@id` | No* | Detalle bien |

---

## Información (Catálogos)

| Método | Endpoint | Auth | Descripción |
|--------|----------|------|-------------|
| GET | `/api/v1/aulas/edificio/@cve_edificio` | No* | Aulas por edificio |
| GET | `/api/v1/informacion/edificios` | No* | Lista de edificios |
| GET | `/api/v1/informacion/personal/carrera/@cve_carrera` | No* | Personal por carrera |
| GET | `/api/v1/informacion/bienes` | No* | Catálogo de bienes |
| GET | `/api/v1/informacion/bienes/disponibles` | No* | Bienes disponibles |
| GET | `/api/v1/informacion/tipos-bien` | No* | Tipos de bien |
| GET | `/api/v1/informacion/familias/tipo/@cve_tipo` | No* | Familias por tipo |
| GET | `/api/v1/informacion/articulos/familia/@cve_familia` | No* | Artículos por familia |
| GET | `/api/v1/informacion/tipos-aula` | No* | Tipos de aula |
| GET | `/api/v1/informacion/marcas` | No* | Catálogo de marcas |
| GET | `/api/v1/informacion/modelos` | No* | Catálogo de modelos |
| GET | `/api/v1/informacion/bien/qr/@id` | No* | QR por ID de bien |
| GET | `/api/v1/informacion/bien/formato/@id` | No* | Formato para bien |
| GET | `/api/v1/informacion/adscripciones` | No* | Adscripciones |
| GET | `/api/v1/informacion/folios-siia` | No* | Folios SIIA |
| GET | `/api/v1/informacion/numeros-resguardo` | No* | Números de resguardo |

---

## Préstamos (Compartido)

| Método | Endpoint | Auth | Descripción |
|--------|----------|------|-------------|
| GET | `/api/v1/prestamos` | No* | Ver préstamos |
| GET | `/api/v1/prestamos/pendientes` | No* | Préstamos pendientes |
| PUT | `/api/v1/prestamos/aceptar/@id` | No* | Aceptar préstamo |
| PUT | `/api/v1/prestamos/rechazar/@id` | No* | Rechazar préstamo |
| PUT | `/api/v1/prestamos/devolver/@id` | No* | Devolver préstamo |
| GET | `/api/v1/prestamos/pendientes/encargado/@id` | No* | Pendientes por profesor |
| GET | `/api/v1/prestamos/detalle/@id` | No* | Detalle del préstamo |

---

## Formatos de Response

### Success
```json
{
  "success": true,
  "data": [...]
}
```

### Error
```json
{
  "success": false,
  "error": {
    "code": "ERROR_CODE",
    "message": "Mensaje de error"
  }
}
```

### Created
```json
{
  "success": true,
  "data": { "id": 1 },
  "meta": {
    "message": "Recurso creado exitosamente"
  }
}
```

---

## Códigos de Error

| Código | HTTP | Descripción |
|--------|------|-------------|
| VALIDATION_ERROR | 400 | Datos inválidos |
| UNAUTHORIZED | 401 | Token inválido |
| NOT_FOUND | 404 | Recurso no encontrado |
| ERROR | 500 | Error interno |