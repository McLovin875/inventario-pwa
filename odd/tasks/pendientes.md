# Lista de pendientes del proyecto (29/11/2026)

Objetivo: registrar lo que falta para cerrar las brechas contra el documento original "Aplicación de inventario" y mejorar la presentación. No son errores de lo implementado: son ampliaciones.

## Funcionalidades pendientes

1. **Rediseño visual moderado** — la interfaz funciona pero se ve muy simple/vacía. Proponer más jerarquía visual, tarjetas de resumen, mejor uso del espacio y algo de color, sin exagerar. (Prioridad alta, pedido explícito del usuario.)
2. **Lectura NFC** — el documento original la pide; hoy se usa QR y código de barras. El backend ya devuelve `nfc` en los bienes.
3. **Validación cruzada de ubicación en pantalla** — el motor calcula `ubicacion_correcta` al buscar por código, pero la pantalla del escáner no la muestra.
4. **Notificaciones automáticas** — aprobación, rechazo, entregas y faltantes a docentes.
5. **Solicitudes**: editar/cancelar antes de la aprobación, confirmar recepción, confirmar devolución.
6. **Reporte de incidencias o daños** desde el celular.
7. **Altas, bajas y modificaciones de bienes** desde la interfaz (la API ya lo contempla).
8. **Gestión de usuarios, roles y catálogos** (edificios, aulas, carreras, puestos, clasificaciones).
9. **Respaldos, recuperación y monitoreo** de integridad.
10. **Aplicación nativa Kotlin** — se entregó una PWA en su lugar; decisión a confirmar.
11. **Prueba final de offline en celular** con red cortada y reconexión.

## Evidencias pendientes de imagen

Ya tomadas e insertadas en ambos docx (carpeta `evidencias/`): login, inventario, detalle de bien, préstamos, auditorías, escáner, reportes.

Faltan y tienen espacio reservado en los docx:

- Diagrama de arquitectura.
- Diagrama de la base de datos.
- Escaneo NFC en un dispositivo (depende del punto 2).
- Instalación de la PWA en el celular.

## Seguridad y operación

- Rotar el token de Fly pegado en el chat.
- Revisar facturación de Fly; opcional bajar a 1 máquina.
- Reforzar `requireAdminOrDirector()` en los endpoints JSON de reportes.

## Log

- L1 29/11/2026 — Usuario: "revisa TODO del documento ... para saber si la página en verdad está completa ... pon también a la lista cambiar/darle otro diseño a la página".
