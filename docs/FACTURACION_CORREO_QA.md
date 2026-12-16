# Correo manual de comprobantes QA

Esta función permite que personal autorizado de Facturación solicite un correo de prueba para un comprobante elegible. No confirma recepción, lectura, validez tributaria ni aceptación de SUNAT. La prueba automatizada usa `Mail::fake`; no valida una cuenta SMTP.

## Requisitos de activación

Los cuatro valores nuevos de `.env` se leen desde `config/electronic_invoicing.php`:

```dotenv
ELECTRONIC_INVOICING_QA_EMAIL_ENABLED=false
ELECTRONIC_INVOICING_QA_EMAIL_RECIPIENTS=
ELECTRONIC_INVOICING_QA_EMAIL_QUEUE_CONNECTION=database
ELECTRONIC_INVOICING_QA_EMAIL_QUEUE=billing-qa-email
```

Para habilitarlo en una instalación QA, además deben cumplirse `APP_ENV=staging` y `ELECTRONIC_INVOICING_LOCAL_ONLY=true`. La lista es vacía por defecto; se configura con direcciones QA separadas por comas. El backend solo acepta una dirección de esa lista y vuelve a comprobar modo, documento, versión, resumen simulado y destinatario justo antes del correo. La conexión de cola debe ser `database`, usar la misma conexión y tabla `jobs` de la aplicación, y no tener `after_commit=true`; así, la fila de trabajo y el registro de envío se confirman en una sola transacción. No habilita transporte fiscal, Beta ni producción.

El documento debe ser una factura o boleta numerada del ambiente de pruebas, con XML individual privado íntegro. Las boletas requieren un resultado LOCAL-SIM aceptado persistido. Se renderiza el PDF desde el documento de pruebas. El mensaje adjunta únicamente ese PDF y el XML firmado individual; no adjunta CDR, XML/ZIP del resumen, certificados, claves ni artefactos de transporte.

## Cola y operación

Aplicar la migración del correo QA junto con el despliegue normal autorizado, después de respaldo:

```sh
php artisan migrate --path=database/migrations/2026_12_11_100000_create_billing_qa_email_tables.php --force
```

Asegurar que la tabla `jobs` exista y que la conexión seleccionada sea la conexión predeterminada de la aplicación. Un worker persistente debe consumir exclusivamente la cola dedicada:

```sh
php artisan queue:work database --queue=billing-qa-email --sleep=3 --tries=1 --timeout=120
```

El envío se inserta en `jobs` dentro de la transacción que guarda el envío y su evento inicial. Por tanto, el job queda durable junto con la solicitud. No ejecutar workers sobre datos reales como parte de pruebas locales. El detalle de Facturación permite confirmar expresamente el destinatario autorizado y consultar historial paginado; cada reenvío requiere una nueva confirmación, clave nueva y vínculo al envío anterior. Un envío pendiente o procesándose bloquea otra solicitud hasta actualizar el historial.

Los estados distinguen `pending`, `processing`, `accepted_by_transport`, `failed` y `uncertain`. Aceptado por el transporte no significa entregado. Ante timeout, excepción o caída después de iniciar el envío, el resultado se conserva como incierto y no hay reintento automático; el proceso existente `electronic-invoices:recover-processing`, programado cada minuto, marca `processing` abandonados por más de tres minutos como inciertos. El operador debe revisar el medio de QA antes de confirmar manualmente otro envío. Un reenvío intencional se registra como un nuevo envío vinculado al anterior. El rollback de estas tablas se rechaza antes de eliminar nada si ya existe historial; hay que conservar la evidencia y resolver una retirada del módulo de manera explícita.

## Verificación

En la ejecución del 2026-12-12, `BillingQaEmailTest` pasó en SQLite en memoria con 12 pruebas y 111 assertions. `BillingQaEmailMySqlConcurrencyTest` pasó en MySQL 8.4.3/InnoDB con 3 pruebas y 79 assertions. Pint y `php -l` de los PHP afectados pasaron; `git diff --check` quedó limpio. El build y las regresiones de facturación ejecutados anteriormente en esta rama se conservan como evidencia previa, no se repitieron en este cierre porque no hubo cambios de frontend.

