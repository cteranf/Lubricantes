# POS y caja básica

**Estado: base transaccional, administración de cajas, interfaz de cajero y venta completa en efectivo implementadas en código.** La venta POS crea un pedido de canal `pos`, cobra una vez, registra el neto en caja y descuenta inventario en una sola transacción. La aceptación de esta entrega depende de las validaciones indicadas al cierre; este documento no certifica despliegues ni bases externas.

## Decisiones aprobadas

- Cada sesión tiene un único cajero responsable; no hay sesiones compartidas.
- El permiso de cajero es una asignación explícita a una caja y es independiente de Tesorería. Tener rol `treasury` no otorga acceso POS por sí solo.
- Los borradores de la futura venta podrán cancelarse antes del cobro sin modificar inventario.
- Una venta cobrada será inmutable desde POS. Las devoluciones POS no se habilitarán hasta integrar y probar el efecto financiero, de inventario y caja con el flujo autorizado existente.
- El comprador ocasional no requiere usuario ficticio ni cuenta web. El correo será opcional. Documentos disponibles para el personal se descargan bajo autorización, nunca desde enlaces públicos.
- Se puede cerrar con diferencia; se exige motivo si la diferencia no es cero.
- La venta soportada es de pago completo en efectivo. Efectivo recibido, vuelto e ingreso neto son importes distintos; solo el neto aumenta el efectivo esperado.
- Los pedidos identifican el canal `web` o `pos`. Emisión electrónica sigue independiente y conserva los bloqueos actuales.
- No se habilitan ingresos/retiros manuales de caja ni pagos digitales en esta fase.
- No se admiten descuentos manuales, pagos combinados, ventas parciales ni devoluciones POS.

## Implementado en esta fase

### Persistencia y compatibilidad

La migración [2026_11_25_080000_create_pos_cash_foundation.php](../database/migrations/2026_11_25_080000_create_pos_cash_foundation.php) agrega:

- `pos_registers`, vinculado a un almacén;
- `pos_cashier_assignments`, con actor, vigencia activa/revocada y unicidad por caja/usuario;
- `pos_cash_sessions`, con un responsable, fondo inicial, idempotencia de apertura/cierre y valores de cierre;
- `pos_register_open_sessions` y `pos_cashier_open_sessions`, guardas únicas para impedir sesiones simultáneas incompatibles;
- `pos_cash_movements` y `pos_audit_events`, registros append-only en la capa Eloquent;
- `orders.sales_channel` (por defecto `web`), vendedor, caja, sesión y snapshot de comprador ocasional opcionales.

Los pedidos anteriores permanecen en canal `web`; no se asigna comprador ficticio ni se reescriben pedidos. Los importes usan `DECIMAL(10,2)`, coherente con el dinero existente. El rollback elimina solo las columnas/tablas POS nuevas y preserva pedidos e importes existentes.

La inmutabilidad de movimientos e historial y el bloqueo de mutaciones Eloquent masivas usan modelos y un builder POS que rechaza `update`, `delete`, `forceDelete` y `truncate`; las sesiones cerradas también rechazan cambios/deleciones por instancia. El servicio de cierre persiste su transición bajo lock mediante una escritura SQL puntual dentro de la transacción. Esto protege las APIs y builders Eloquent de aplicación, no SQL directo, `DB::table`, `toBase()` ni credenciales de base con permisos de escritura; no existen triggers de inmutabilidad en esta migración.

### Autorización y operación

