# Despliegue: servicios y perfiles tributarios

Este procedimiento prepara una actualización de LubriStore que incluye perfiles tributarios versionados, catálogo y líneas de servicios, órdenes de trabajo, snapshots SPOT y generación UBL local de servicios. **No autoriza ni realiza un despliegue.** Los comandos mutantes de este documento deben ejecutarse solo tras identificar la instalación, respaldar y aprobar la ventana de mantenimiento.

## Estado y SHA desplegado

El código revisado para esta guía tiene como base `main` en `1db8229175ab4c795ab72cd12251b1a48c9cea28`. El árbol local de desarrollo contiene además una corrección no integrada para las opciones del selector de responsables de órdenes de trabajo (`fix/work-order-assignee-options`). No despliegues esa rama como si fuera parte del SHA de `main`; primero debe revisarse e integrarse por el proceso habitual.

El SHA actualmente desplegado en Hostinger **no se verificó en esta tarea**. La documentación histórica identifica `dd2436b66e3fd629fef7bae432fb696e158a2c7a` como un despliegue anterior, pero expresamente no acredita el estado actual. Antes de calcular diferencias, una persona con acceso a la instalación debe ejecutar desde el directorio de la aplicación:

```sh
git rev-parse HEAD
git status --short --branch
git branch --show-current
php artisan migrate:status --no-ansi
```

Registrar el SHA completo y el estado de migraciones junto con la versión de PHP. Si el servidor no conserva `.git`, obtener el SHA del artefacto inmutable de release/CI y corroborarlo con el manifiesto de despliegue. No inferirlo por fecha, etiqueta de rama ni por el SHA histórico citado.

Solo si el SHA desplegado verificado es ancestro del commit objetivo aprobado, comparar las migraciones antes de programar la ventana:

```sh
git diff --name-status <SHA_REAL_DESPLEGADO>..1db8229175ab4c795ab72cd12251b1a48c9cea28 -- database/migrations
```

Si no es ancestro, hay archivos modificados en ambos sentidos, o `migrate:status` contradice el historial esperado, detener el procedimiento y reconciliar releases/esquema. No aplicar automáticamente una lista construida a partir del SHA `dd2436b`.

## Migraciones incluidas en el código objetivo

La lista siguiente identifica archivos agregados entre el corte histórico `dd2436b66e3fd629fef7bae432fb696e158a2c7a` y el `main` objetivo **solo como referencia condicional**. No afirma que estén pendientes en la instalación real; su aplicabilidad se determina comparando el SHA y `migrate:status` de esa instalación.