La cobertura focalizada está en `tests/Feature/BillingQaEmailTest.php`:

- `test_simulated_receipt_send_is_idempotent_durable_and_handler_attaches_only_individual_pdf_and_xml` verifica que solicitud y fila de `jobs` persistan juntas, que reusar la clave devuelva el mismo envío, que un payload incompatible entre en conflicto y que ejecutar el handler con `Mail::fake` adjunte solo el PDF y XML individuales cuyos bytes corresponden a los archivos privados.
- `test_worker_revalidates_policy_configuration_document_and_attachment_hashes_before_mail` cambia la política/configuración o el resultado simulado después de encolar y altera/elimina XML/PDF de envío y XML fuente; el handler marca el envío como fallido sin invocar correo.
- `test_duplicate_handler_invoked_while_processing_cannot_start_a_second_transport_send` comprueba que un segundo handler no envía mientras el primer envío figura `processing`. Es una invocación duplicada secuencial sobre SQLite; no demuestra dos procesos concurrentes ni aislamiento de locks en InnoDB.
- `test_uncertain_transport_result_is_never_retried_automatically_and_manual_resend_is_linked` conserva `uncertain` ante una excepción del transporte falso, no reintenta automáticamente y comprueba que el reenvío explícito crea otro registro enlazado.
- `test_scheduler_recovery_marks_abandoned_processing_uncertain_without_republishing` demuestra recuperación idempotente de un proceso abandonado sin volver a publicar el job.
- `test_migration_rolls_back_and_reapplies_empty_tables_but_refuses_to_drop_history` comprueba en SQLite el rollback/reaplicación vacíos y que el rollback con historial se rechace antes de borrar las tablas.

La base MySQL desechable `lubristore_billing_qa_email_20261212_test` se creó para esta autorización después de confirmar que no existía. Laravel verificó `127.0.0.1:3306`, MySQL 8.4.3, el esquema efectivo y tablas InnoDB antes de migrar. La migración completa de la aplicación y la migración de correo se aplicaron; el rollback de las dos tablas vacías y su reaplicación pasaron; con historial, `down()` se negó antes de eliminar tablas o registros.

La primera aplicación MySQL reprodujo el error 1059 de identificador demasiado largo al crear el índice único con nombre generado. La migración ahora asigna nombres cortos explícitos a sus índices compuestos. Tras comprobar que la tabla parcial creada por ese intento estaba vacía y que la migración no se había registrado, se retiró únicamente esa tabla vacía y se reaplicó correctamente.

La prueba MySQL usa dos procesos PHP con una barrera de archivos: ambos registran su ID de conexión y esperan una liberación común. Al competir por un dispatch, ambos informaron conexiones distintas y la suma de invocaciones a `Mail::fake` fue uno; el envío quedó `accepted_by_transport` sin duplicar eventos. En dos solicitudes simultáneas con la misma clave, ambas recuperaron el mismo ID y persistió un dispatch, un evento inicial y una fila durable en `jobs`. La tercera prueba creó historial e intentó el rollback; se conservaron ambas tablas, el envío y su evento. El caso de incertidumbre simula posible aceptación antes de lanzar una excepción; la regresión SQLite confirmó estado `uncertain` y que la repetición del handler no vuelve a invocar el transporte.

Los resultados MySQL corresponden exclusivamente a esa base local, creada y conservada como evidencia de esta ejecución; no se usó MariaDB. Todas las transmisiones emplearon `Mail::fake`, sin SMTP ni conexiones externas. La conexión SMTP de QA y la recepción en Gmail quedaron confirmadas por el propietario durante la validación manual descrita abajo; esto no valida todos los escenarios SMTP ni permite inferir la ejecución del cron. La revisión visual del formulario e historial de correo QA en escritorio y móvil también queda pendiente. En la base quedan filas y adjuntos sintéticos de las pruebas, incluidos intentos fallidos de los primeros ensayos; ningún worker quedó ejecutándose después de las pruebas.