- Rutas de administración POS: `routes/api.php`, bajo `auth`, usuario activo e `is_admin`.
- Rutas de operación de cajero: requieren `pos_cashier`, middleware que comprueba asignación activa; usuario cliente o inactivo se rechaza.
- `PosRegisterService` crea/activa cajas y asigna/revoca cajeros. El almacén y sede deben estar activos; una caja con sesión abierta no puede desactivarse y no se revoca al responsable de una sesión abierta.
- `PosCashSessionService` abre y cierra dentro de transacciones, registra movimiento de fondo inicial, autor/fecha, caja esperada, efectivo contado, diferencia y motivo; las claves idempotentes devuelven el mismo resultado si la solicitud coincide y producen conflicto si difiere.
- `can_access_pos` se deriva de una asignación activa y de caja, almacén y sede activos. El rol admin por sí solo no concede permiso de cajero. La configuración de cajas y asignaciones está en `/admin/pos/registers`; la operación del cajero está en `/pos` y `/api/v1/pos`.
- El lock de caja serializa apertura, cierre y venta: cada comando toma caja y sesión antes del borrador POS y luego almacenes, balances y productos. La confirmación y el cierre usan la misma caja como punto de serialización.
- El cajero busca por nombre, SKU, modelo, código comercial o QR interno, cotiza con precios/promociones del servidor y guarda un borrador versionado. El borrador no reserva ni descuenta stock. Cancelarlo tampoco modifica pedido, caja, pago o inventario.
- Al confirmar se vuelve a validar la cotización aceptada, disponibilidad física menos reservas y solicitud fiscal. Una cotización o versión obsoleta produce conflicto y requiere revisión/aceptación explícita.
- La confirmación registra en una transacción: pedido y snapshots históricos, pago aprobado en efectivo, recibido/vuelto, ingreso neto de caja, descuento `SALE` idempotente por línea, entrega inmediata en mostrador y auditoría. No consume reservas web ni crea procesos de picking/packing.
- La clave de confirmación se liga a una huella canónica. Repetirla con datos equivalentes recupera el pedido incluso después del cierre de caja; otra huella o clave no vuelve a cobrar ni a descontar stock.
- Comprador ocasional queda en snapshot de pedido, con `user_id = NULL`; no se vincula cuenta por correo o documento. El correo es opcional. La solicitud de boleta/factura se guarda conforme a las reglas actuales, pero POS no emite automáticamente ni contacta SUNAT.
- El personal autorizado descarga los PDF comerciales por rutas privadas POS; no hay enlace público para compradores ocasionales. El PDF identifica caja, vendedor, sesión, sede y almacén y conserva SKU, nombre, precio aplicado, descuento promocional, cantidad e importes históricos.
- Los endpoints administrativos genéricos de modificación logística/pedido rechazan pedidos `sales_channel=pos`; el inicio de refund está bloqueado en `TreasuryPaymentRefundService`. No hay reversión/devolución POS.

## Hallazgo y corrección del orden de locks

El checkout web tomaba locks de producto antes de entrar al flujo de `InventoryService`, que tomaba almacenes y saldos, creando inversión frente a consumidores de inventario. Se centralizó la preparación de contexto en [InventoryService.php](../app/Services/InventoryService.php): almacenes ordenados, balances ordenados mediante `InventoryBalanceLockService`, y después productos; las líneas del checkout se reservan reutilizando ese contexto sin volver a entrar al orden de locks.

La carrera InnoDB de dos checkouts por la última unidad detectó además una gap lock real: las lecturas bloqueantes de `checkout_token` inexistentes podían bloquearse entre sí y formar un ciclo con la sede y la inserción. [OrderController.php](../app/Http/Controllers/Api/V1/OrderController.php) ahora hace lectura normal para una clave aún inexistente y bloquea por PK solo un pedido existente. La unicidad de `checkout_token` sigue siendo la autoridad contra duplicados, y el manejo de colisión consulta el pedido existente o rechaza la clave ajena.

La prueba de competencia usa dos peticiones HTTP reales en procesos/conexiones independientes. El primer proceso se pausa desde un listener de prueba tras adquirir locks del checkout, no con locks externos anteriores a la ruta; así se reproduce contención sin crear una inversión artificial.

## Detalles técnicos de venta en efectivo

`Order` se utiliza como venta para compatibilidad con pagos, consultas, documentos e informes. `PosSaleService` y `InventoryService` recalculan el precio y la promoción en backend. En el pedido, cada línea persiste nombre y SKU históricos junto con precio regular, aplicado, cantidad, subtotal, promoción e impuesto cuando existe una clasificación válida. Las reservas web se conservan: disponibilidad = físico menos reservado; una venta nunca consume una reserva.

