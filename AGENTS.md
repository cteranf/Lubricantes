# Guía de trabajo para LubriStore

## Proyecto y fuentes

LubriStore es una aplicación Laravel 13 / PHP 8.5 con frontend Vue 3, Vite y PrimeVue. Composer y npm declaran las dependencias; consulta `composer.json`, `package.json`, `routes/`, `app/`, `resources/js/` y `database/migrations/` antes de asumir un contrato.

El mapa de documentación está en [`docs/README.md`](docs/README.md). Los documentos de fases y auditorías registran evidencia en una fecha o commit concretos: no certifican por sí mismos el estado actual de una base, una instalación desplegada o SUNAT. Para comportamiento vigente contrasta código, esquema, pruebas y configuración del entorno.

## Mapa funcional

- Catálogo, carrito, checkout, promociones y modelos: `app/Models/Product.php`, `app/Models/ProductPromotion.php`, `app/Services/ProductPricingService.php`, `app/Http/Controllers/Api/V1/OrderController.php` y vistas Vue de catálogo.
- Pedidos, estado operativo y seguimiento: `app/Models/Order.php`, `app/Support/OrderOperationalStatus.php`, `app/Services/OrderFulfillmentService.php`, `app/Services/OrderDeliveryService.php` y `app/Http/Controllers/Api/V1/OrderTrackingController.php`.
- Órdenes de trabajo: `app/Models/ServiceWorkOrder.php`, `app/Services/ServiceWorkOrderService.php`, `app/Services/ServiceWorkOrderAuthorization.php`, `app/Services/OrderServiceExecutionService.php` y `app/Http/Controllers/Api/V1/ServiceWorkOrderController.php`. La orden agrupa/asigna; `OrderServiceExecutionEvent` sigue siendo la única fuente del estado por línea.
- Inventario y reservas: `app/Services/InventoryService.php`, `app/Services/InventoryBalanceLockService.php`, `app/Services/InventoryReservationExpirationService.php` y modelos `WarehouseInventory`, `InventoryReservation` e `InventoryMovement`.
- Pagos y Tesorería: `app/Services/PaymentProcessingService.php`, `app/Services/TreasuryPaymentApprovalService.php`, `app/Services/TreasuryPaymentRefundService.php`, `app/Support/TransferPaymentInstallments.php` y rutas `/api/v1/treasury`.
- Facturación: servicios `Electronic*`/`Sunat*`, modelos documentales, `config/electronic_invoicing.php`, vistas administrativas de Facturación y documentos de fases 1–5.
- Documentos comerciales PDF: `CommercialOrderPdfService` y sus rutas autenticadas. Son resúmenes comerciales, no comprobantes tributarios y no dependen de la emisión electrónica.

## Invariantes de negocio respaldadas por el código

### Precios, promociones y pedidos

- El servidor cotiza precios y vuelve a calcularlos al crear el pedido. La promoción vigente se aplica desde `ProductPricingService`; `sale_price` conserva una ruta de compatibilidad.
- Un cambio de precio requiere la confirmación prevista por checkout. Las líneas guardan precio regular, precio aplicado, cantidad, subtotal y referencia promocional cuando aplica; no reconstruyas importes históricos desde el catálogo actual.
- `orders.total` es el importe final del pedido. Los desgloses de ahorro informan la rebaja, no la descuentan otra vez.
- `checkout_token` protege la idempotencia de creación; conserva las verificaciones de propietario y las transacciones existentes.

### Inventario, reservas y estados

- Con inventario por almacén, `warehouse_inventories.quantity` representa el físico y `reserved_quantity` las unidades comprometidas; la disponibilidad se calcula descontando reservas. `products.stock` es una proyección agregada sincronizada por los servicios de inventario.
- No actualices solo `products.stock` ni manipules reservas directamente para simular una operación. Reutiliza `InventoryService` y el orden de locks/transacciones del flujo correspondiente; los movimientos y sus claves idempotentes son parte de la trazabilidad.
- El checkout reserva stock. La expiración, liberación, reasignación y consumo son transiciones distintas y deben conservar sus protecciones e idempotencia.
- `OrderOperationalStatus` es la clasificación canónica para lectura, filtros y presentación de estados operativos legacy. No la uses por sí sola como prueba de que una transición persistente fue completada ni para autorizar una operación financiera.
- Los estados de pago y operación son dimensiones separadas. `OrderStateService` conserva el rechazo de `refunded` para pedidos ya entregados/recogidos; no canceles un pedido por `payment_status=rejected`. Preserva este comportamiento salvo que la tarea solicite modificarlo explícitamente; en ese caso, revisa sus consecuencias y actualiza las pruebas y documentación relacionadas.
- Los servicios del catálogo no son productos físicos. Su unidad/naturaleza puede ser nullable para legado; las ventas nuevas que ya tienen esos datos los congelan en sus líneas, y las proformas conservan la cotización original. No completes históricos desde el catálogo vigente. Las evaluaciones SPOT son declaraciones internas privadas de Facturación, versionadas por snapshot; no equivalen a una determinación o aprobación de SUNAT y no calculan detracciones.
- La ejecución de una línea de servicio se registra únicamente en `order_service_execution_events`; no la infieras desde pago, entrega, recojo o creación de una orden de trabajo. Esta última se crea solo para pedidos persistidos con servicios, nunca para borradores/proformas ni mediante backfill.
- Iniciar/finalizar servicio exige administración activa o el rol explícito `service_technician`, asignación activa por sede y un importe de transacciones de pago aprobadas verificables exactamente igual al total del pedido, con `payment_status=approved` y `paid_at`. No habilites el trabajo por un abono, voucher o estado sin evidencia financiera.
- Una persona técnica ve únicamente órdenes que tiene asignadas en sedes donde conserva autorización activa. Administración puede enrutar y reasignar con motivo auditado; no deduzcas la sede del almacén de despacho. La venta, asignación y ejecución de servicios no deben crear movimientos de inventario, reservas, pagos o caja.