| Orden cronológico | Migraciones agregadas | Dependencias relevantes |
|---|---|---|
| 1 | `2026_11_05_070700_create_audit_logs_table`; `2026_11_12_070800_add_category_id_to_sliders_table`; `2026_11_12_070900_add_processing_fields_to_product_images_table`; `2026_11_12_071000_backfill_legacy_product_images`; `2026_11_12_071100_create_product_specifications_table`; `2026_11_12_071200_add_allow_reviews_to_products`; `2026_11_12_071210_create_product_review_settings_table`; `2026_11_12_071220_create_product_reviews_table`; `2026_11_13_000100_add_product_name_to_order_items_table` | Auditoría, catálogo e imágenes dependen de sus tablas ya existentes. El backfill de imágenes va después de las columnas de procesamiento; es deliberadamente conservador y su `down` no borra galerías existentes. La instantánea de nombre de línea preserva compatibilidad con pedidos históricos. |
| 2 | `2026_11_16_070000_create_inventory_receipts_table`; `2026_11_16_070010_create_inventory_receipt_lines_table`; `2026_11_16_070020_create_product_barcodes_table` | Las líneas dependen de la cabecera de recepción; recepciones/códigos dependen de productos, almacenes y movimientos preexistentes. |
| 3 | `2026_11_17_070000_create_product_models_table`; `2026_11_17_071000_create_product_promotions_table`; `2026_11_17_071010_add_promotion_snapshots_to_order_items_table` | Modelos dependen de marcas/productos; snapshots de promoción dependen de productos y `order_items`. |
| 4 | `2026_11_18_070000_allow_multiple_payment_submissions_per_order` | Amplía el esquema de abonos y conserva su referencia al pedido. |
| 5 | `2026_11_18_071000_create_business_profiles_table`; `2026_11_19_070000_add_receipt_settings_and_order_request_snapshots` | Perfil y configuración de documentos del comprador; los snapshots nullable conservan pedidos antiguos. |
| 6 | `2026_11_19_071000_create_electronic_invoice_foundation_tables`; `2026_11_19_071100_create_business_tax_configurations_table`; `2026_11_19_071110_add_tax_snapshots_to_orders_and_order_items`; `2026_11_19_071200_add_direct_sunat_emission_support`; `2026_11_19_071300_create_electronic_document_outbox_table` | Fundación documental/configuración preceden documentos, snapshots, soporte de factura y outbox; pedidos antiguos conservan campos tributarios nullable. |
| 7 | `2026_11_22_071400_create_electronic_receipt_summaries`; `2026_11_22_071500_add_electronic_receipt_simulation_state` | Dependen de los documentos electrónicos y añaden resumen/estado LOCAL-SIM. |
| 8 | `2026_11_25_080000_create_pos_cash_foundation`; `2026_11_28_080000_create_pos_sale_drafts`; `2026_11_28_210000_create_pos_sale_proformas` | Caja/sesiones preceden borradores POS; proformas dependen de borradores/snapshots y son inmutables. |
| 9 | `2026_12_01_000000_create_business_tax_profile_versions_tables`; `2026_12_01_100000_create_services_table`; `2026_12_01_110000_add_service_lines_to_order_items`; `2026_12_01_120000_create_order_service_execution_events_table` | Perfiles y servicios se crean antes de las referencias; líneas agregan tipo explícito conservando filas antiguas como productos; eventos dependen de `order_items`. |
| 10 | `2026_12_02_130000_create_service_work_orders_tables` | Depende de pedidos, líneas de servicio, usuarios y sedes; crea asignaciones por sede, órdenes y auditoría sin backfill de trabajos históricos. |
| 11 | `2026_12_03_000000_add_business_tax_profile_snapshots_to_orders` | FK opcional a versiones de perfil; historial de venta queda nullable y no se rellena retroactivamente. |
| 12 | `2026_12_05_120000_add_service_units_and_spot_assessments`; `2026_12_05_130000_create_electronic_document_spot_assessments_table` | Unidades/sustento SPOT de línea requieren servicios, pedidos y documentos; evaluación global depende de documentos electrónicos, usuarios y referencias de línea. |

En ese diff histórico había además tres migraciones existentes modificadas: `2026_08_03_070380_create_shipping_zones_and_rates_tables.php`, `2026_09_26_070620_add_refund_pending_to_order_payment_status.php` y `2026_10_11_070630_generalize_payment_refunds_for_total_refunds.php`. Una migración ya registrada no vuelve a ejecutarse por cambiar su archivo. Si la instalación necesita un cambio de esquema que esas ediciones no aplicaron, preparar una migración forward-only nueva, probarla sobre copia aislada y revisar el efecto antes de producción; no editar `migrations` ni usar rollback para reproducir un cambio.

Varias migraciones nuevas protegen el historial en `down()`: pueden rechazar rollback cuando existen versiones de perfil, líneas de servicio, eventos de ejecución, órdenes de trabajo/asignaciones, snapshots tributarios o evaluaciones SPOT. Esa negativa es intencional. No eliminar datos para forzarla ni usar `migrate:rollback` indiscriminadamente.

## Compatibilidad histórica y alcance funcional