El orden común es: **caja → sesión → borrador POS → sede → almacenes ordenados → balances ordenados → productos ordenados → cotización y escrituras**. La sede se bloquea antes de los almacenes porque el checkout web también toma ese lock primero; así la inserción del pedido no invierte el orden por la clave foránea a la sede. Cierre y venta bloquean primero la misma caja/sesión. La transacción incluye pedido, pago, balance, proyección `products.stock`, movimiento de inventario, movimiento de caja y estado del borrador.

El cierre suma el fondo inicial y los movimientos netos existentes. Para cada venta `cash_received`, `change_given` y `net_amount = cash_received - change_given` quedan registrados; solo el neto entra en el efectivo esperado. No hay movimiento separado por vuelto.

Para comprador ocasional, la venta usa `user_id = NULL` y `pos_buyer_snapshot` validado. No se crea cuenta web. El correo es opcional. Los PDF comerciales se descargan por el personal autorizado; no existe acceso anónimo ni URL pública persistente. La solicitud de boleta/factura y la emisión electrónica permanecen separadas, sujetas a reglas y readiness actuales.

## Rutas y componentes

- Administración de cajas/asignaciones/sesiones: `resources/js/views/admin/PosRegisters.vue`, `/admin/pos/registers`, `PosRegisterController`.
- Operación: `resources/js/views/PosSales.vue`, `/pos`, `PosCashSessionController` y `PosSalesController`.
- Lógica de confirmación y cotización: `app/Services/PosSaleService.php`; cobro: `OrderPaymentService::recordPosCashSale()`; caja: `PosCashSessionService`; stock: `InventoryService::lockPosSaleInventoryContext()` y `sellPosItemsWithLockedContext()`.
- La migración `2026_11_28_080000_create_pos_sale_drafts.php` agrega borradores versionados y SKU histórico de línea. Su rollback deliberadamente se detiene si existen borradores/ventas POS o SKU snapshots que dependan del módulo; archiva esos registros antes de revertir.
- `DenyPosOrderMutation` rechaza mutaciones administrativas genéricas a pedidos POS; los refunds se rechazan en el servicio financiero. Las rutas públicas de cliente no dan acceso a órdenes POS sin propietario web.

## Navegación de la interfaz POS

La venta y la administración de cajas usan `AdminLayout` para mantener una navegación lateral coherente. El enlace **Vender** aparece únicamente cuando el usuario tiene `can_access_pos`, derivado de su asignación POS activa; **Cajas y cajeros** aparece únicamente para administradores. Ser administrador no habilita el enlace de venta ni concede una asignación de cajero.

La pantalla de cajas crea registros desde un modal y muestra errores de validación junto a sus campos. Desactivar cajas y revocar asignaciones requieren confirmación. En la pantalla de venta, la navegación advierte si hay cambios de venta no guardados; cerrar la caja permanece como acción separada del cobro. La revisión QA visual de esta navegación debe registrarse por viewport cuando se realice.

## Proformas comerciales de borrador

La proforma es una copia privada e inmutable de la cotización vigente del borrador POS, separada del pedido y de las series fiscales. Las rutas `GET/POST /api/v1/pos/sales/{draft}/proformas` enumeran o generan copias; `GET /api/v1/pos/proformas/{proforma}/preview` y `/pdf` sirven la vista imprimible y PDF en `a4`, `80mm` o `58mm`. Todas usan el middleware de asignación POS y verifican que el cajero sea el dueño del borrador.

La migración `2026_11_28_210000_create_pos_sale_proformas.php` añade solo la tabla de snapshots. Su rollback se detiene si ya existen proformas, para no borrar cotizaciones entregadas al cliente; solo se revierte después de archivar esos documentos mediante un procedimiento autorizado.

Para generar, la interfaz guarda primero el borrador y envía su versión y hash de cotización vigente. La clave idempotente permite recuperar la misma proforma si se pierde la respuesta. El snapshot conserva cotización, promociones aplicadas, comprador, vendedor, sede y datos operativos al momento de emisión. Editar el borrador produce una nueva cotización, pero no altera documentos existentes. La vigencia está fijada en 15 minutos; no fija precios ni reserva stock. Generar, previsualizar, descargar o imprimir no crea pedidos, pagos, movimientos de caja, reservas ni movimientos de inventario. La conversión posterior en venta continúa usando las validaciones actuales de precio, promoción, disponibilidad, sesión y permisos.

