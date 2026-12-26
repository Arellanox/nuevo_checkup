# Integración de CFDI con Facturama

## Preparación

1. Aplicar en orden `database/migrations/20261211_facturacion_cfdi.sql`, `database/migrations/20261221_facturacion_receptores.sql`, `database/migrations/20261223_facturacion_cfdi_auditoria.sql` y `database/migrations/20261223_facturacion_cfdi_folios.sql` en la base de datos antes de desplegar el código PHP.
2. Configurar en el entorno del servidor:
   - `FACTURAMA_ENV`: `sandbox` o `production`.
   - `FACTURAMA_USER` y `FACTURAMA_PASSWORD`: credenciales API de Facturama.
   - `FACTURAMA_EXPEDITION_PLACE`: código postal de expedición de cinco dígitos.
3. Configurar el RFC emisor, certificados y demás datos fiscales en la cuenta Facturama API Web. Este cliente implementa un solo emisor.
4. Probar primero en sandbox con información de prueba del SAT.

Si el servidor no permite variables de entorno, copia `clases/credenciales_access/facturama_config.example.php` como `clases/credenciales_access/facturama_config.php` en cada instalación y reemplaza los valores de ejemplo localmente. El archivo real está excluido de Git y la carpeta rechaza acceso HTTP mediante `.htaccess`. No guardar credenciales ni certificados en el repositorio.
El prefijo del folio interno se configura con `internal_folio_prefix` en ese archivo; el valor predeterminado es `B`.

## Flujo habilitado

- Todos los tickets nuevos guardan su desglose de formas de pago para validar el CFDI.
- Para tickets anteriores sin desglose nuevo, el timbrado intenta recuperarlo del historial de caja; solo lo guarda si la forma coincide exactamente con el catálogo y el importe coincide con el total del ticket. Si no puede verificarlo, detiene el timbrado.
- En contado, el RFC se recupera del paciente asociado al turno. Si existe un perfil fiscal completo, se puede usar directamente o abrir para actualizar; si faltan datos, se presenta el formulario con el RFC ya cargado. El RFC personalizado capturado se guarda también en `pacientes.RFC`, y los datos fiscales se guardan como perfil reutilizable por RFC. Los RFC genéricos no modifican el RFC del paciente.
- Si el paciente no tiene RFC, el formulario permite capturarlo o usar público en general (`XAXX010101000`). El botón de receptor extranjero usa `XEXX010101000`.
- Para el receptor público en general, el CFDI incluye `GlobalInformation` con periodicidad diaria (`01`) y el mes/año de la fecha de emisión.
- La pantalla de facturación permite solicitar un CFDI PUE para cualquier ticket, sin depender de `REQUIERE_FACTURA`.
- Si el ticket no contiene receptor fiscal, se emite individualmente a público en general: RFC `XAXX010101000`, nombre `PUBLICO EN GENERAL`, régimen `616`, uso `S01` y código postal de expedición.
- Se comprueban RFC, régimen, uso, código postal, claves SAT de producto/servicio, cantidad, IVA al 16% y coincidencia de importes antes de llamar a Facturama.
- Los cargos se facturan como servicios con unidad SAT `E48`, aunque el catálogo local los marque como producto o estén ligados a un paquete. Cada cargo debe tener su propia clave SAT.
- Cada solicitud conserva folio, fecha y payload para reintentar sin generar una operación nueva en Facturama. Los folios nuevos usan una secuencia interna (`B1`, `B2`, …); el prefijo es configurable y los archivos descargados se nombran solo con ese folio y su extensión, por ejemplo `B1.pdf` o `B1.xml`.
- Se guardan UUID, estado y respuesta. En la tabla de contado, la acción `XML / PDF` consulta los CFDI timbrados del turno y descarga cada formato desde Facturama; los archivos no se almacenan localmente. El endpoint también permite solicitar cancelación.
- El indicador `FACTURA` del turno se actualiza a `1` al timbrar y a `0` cuando Facturama confirma la cancelación. Las solicitudes y resultados de emisión/cancelación se registran en `facturacion_cfdi_auditoria`; los CFDI con UUID cuentan como timbres utilizados aunque después se cancelen.
- Para contar timbres usados, incluidos CFDI cancelados: `SELECT COUNT(*) AS TIMBRES_USADOS FROM facturacion_cfdi WHERE TIPO_CFDI = 'I' AND UUID IS NOT NULL;`.

Claves de pago confirmadas para esta integración: efectivo `01`, transferencia `03`, tarjeta de crédito `04`, tarjeta de débito `28` y cheque `02`. Cortesía y tickets con más de una forma de pago no se timbran hasta definir su tratamiento fiscal.

## Pendiente antes de operación completa

La emisión de CFDI PPD por grupo, el registro de pagos de crédito con complementos de pago y las devoluciones/reembolsos con CFDI de egreso requieren terminar sus pantallas y flujos de operación. Las tablas para documentos, pagos y devoluciones ya están en la migración, pero su creación no activa esos flujos automáticamente.

No desplegar a producción hasta completar pruebas contables y fiscales de conceptos, formas de pago, reintentos, cancelaciones y documentos relacionados.