- Productos/pedidos previos siguen leyendo con sus campos históricos; no se ejecuta backfill de régimen, unidad, ejecución ni clasificación desde catálogos actuales. Los servicios existentes sin unidad quedan pendientes, y pedidos históricos sin snapshot de perfil permanecen legacy.
- Las nuevas líneas de servicio almacenan snapshots de nombre/código, unidad/naturaleza, cantidad, precios e impuestos aplicables. El inventario y las reservas corresponden únicamente a productos; no crear existencias o movimientos de servicios.
- No se crean órdenes de trabajo automáticamente para ventas históricas. La asignación/ejecución actual no crea pagos ni inventario.
- La generación UBL de servicios es local y limitada al alcance validado. No transmitir servicios a SUNAT ni activar transporte o producción. Mantener `service_line_not_supported` en las rutas de transporte, reintento, outbox y resúmenes. La validación XSD/firma local no equivale a emisión ni aceptación.
- Esta guía no habilita cancelación/refund POS, compatibilidad de ticketeros físicos, paquetes, gratuidades, anticipos, notas de crédito ni obligaciones SPOT/detracción no implementadas. Aplican los límites adicionales de [diseño técnico](PERFILES_TRIBUTARIOS_Y_SERVICIOS_DISENO.md).

## Preparación, respaldo y actualización

1. Confirmar SHA real, rama/release, `migrate:status`, espacio disponible, versión CLI/web de PHP y ventana. El proyecto requiere PHP `^8.5`, Laravel `^13.0`; comprobar extensiones con `php -m` y `composer check-platform-reqs` usando el PHP que sirve el sitio, no solo un PHP distinto del CLI.
2. Tomar respaldo consistente de la base y verificar que puede leerse/restaurarse en un esquema aislado. Respaldar también `storage/app/private` (documentos, XML/PDF y evidencia privada), certificados/configuración privada y cualquier almacenamiento persistente de la instalación. Mantener copias fuera del webroot, con acceso restringido; nunca registrar secretos o contenido financiero en logs de despliegue.
3. Publicar el artefacto revisado del commit aprobado (sin incluir `.env`, certificados privados, PFX, logs, caches o QA). Asegurar permisos de lectura para el servidor y escritura únicamente en los directorios runtime que la aplicación requiere.
4. Instalar dependencias con el lock versionado. En un pipeline reproducible, ejecutar antes del despliegue:

   ```sh
   composer install --no-dev --prefer-dist --optimize-autoloader
   npm ci
   npm run build
   ```

   Si Hostinger no tiene Node/build tooling, generar `public/build` desde CI/local usando el mismo lock y artefacto objetivo, y publicar ese resultado verificado; no omitirlo si los assets del commit cambiaron.

5. En la instalación, revisar de nuevo destino de conexión, backups y estado. Solo después de aprobación explícita de la ventana, aplicar las migraciones realmente pendientes:

   ```sh
   php artisan migrate:status --no-ansi
   php artisan migrate --force
   php artisan migrate:status --no-ansi
   ```

   Revisar salida y registrar cada migración. No ejecutar `migrate:fresh`, no editar `.env` desde un artefacto ni ejecutar migraciones contra una base QA/normal no identificada.

6. Tras desplegar código/assets y migraciones aprobadas, limpiar y reconstruir caches de Laravel conforme al mecanismo del hosting:

   ```sh
   php artisan optimize:clear
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```

   No cachear configuración antes de verificar variables efectivas. Configurar PHP 8.5 y reiniciar PHP-FPM/OPcache mediante el panel de Hostinger si corresponde. No ejecutar `queue:restart` o reiniciar workers sin inventariar qué colas procesan.

## Configuración que debe permanecer restringida