Se usan plantillas Blade propias por formato y Dompdf ya instalado. La impresión utiliza el diálogo del navegador; no hay impresión silenciosa ni integración con hardware. La leyenda «Proforma. No acredita pago ni es comprobante de pago tributario» queda en el documento y en el pie repetido. Si el snapshot tributario está incompleto, se indica que no hay desglose disponible y no se inventan importes. La revisión de una plantilla no equivale a probar un ticketero: la compatibilidad con impresoras físicas y la legibilidad final en equipos y rollos reales queda pendiente.

En la validación QA del 28/11/2026 se generaron los tres PDFs desde una cotización sintética con nombre largo y acentos, seis unidades, precio regular S/ 109, promoción a S/ 100 y total S/ 600. A4 y ambos anchos de ticket se revisaron visualmente sin recorte después de configurar Dompdf para usar medio `print`. La vista previa web mostró los mismos datos. El navegador integrado no abrió su diálogo nativo desde el botón de impresión; la salida se verificó como plantilla imprimible compartida y PDF generado, no como impresión física.

## Venta POS de productos y servicios

La rama `feature/pos-service-sales` extiende el borrador POS versionado para aceptar líneas tipadas de producto y servicio. El buscador existente incluye servicios activos por nombre/código; los borradores antiguos sin `line_type` siguen interpretándose como líneas de producto. El servidor recalcula precio y clasificación, aplica promociones solo a productos y exige una nueva aceptación si cambió la cotización. Servicios inactivos o con precio no válido bloquean la confirmación.

La venta puede ser solo de servicios o mixta. La confirmación mantiene la transacción de venta y el orden de locks POS; los saldos se bloquean para validar el contexto de almacén, pero únicamente productos generan consumo y movimiento. Servicios no reciben almacén ni reserva. Cada línea de servicio obtiene el evento de ejecución `registered_at_checkout` con estado `not_started`. El pago o recojo de mostrador no completa el trabajo. La administración activa conserva las acciones de inicio/finalización existentes; el permiso POS no las concede. En una venta POS ya entregada en mostrador, el personal administrativo puede iniciar la ejecución por el endpoint operativo dedicado. Cancelación y refund POS continúan bloqueados.

Las proformas incluyen nombre/código y snapshots tanto de productos como de servicios en A4, 80 mm y 58 mm. Promociones se muestran solo para productos. Generar/reimprimir mantiene la proforma inmutable y no crea pedido, pago, movimiento de caja/inventario, reserva o evento de ejecución. Los PDFs comerciales privados consumen los snapshots confirmados. La solicitud de boleta/factura no significa emisión; el preparador electrónico continúa rechazando servicios.

**Validación de implementación en `feature/pos-service-sales` (01/12/2026):** `PosCashSalesTest` 11/215 y `PosCashSalesFrontendTest` 10/81 aprobaron en SQLite en memoria después de añadir cobertura del guardado del estado confirmado y las restricciones de mutación/refund POS tras permitir ejecución administrativa. `PosSaleProformaTest` 5/144, `ServiceOrderLinesTest` 10/185 y `tests/js/posSalePayload.test.mjs` 3 pruebas aprobaron antes en este lote. Cubren servicio solo, mezcla con producto promocionado, actualización de precio/estado, ejecución inicial pendiente, consumo únicamente de producto, descarga de PDFs comerciales, snapshots de proforma en los tres formatos y ausencia de efectos secundarios al proformar.

