# Generación fiscal local-only en QA staging

## Alcance

`ELECTRONIC_INVOICING_LOCAL_ONLY` es una defensa de transporte para una instalación QA separada que usa `APP_ENV=staging`. Su valor predeterminado es `false`. Solo con `APP_ENV=staging` y la opción activada se habilitan los recorridos de generación local ya existentes. No autoriza producción ni agrega tipos de documentos u operaciones.

El modo conserva los bloqueos existentes: módulo comercial habilitado, permisos de Facturación, certificado vigente y coincidente con el RUC, snapshots suficientes, pago completo verificable, clasificación tributaria, evaluación SPOT global vigente cuando corresponde, XSD local y demás requisitos del generador.

Se mantienen disponibles únicamente las rutas de generación local ya implementadas (boleta individual y factura/boleta UBL local para servicios, dentro de sus límites actuales). La factura de productos que utiliza la confirmación de emisión externa permanece bloqueada en local-only antes de reservar numeración o crear attempt/outbox. La boleta individual continúa siendo local; los resúmenes se guardan como `local_simulation` incluso si el switch Beta está encendido accidentalmente. Sus IDs son `LOCAL-SIM`, no tickets externos.

En este modo se bloquean en backend los gateways de facturas y resúmenes, sus consultas, la publicación de nuevos trabajos externos y los jobs externos que ya estuvieran encolados. Un job de factura pendiente se cierra como `transmission_blocked`; un job Beta de resumen se registra como no enviado. Los outbox históricos externos no se publican mientras el modo esté activo. La activación no puede retirar una solicitud de red que ya estuviera ejecutándose; detén/pausa los workers antes de cambiar el modo y reinícialos después de refrescar configuración.

Generar localmente, validar XML/XSD o ver un resultado `LOCAL-SIM` no significa transmisión, aceptación SUNAT ni autorización tributaria.

## Variables y preparación de QA

Valores de referencia; no son valores de `.env` real:

```dotenv
APP_ENV=staging
ELECTRONIC_INVOICING_ENABLED=true
ELECTRONIC_INVOICING_LOCAL_ONLY=true
SUNAT_BETA_RECEIPT_SUMMARY_ENABLED=false
```

`ELECTRONIC_INVOICING_ENABLED` sigue siendo el switch comercial independiente. El modo local-only no lo activa. Mantén la configuración documental en entorno `testing`, el certificado sintético o admitido por el entorno Beta guardado en almacenamiento privado, el bundle XSD local completo y la base/archivos QA separados. Mantén el switch Beta apagado como defensa adicional; aunque se active por error, local-only prevalece. No configures endpoints propios ni credenciales de producción.

Después de cambiar variables en la instalación QA:

1. Comprueba que el host y la base sean los de QA y que `APP_ENV` sea exactamente `staging`.
2. Pausa los workers de facturación antes de aplicar la nueva configuración; no dejes procesos con una caché de configuración anterior.
3. Actualiza el código y reconcilia cambios manuales descritos abajo.
4. Ejecuta `php artisan config:clear` y `php artisan config:cache` en esa instalación.
5. Ejecuta `php artisan queue:restart` y confirma que el worker vuelve a iniciar con la configuración actual.
6. Si se necesita procesar resúmenes locales, usa únicamente el worker existente de la cola `electronic-invoices`, con `ELECTRONIC_INVOICING_LOCAL_ONLY=true`; el adaptador correspondiente es local y no abre conexiones externas. No inicies un worker con configuración no verificada.
7. Comprueba `/api/v1/billing/electronic-documents/{id}/readiness` y `/api/v1/billing/receipt-summaries/eligible`: deben indicar local-only, transporte externo deshabilitado y las readiness locales reales. Verifica además que no se creen nuevos attempts/outbox externos.

No se requiere migración de base para este cambio.

## Reconciliar la corrección manual del controlador de certificados

La regla del controlador en el árbol actual ya usa `extensions:p12,pfx`, `file` y `max:4096`; este lote incorpora cobertura de regresión para esa corrección. Al actualizar una QA donde el archivo fue editado manualmente:

1. Respalda el controlador actual fuera del directorio público y compara la copia con el archivo de la versión que vas a instalar. No reemplaces el archivo completo ni uses checkout/reset para eliminar diferencias locales.
2. Conserva y fusiona los cambios manuales ajenos al validador. Si la copia QA aún usa `mimes:p12,pfx`, cambia únicamente esa regla a `extensions:p12,pfx`, manteniendo `file` y `max:4096`.
3. Conserva la comprobación criptográfica del servicio: apertura PKCS#12 con contraseña, vigencia, coincidencia del RUC, relación entre certificado/clave y escritura privada. La extensión y el nombre no acreditan que el contenido sea un certificado válido.
4. Verifica un PKCS#12 válido cuyo MIME detectado sea `application/octet-stream` y un archivo falso/PKCS#12 inválido. El primero debe poder llegar a la validación criptográfica; el segundo debe rechazarse sin reemplazar el certificado vigente.

La cobertura automatizada del lote verifica el endpoint multipart real, el MIME detectado genérico, la aceptación del PFX sintético válido y el rechazo criptográfico del archivo falso.

## Verificación y límites

Las pruebas automatizadas son locales y usan transporte HTTP interceptado/denegación de solicitudes salientes; no prueban conectividad ni aceptación de SUNAT. La revisión visual en una instalación Hostinger QA y una prueba de red bloqueada desde el proveedor quedan pendientes de operación en ese entorno. No uses esta opción para enviar, consultar, reintentar o desplegar documentos reales.