- `ELECTRONIC_INVOICING_ENABLED` debe seguir `false` salvo una decisión operativa y tributaria independiente. `SUNAT_BETA_RECEIPT_SUMMARY_ENABLED` permanece `false`; ninguna variable de esta guía autoriza llamadas reales.
- La generación local UBL de servicios está restringida por código a entornos `testing`/`local` y ajustes de prueba. No habilitarla en `production` mediante un workaround. No habilitar el transporte fiscal de servicios: backend conserva el bloqueo.
- No guardar secretos en payloads. Certificados, PFX y contraseñas deben permanecer privados y fuera de Git/logs. No trasladar el certificado sintético QA a una instalación real.
- El ejemplo `QUEUE_CONNECTION=sync` no es un plan de procesamiento del outbox. Si se habilita el procesamiento de facturas dentro del alcance ya aprobado, el código usa cola database `electronic-invoices`; verificar la conexión de cola y la configuración de workers antes de iniciarlos. No iniciar workers durante esta actualización si pueden alcanzar transporte externo.
- `app/Console/Kernel.php` registra tareas programadas de expiración de reservas y recuperación de procesamiento de documentos. Revisar scheduler existente para evitar duplicados. Mantenerlo en pausa durante la ventana hasta validar configuración; reactivarlo solo con comandos y switches aprobados.

## Verificaciones posteriores

Sin inventar ventas, pagos ni comprobantes sobre datos reales:

- Comparar `migrate:status` con el plan y revisar errores/logs de arranque; verificar PHP 8.5, extensiones y `APP_DEBUG=false` en producción sin revelar valores secretos.
- Hacer solicitudes GET de páginas públicas y controles administrativos autorizados; revisar que `/admin/services` cargue y que el middleware restrinja módulos por rol. Para órdenes de trabajo usar solo registros existentes de forma read-only o fixture QA; no iniciar/finalizar trabajos reales para validar deploy.
- Confirmar con una lectura autorizada que pedidos históricos y servicios sin unidad sigan renderizando y que los campos snapshot nullable permanezcan null; no corregirlos automáticamente.
- Confirmar que la interfaz documenta el modo local y que rutas externas siguen bloqueadas. No llamar a SUNAT para comprobar switches.
- Comprobar logs sin capturar credenciales/XML privado, colas de forma read-only y espacio/permiso de `storage/app/private`. No descargar documentos de clientes reales en una sesión no autorizada.
- Confirmar assets compilados cargan y no existe error de consola visible en una sesión QA apropiada. No usar pagos reales o sintéticos en producción.

## Recuperación

No usar `php artisan migrate:rollback` como mecanismo genérico. Algunas migraciones niegan la reversión cuando el esquema ya sostiene historial que no debe perderse. Ante fallo:

1. Detener la ventana de cambios y evitar reintentos de operaciones de negocio.
2. Mantener switches externos apagados y pausar workers/scheduler que procesen documentos, comprobando el proceso/cola antes de detenerlo.
3. Conservar base, archivos privados y logs restringidos del incidente. No borrar tablas, migraciones, snapshots, XML ni eventos para satisfacer un rollback protegido.
4. Preferir una corrección forward-compatible revisada y probada en copia aislada. Si restaurar fuera necesario, hacerlo solo con autorización del propietario, desde respaldos coherentes de base **y** archivos privados del mismo punto temporal, con un plan explícito de pérdida/captura de cambios posteriores.
5. Verificar SHA, `migrate:status`, acceso y switches después de recuperar. No reabrir ventas ni procesos externos hasta que el responsable confirme integridad.

## Pendientes conocidos

La revisión visual de `/admin/services` y órdenes de trabajo QA se completó el 2026-12-05, pero el arreglo del selector del responsable está en una rama local sin commit ni integración; debe revisarse e integrarse antes del despliegue si se requiere esa corrección. La revisión visual de Facturación permanece separada. Aún no hay soporte de cancelación/refund POS, validación con impresora física, paquetes, gratuidades, detracciones/cálculo SPOT, emisión fiscal de servicios por transporte ni producción/aceptación SUNAT. La revisión tributaria/contable de elegibilidad y obligaciones es externa a un perfil declarado.