**Cierre QA (01/12/2026):** la instancia `http://127.0.0.1:8026/pos` usó una SQLite QA aislada verificada por Laravel; la facturación electrónica y el transporte Beta estaban apagados. Se revisó la venta solo de servicios y una venta mixta con producto promocionado en escritorio y teléfono 390×844, incluyendo cotización, vuelto, confirmación y estado de ejecución `not_started`. Se confirmó el servicio-only #1 con vuelto, el mixto #2 con producto promocionado y vuelto, y un servicio-only #3 con el bundle corregido para comprobar el cambio visual inmediato a venta confirmada y la acción “Iniciar nueva venta”. En las filas sintéticas, las ventas de servicio generaron pago/movimiento neto de caja sin movimiento de inventario; la mixta generó un movimiento de inventario solo para el producto, físico/proyección 5→4 y reserva 1 sin cambio. La consulta QA confirmó un pago y un movimiento de caja por cada pedido.

Se generaron y renderizaron proformas de ambos pedidos en A4, 80 mm y 58 mm, además del resumen y constancia privados del pedido de servicio pagado. Los seis formatos de proforma fueron de una página y mostraron nombre/código con acentos, promoción de S/ 109 a S/ 100, línea de servicio, total, vigencia y aviso comercial sin recortes. Los PDFs de resumen/constancia mostraron recojo en sede, pago completo S/ 35 y saldo cero. No se probó una impresora física.

**Validación MySQL/InnoDB (02/12/2026):** se creó y verificó desde Laravel el esquema desechable `lubristore_pos_services_20261202_test`, MySQL 8.4.3/InnoDB, inicialmente vacío. Se utilizó una configuración PHPUnit temporal ignorada por Git; `phpunit.mysql.xml` no se reutilizó porque apunta al esquema compartido excluido `lubristore_remote_payments_test`. La clase completa `MySqlPosCashSalesConcurrencyTest` aprobó finalmente: 6 tests, 177 assertions. Con conexiones independientes comprobó: (1) doble confirmación de una venta solo de servicios produce un pedido, un pago y un movimiento neto de caja, deja el servicio `not_started` y no crea movimiento de inventario ni cambia físico, reservado o `products.stock`; (2) una venta mixta se serializa con el cierre y este incluye íntegramente el ingreso de caja; (3) frente a checkout web por la última unidad, la venta POS mixta confirma una sola vez, el checkout recibe 422 y no crea reserva; (4) reintentar la venta ya confirmada tras cerrar la caja recupera el mismo pedido sin duplicar pago, caja o inventario. El test de rollback revierte primero la migración de proformas que mantiene la FK a borradores y luego reaplica ambas migraciones. Una ejecución previa a corregir ese orden falló únicamente en dicho test; la clase completa posterior pasó. La configuración temporal y sus archivos de sincronización no se versionan.

La corrección final evita que `confirmSale()` invoque `openDraft()` dentro del wrapper `action()` ocupado. `loadDraft()` ahora obtiene el estado confirmado directamente y la vista muestra el resultado/pedido en vez de mantener los controles de borrador. La regresión frontend dedicada pasó. Build Vite aprobado; permanecen los avisos ya existentes de Browserslist obsoleto y chunk de aplicación >500 kB.

## Pruebas y estado comprobado

Cobertura de esta entrega:

- [PosCashFoundationTest.php](../tests/Feature/PosCashFoundationTest.php): permisos, asignaciones, apertura/cierre, diferencias, reintentos, inmutabilidad Eloquent y canal web por defecto.
- [MySqlPosCashSessionConcurrencyTest.php](../tests/Feature/MySqlPosCashSessionConcurrencyTest.php): apertura/apertura, cierre/cierre con esperas observadas en InnoDB y rollback/reaplicación conservando un pedido existente.
- [MySqlOrderCheckoutInventoryConcurrencyTest.php](../tests/Feature/MySqlOrderCheckoutInventoryConcurrencyTest.php): dos checkouts concurrentes por la última unidad y una única reserva.
- [PosSaleProformaTest.php](../tests/Feature/PosSaleProformaTest.php): snapshots inmutables, promoción, revalidación de cotización, permisos y generación de los tres formatos sin efectos de venta.
- [MySqlPosSaleProformaLifecycleTest.php](../tests/Feature/MySqlPosSaleProformaLifecycleTest.php): rollback/reaplicación, protección de snapshots y generación concurrente con la misma clave en conexiones InnoDB independientes.