## Cierre manual QA — 2026-12-15

Esta sección separa evidencia observada en la interfaz durante la sesión de QA de los resultados comunicados por el propietario. No se accedió a Hostinger para esta actualización, no se consultó su historial actual ni se enviaron correos nuevos.

### Comprobante y nueva representación PDF

El propietario identificó el comprobante `B001-00000001`, pedido `#2`, por S/ 118.00, asociado a `RC-20261209-1` con aceptación simulada `LOCAL-SIM`. El propietario confirmó la recepción de un correo con el PDF de prueba y el XML individual, sin CDR ni resumen. También informó que el historial conserva el envío original y un reenvío explícito enlazado al envío #1, y que ese reenvío fue aceptado por el transporte y recibido en Gmail.

En la sesión de navegador QA del 2026-12-15 se comprobó el SHA desplegado reportado por el propietario (`0a0e59ffc6676db1f6fd756a5991ac7a0f2c3d1d`) y se descargó desde la acción **Representación PDF de prueba** una nueva representación; no se reutilizó el adjunto histórico del correo. Se inspeccionó el PDF de una página. Incluye:

- B001-00000001, base gravada S/ 100.00, impuesto total S/ 18.00 y total S/ 118.00.
- La marca “COPIA DE PRUEBA · NO ES UN COMPROBANTE VÁLIDO PARA EFECTOS TRIBUTARIOS”.
- Estados separados: “Incluido en un resumen; resultado de comunicación indicado por separado” y “Aceptación simulada LOCAL-SIM; no es aceptación SUNAT”.
- Fecha vigente al renderizar `2026-12-15 21:50:43 -05:00 (America/Lima)`, diferenciada de la emisión original `2026-12-09 21:16:48 -05:00 (America/Lima)`.
- Sin la etiqueta errónea “pendiente de resumen”. La página completa se vio al ajustar al visor; al ampliar a 100% el visor requirió desplazamiento horizontal por el zoom, sin evidencia de contenido recortado en la página.

La inspección en pantalla de Facturación mostró una entrada de correo: “Aceptado por transporte; entrega no confirmada”. La pantalla no expuso un desglose de intentos/eventos ni permitió verificar en esa sesión la existencia del reenvío informado por el propietario. La recepción en Gmail se registra como evidencia comunicada por el propietario, no como inferencia del estado `accepted_by_transport`.

### Cola dedicada y cron

El propietario informa que existe un cron dedicado a `billing-qa-email`. La recepción del correo, por sí sola, no demuestra que ese cron lo haya procesado. Antes de la recepción del correo original, el propietario compartió la salida de una ejecución manual puntual de `php artisan queue:work database --queue=billing-qa-email --once --tries=1 --timeout=120`, que terminó con `DONE` el 2026-12-13 a las 15:42. Por ello, esa recepción original no puede atribuirse al cron. No hay evidencia disponible aquí sobre qué mecanismo procesó el reenvío enlazado al envío #1, ni logs de ejecución del cron; su ejecución efectiva queda pendiente de corroboración.

### Alcance y pendientes

La revisión manual confirma únicamente la nueva representación PDF y los datos visibles indicados arriba. No valida emisión real, aceptación de SUNAT, producción, entrega de todos los correos, todos los escenarios SMTP/error ni todos los estados de cola. Tampoco se verificaron el cron en ejecución, el número completo de intentos/eventos del historial ni la atribución del reenvío al cron. La revisión responsive del formulario e historial de correo a 1280×900 y 390×844 sigue pendiente; no se declara aprobada por esta inspección del PDF en escritorio. No se repitieron pruebas, no se solicitó ningún envío y no se modificó Hostinger.