### Pagos, Tesorería y roles

- No confundas voucher, abono en revisión o ticket de pasarela con pago aprobado. La aprobación se decide en el backend y debe mantener los servicios transaccionales, locks, conciliación y consumo único de reserva.
- El pago por transferencia admite varios abonos; sus estados y cupos se calculan con `TransferPaymentInstallments`. Cambios de Tesorería deben preservar la suma de aprobados, el saldo y la trazabilidad financiera.
- Los roles vigentes incluyen `customer`, `admin`, `treasury`, `billing` y el rol operativo explícito `service_technician`. Las rutas agrupan `auth:sanctum` y `active_user` con la autorización correspondiente; `service_technician` requiere además asignación activa por sede y trabajo asignado. No infieras permisos por otros roles ni confíes solo en controles Vue. Acceso a un pedido privado requiere además la propiedad cuando el contrato es de cliente.
- El refund interno no equivale a una devolución automática del gateway ni a una nota de crédito tributaria. No alteres pagos, estados, inventario o referencias financieras fuera del servicio que posee esa transición.

### Documentos y SUNAT

- Los PDF de resumen de pedido y constancia de pago son documentos comerciales privados. No usan serie fiscal, XML, CDR ni aceptación SUNAT. Una constancia requiere pago aprobado verificable; un voucher pendiente no basta.
- La facturación electrónica es un módulo separado y opcional (`ELECTRONIC_INVOICING_ENABLED`, apagado por defecto). Boletas pueden generarse localmente en el alcance implementado; la comunicación local simulada se identifica como `LOCAL-SIM` y no es respuesta SUNAT.
- El adaptador Beta de resúmenes está separado de `LOCAL-SIM`, opt-in independiente y limitado por el backend a configuraciones/ambientes de pruebas. Un HTTP 200 o ticket no equivale a aceptación; se requiere resultado documental validado. No infieras que hubo llamadas reales o aceptación porque exista el adaptador o evidencia de pruebas interceptadas.
- No habilites producción, no fabriques CDR ni llames a servicios SUNAT salvo autorización expresa y específica para esa prueba. Client.0160 de las facturas históricas permanece sin diagnóstico externo confirmado según la documentación disponible.
- La configuración técnica/comercial del módulo y las credenciales/certificados no deben llegar desde payloads del cliente. No registres contraseñas, claves privadas, PFX ni tokens en Git, logs, respuestas o artefactos públicos.

## POS

POS incluye cajas y asignaciones explícitas, sesiones auditadas, interfaz administrativa de cajas, operación de cajero, borradores versionados y venta completa en efectivo. La confirmación recalcula la cotización y registra pedido, pago, caja e inventario atómicamente; la disponibilidad descuenta reservas web y no se ejecuta picking/packing para la entrega inmediata. El alcance y sus validaciones están descritos en [docs/POS_DISENO_TECNICO.md](docs/POS_DISENO_TECNICO.md). La venta no admite descuentos manuales, pagos parciales/combinados, cobros digitales ni devoluciones.

La asignación POS es explícita e independiente del rol de Tesorería. No introduzcas permisos por rol implícitos. Las sesiones tienen un solo cajero responsable; las ventas cobradas serán inmutables y no se permiten devoluciones POS hasta integrar y probar un flujo autorizado de reversión financiera, inventario y caja.

## Datos, configuración y QA

- No leas valores secretos de `.env` para incluirlos en respuestas o documentación. Usa `.env.example` para nombres y valores seguros de ejemplo; las variables deben leerse mediante `config/` en ejecución.
- Para pruebas y validaciones que escriban en MySQL, utiliza una base QA desechable y verifica desde la conexión efectiva de Laravel `SELECT DATABASE()` y el motor. Rechaza bases normales, compartidas o ajenas al caso. Para operaciones reales autorizadas, verifica el destino y respeta el alcance solicitado.
- Prefiere SQLite `:memory:` cuando sea compatible. Para concurrencia, locks, índices/FK o semántica InnoDB se requiere MySQL/InnoDB aislado y conexiones independientes.
- Los fixtures deben ser sintéticos. No cambies pedidos, pagos, inventario ni documentos reales para probar una interfaz. No ejecutes migraciones en la base normal sin autorización expresa del propietario para esa operación concreta.

## Validación, documentación y Git

Selecciona las pruebas afectadas por el contrato y ejecuta primero el caso focalizado cuando exista. Para PHP usa `php -l` y Pint en los PHP modificados; para Vue/JavaScript ejecuta el build (`npm run build`) y pruebas frontend pertinentes. Ejecuta `git diff --check` antes de entregar. No afirmes una validación visual que no hayas realizado.

Actualiza documentación cuando cambie un contrato, configuración, procedimiento de operación o capacidad visible. En informes separa: implementado, probado en la ejecución actual, evidencia histórica y pendiente. Identifica bloqueos concretos y no conviertas intentos interceptados o simulados en pruebas de servicio externo.

Preserva cambios locales no relacionados; inspecciona también archivos nuevos y no descartes trabajo ajeno. Staging, commit, push, merge, despliegue y migraciones requieren autorización expresa dentro del alcance correspondiente. Una autorización expresa se aplica a la acción y alcance indicados y no debe solicitarse de nuevo mientras siga vigente; no se extiende automáticamente a otras acciones o entornos.