Validación de cierre de proformas (28/11/2026): `PosSaleProformaTest` 3 pruebas / 76 assertions; `MySqlPosSaleProformaLifecycleTest` 3 / 56 en MySQL 8.4.3/InnoDB. La revisión PDF confirmó una página por formato para el caso sintético de una línea; la prueba de proforma verifica además una cotización A4 de varias páginas. La compatibilidad física con impresoras y rollos sigue sin probarse.

Validación de la segunda entrega en el corte actual:

- `PosCashSalesTest`: 8 pruebas / 146 assertions; `PosCashSalesFrontendTest`: 4 pruebas / 27 assertions (incluye reinicio de vista tras cierre de caja). Corrida conjunta: 12 pruebas / 173 assertions.
- Regresiones ejecutadas: `PosCashFoundationTest` 7 / 78, `CheckoutPickupBranchTest` 13 / 92, `InventoryBalanceLockOrderTest` 15 / 107, `InventoryReservationPhaseThreeTest` 12 / 80, `ReservationExpirationTest` 18 / 79, `TreasuryPaymentRefundServiceTest` 65 / 245, `CommercialOrderPdfTest` 6 / 66, `CommercialOrderPdfFrontendTest` 1 / 24 y `OrderTaxCheckoutTest` 5 / 61.
- `MySqlPosCashSalesConcurrencyTest`: 5 pruebas / 122 assertions sobre MySQL 8.4.3/InnoDB y conexiones independientes. Incluye doble confirmación, dos ventas POS por la última unidad, POS frente a checkout web, venta frente a cierre de caja y rollback/reaplicación conservando datos previos.
- Build de frontend aprobado después del ajuste al selector de almacén en administración. El selector obtiene las cajas activas autorizadas desde la API.
- Revisión visual de escritorio en una instancia QA dedicada: administración de cajas, búsqueda por SKU, sesión de cajero, borrador, aceptación de cotización, confirmación en efectivo, resultado del pedido, descargas de resumen y constancia PDF, y cierre con diferencia. La venta sintética fue pedido #2, borrador #1, por S/ 10.00; se recibieron S/ 15.00 y el servidor mostró S/ 5.00 de vuelto; el cliente fue ocasional y no recibió cuenta web. Ambos PDF se descargaron correctamente.
- El cierre visual informó S/ 20.00 esperados, S/ 19.50 contados y diferencia de −S/ 0.50 con motivo de QA. Se corrigió la vista para salir del estado operativo tras cerrar y volver a cargar las cajas; no se realizó un segundo cobro.
- Verificación posterior desde Laravel en `lubristore_pos_cash_sales_20261128_test` (MySQL 8.4.3/InnoDB): `products.stock` y saldo físico pasaron de 10 a 9, `reserved_quantity` permaneció en 0, el pedido POS quedó pagado por S/ 10.00, se registró un movimiento de inventario con clave idempotente de la línea y un movimiento de caja por neto S/ 10.00. La sesión cerrada registró S/ 20.00 esperados, S/ 19.50 contados y −S/ 0.50 de diferencia. No se escribieron otras bases.
- La revisión móvil quedó pendiente: DevTools abrió un marco de emulación, pero no fue posible establecer y confirmar un viewport de dispositivo fiable con la herramienta de control disponible. No se certifica visualmente el modo móvil.

No se ejecutó migración en la base normal. La revisión QA no constituye una autorización de despliegue ni reemplaza la validación del propietario en su instalación.

## Referencias

- [Rutas API](../routes/api.php)
- [Servicio de caja](../app/Services/PosCashSessionService.php)
- [Servicio de cajas y asignaciones](../app/Services/PosRegisterService.php)
- [Middleware de asignación de cajero](../app/Http/Middleware/HasPosCashierAssignment.php)
- [Servicio de inventario y locks de checkout](../app/Services/InventoryService.php)
- [Locks de saldos](../app/Services/InventoryBalanceLockService.php)
- [Checkout web](../app/Http/Controllers/Api/V1/OrderController.php)
- [PDF comercial](../app/Services/CommercialOrderPdfService.php)
- [Índice documental](README.md)
