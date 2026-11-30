# Sincronización offline-first

## Base y autenticación

Base local: `http://localhost/pwa_inventario_backend/api/v1`.

Todos los endpoints de `/sync/*` requieren `Authorization: Bearer <access_token>`.
El token dura 7 días. Ante `401`, el frontend conserva su cola, solicita un token nuevo con
`POST /refresh-token` y reintenta sin borrar operaciones pendientes.

## Flujo recomendado

1. Login y obtención del JWT.
2. `GET /sync/pull` sin `since` para el estado inicial.
3. Las operaciones offline se guardan en IndexedDB antes de intentar enviarlas.
4. Al reconectar: `POST /sync/push`; conservar respuestas hasta confirmar `aplicada` o `duplicada`.
5. Ejecutar `GET /sync/pull` con el último `server_time` recibido.
6. Repetir al abrir la app, al recibir el evento `online` y desde un botón manual.

Para Service Worker use estrategia offline para el app shell. Background Sync no está disponible
en Safari/iOS; en esos navegadores sincronice al abrir la app y con el botón manual.

## POST `/sync/push`

```json
{
  "device_id": "desktop-lab-01",
  "operaciones": [
    {
      "client_op_id": "9ad73b38-3e8a-4eb1-b33f-a6ce4e52bd37",
      "tipo": "auditoria.registrar",
      "fecha_cliente": "2026-11-22T20:08:36Z",
      "payload": {
        "observaciones_generales": "Inventario de aula",
        "detalles": [
          {"cve_bien": 5, "encontrado": true, "estado_encontrado": "bueno"}
        ]
      }
    }
  ]
}
```

Ejemplos por tipo:

- `auditoria.registrar`: `observaciones_generales`, `detalles` y datos opcionales existentes.
- `prestamo.solicitar`: `cve_bien`, `fecha_devolucion_pactada`, `observaciones`.
- `prestamo.devolver`: `cve_prestamo`, `observaciones` opcionales.
- `bien.registrar`: `nombre`, identificadores y ubicación según el rol.
- `bien.actualizar`: `cve_bien`, campos editables y `updated_at_base`.

Respuesta exitosa HTTP 200:

```json
{
  "success": true,
  "data": {
    "resultados": [
      {
        "client_op_id": "9ad73b38-3e8a-4eb1-b33f-a6ce4e52bd37",
        "estado": "aplicada",
        "cve_resultado": 123
      }
    ],
    "server_time": "2026-11-22T20:10:00Z"
  }
}
```

Máximo: 100 operaciones y 2 MB por lote.

## Idempotencia y temporales

Genere un UUID v4 por operación y guárdelo en la cola antes de enviarla. El mismo
`client_op_id` reenviado no vuelve a ejecutar la operación.

Para crear un bien offline y referenciarlo en la misma cola:

```json
{
  "client_op_id": "uuid-bien",
  "tipo": "bien.registrar",
  "temp_id": "temp-bien-1",
  "payload": {"nombre": "Laptop"}
}
{
  "client_op_id": "uuid-prestamo",
  "tipo": "prestamo.solicitar",
  "payload": {"cve_bien": {"$ref": "temp-bien-1"}}
}
```

El resultado de la operación aplicada puede contener `mapeo_ids`.

Ejemplo real de resultado para el bien creado con `temp_id`:

```json
{
  "client_op_id": "uuid-bien",
  "estado": "aplicada",
  "cve_resultado": 123,
  "mapeo_ids": {"temp-bien-1": 123}
}
```

Al reenviar el mismo `client_op_id`, la respuesta es `duplicada` y conserva el
mismo mapeo, tanto en el campo superior como dentro de `resultado`:

```json
{
  "client_op_id": "uuid-bien",
  "estado": "duplicada",
  "resultado": {
    "cve_resultado": 123,
    "mapeo_ids": {"temp-bien-1": 123}
  },
  "mapeo_ids": {"temp-bien-1": 123}
}
```

## GET `/sync/pull`

Parámetros:

- `since`: fecha ISO8601; omitir para descarga completa.
- `entidades`: `bienes,aulas,catalogos` o nombres individuales.
- `limit`: máximo 500.
- `cursor`: cursor opaco devuelto por el servidor.

Las entidades completas incluyen catálogos, aulas, personas, bienes, préstamos y auditorías permitidas.
Las respuestas incluyen tombstones para borrados físicos.

## GET `/sync/estado`

Devuelve `server_time`, `sync_version`, conteos por estado y `total`.

## Conflictos

| Código | Estado | Acción frontend |
|---|---|---|
| `CONFLICTO_VERSION` | conflicto | Mostrar diferencias y pedir resolución; no reintentar ciegamente |
| `BIEN_NO_DISPONIBLE` | conflicto | Marcar operación como resuelta manualmente o rechazada |
| `BIEN_NO_EXISTE` | conflicto | Mostrar que el bien fue eliminado |
| `BIEN_DADO_BAJA` | conflicto | No solicitar/actualizar; refrescar datos |
| `CODIGO_DUPLICADO` | conflicto | Cambiar identificador o mostrar conflicto |
| `REFERENCIA_NO_RESUELTA` | conflicto | Reordenar o volver a descargar |
| `VALIDACION` | conflicto | Corregir payload y asignar nuevo `client_op_id` |
| `ERROR_INTERNO` | error | Conservar cola y reintentar |

## Fotos diferidas

Después de recibir el mapeo real del bien, guarde el Blob en IndexedDB y súbalo a
`POST /api/v1/bienes/{id}/foto` como `multipart/form-data`, campo `foto`.
Envía `X-Client-Op-Id: <uuid-foto>`. El servidor valida JPEG, PNG o WEBP y 5 MB máximo.
Si Google Drive no está configurado responde `503 GOOGLE_DRIVE_NO_CONFIGURADO`.
