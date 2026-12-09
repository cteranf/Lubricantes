# Procedimiento QA: preparar y cobrar al recoger en sede

Este procedimiento valida pedidos web de productos con `payment_method=pago_en_sede` y `delivery_type=pickup`. No modifica estados directamente en la base ni requiere acceso a producción. Realizarlo únicamente en la instalación QA autorizada, con transporte fiscal externo deshabilitado y un pedido QA que tenga una reserva vigente.

## Roles del flujo vigente

- Antes de esta corrección, un usuario autenticado, activo y con rol `admin` ya podía usar la ruta existente de recojo para registrar el cobro presencial. En `routes/api.php`, `POST /api/v1/admin/orders/{order}/fulfillment/picked-up` está dentro de `auth:sanctum`, `active_user` e `is_admin`; también conserva `deny_pos_order_mutation`. El mismo límite protege preparación, picking/packing y listo.
- `OrderFulfillmentController::pickedUp()` valida la solicitud y llama a `OrderFulfillmentService::markAsPickedUp()`. Ese método ya llamaba a `OrderPaymentService::confirmCashOnDeliveryCollection()` dentro de su transacción antes del lote. La corrección conserva este mecanismo y no añade rutas, middleware ni roles. Un administrador puede registrar ese cobro porque ya tiene acceso explícito a este endpoint administrativo; no adquiere por ello acceso a Tesorería.
- El cobro presencial `pago_en_sede` registra una transacción `payment/approved` por el total en PEN, con `approved_scope_key`, clave idempotente `cod-collection-order-{order_id}`, medio de cobro, actor que cobró, actor que confirmó, fechas y metadata `source=delivery_confirmation`/`order_total_snapshot`. La misma transacción actualiza `orders.payment_status` y `paid_at`; el fulfillment y su historial de recojo se guardan en la transacción exterior. No se crea un pedido POS ni una sesión/caja POS.
- La aprobación de abonos por transferencia es otra operación: `PATCH /api/v1/treasury/payment-submissions/{submission}/approve` está dentro del grupo `is_treasury` y usa `TreasuryPaymentApprovalService`. La ruta administrativa heredada `approve-transfer` no permite sustituir a Tesorería cuando existe un abono: `OrderFulfillmentService::approveTransfer()` devuelve `409 treasury_approval_required`. Se conserva el contrato heredado para transferencias sin presentación; este lote no amplía esa autoridad ni añade acceso a la bandeja.
- El rol `treasury` no puede leer ni mutar rutas `/api/v1/admin/orders/.../fulfillment`; Administración tampoco accede a la bandeja `/api/v1/treasury/payment-submissions`. Cliente no puede operar fulfillment. Una cuenta admin inactiva queda detenida por `active_user` con `403 account_inactive`.
- La interfaz no debe considerar que “listo para recojo” significa pagado. El estado financiero permanece pendiente hasta que el cobro sea registrado y verificado.

## Recorrido manual para el pedido QA #1

Antes de operar, confirma visualmente que la URL corresponde al host QA y que la ficha del pedido #1 muestra método Pago en sede, modalidad Recojo en sede, pago pendiente, estado Reservado y reserva vigente. Si esos datos no coinciden, detén la prueba y selecciona otro pedido sintético; no edites la fila directamente.

1. Inicia sesión con el usuario QA activo de Administración y abre el detalle de fulfillment del pedido #1. Verifica que el pago esté pendiente y que la acción **Iniciar preparación** esté disponible.
2. Inicia la preparación. El estado pasa a `preparing`; el pago sigue `pending`. La reserva se consume una vez al iniciar el manejo físico, con un movimiento de venta por línea de producto.
3. Completa el picking y packing de todas las cantidades. No marques el pedido listo mientras falte alguna unidad o paso requerido.
4. Marca **Listo para recojo**. Se conserva `payment_status=pending`; el cliente aún debe pagar en sede.
5. En presencia del cliente, registra el medio realmente recibido y confirma conjuntamente **Cobro y recojo**. El backend crea/recupera una única transacción aprobada por el total y finaliza el pedido de forma atómica.
6. Recarga la ficha de fulfillment y el historial. El resultado esperado es fulfillment `delivered`, seguimiento `picked_up`, pago `approved`, `paid_at` presente, una transacción aprobada completa con clave idempotente de cobro en sede y una sola salida de inventario por cada línea de producto. La reserva debe estar `consumed`; no deben aparecer un segundo cobro ni otro movimiento al repetir la solicitud.

Si la reserva del pedido #1 ya venció, no la renueves ni cambies `reserved_until`, el estado de la reserva o el fulfillment directamente. Conserva el pedido #1 y su evidencia. Para validar un nuevo recojo, el cliente debe crear otro pedido mediante el checkout normal y solo si ese flujo confirma disponibilidad y una reserva vigente; nunca borres el pedido anterior. Si no hay disponibilidad, detén la prueba y resuelve inventario por el procedimiento ordinario.

## Errores y recuperación

- Si la reserva está vencida/liberada, falta una línea reservada o no puede consumirse, la preparación debe rechazarse sin dejar el pedido parcialmente preparado.
- Si picking/packing está incompleto, la acción de listo debe rechazarse y el estado permanece en preparación.
- Si no se confirma el dinero recibido o no se selecciona medio de cobro, el recojo se rechaza; pago y fulfillment permanecen pendientes/listos.
- Si la respuesta de **Cobro y recojo** se pierde, primero vuelve a consultar el pedido y el detalle/historial financiero. Si figura recogido y pagado, no repitas el cobro. Una repetición posterior al commit puede responder “ya fue registrado como recogido”; eso no implica que el cobro haya fallado.
- Si se produjo un fallo y la consulta muestra pedido todavía listo y pago pendiente, reconcilia primero con la persona que recibió el dinero. No registres un segundo cobro basándote solo en el error HTTP; reintenta únicamente después de confirmar el resultado operativo y financiero.
- No cambiar `payment_status`, fulfillment, reservas ni inventario con SQL para destrabar la prueba. Conserva la evidencia y solicita revisión si los estados observados no coinciden.

## Validaciones registradas

- Evidencia previa conservada: `CheckoutPickupBranchTest` pasó con 19 pruebas y 205 aserciones. Incluye Administración autorizada para preparar y cobrar/recoger, Cliente y Tesorería bloqueados en las rutas de fulfillment, acceso separado de Tesorería, Administración bloqueada en su bandeja, y usuario admin inactivo rechazado con `account_inactive`. Comprueba además el registro financiero del cobro, rechazo de repetición, ausencia de cobro sin confirmación y rollback si la evidencia aprobada existente es incoherente.
- En la ejecución anterior, sin cambios posteriores en esos servicios, pasaron `OrderFulfillmentPhaseThreeBTest` (21/421), `OrderPickingPackingPhaseFourTest` (15/161), `ReservationExpirationTest` (18/79) y los filtros de métodos de `PaymentConfigurationAndSimulationTest` (2/9). Esas suites cubren los contratos vigentes de contraentrega, transferencia, tarjeta, picking/packing y expiración.
- El transporte fiscal local-only no se modificó. No se llamó a SUNAT ni a pasarelas.

## Concurrencia MySQL verificada — 2026-12-09

El bloqueo de conexión de la ejecución anterior quedó resuelto al ejecutar desde el anfitrión: el entorno restringido seguía sin acceder a `127.0.0.1:3306`. Laravel verificó `SELECT DATABASE()` = `lubristore_pickup_20261209_test`, MySQL **8.4.3** y motor predeterminado **InnoDB** antes de migrar. Cada caso verifica también InnoDB en pedidos, líneas, pagos, reservas, movimientos, saldos, productos, historial de fulfillment y tablas de picking/packing antes de crear fixtures.

`MySqlWebPickupPaymentConcurrencyTest` pasó con **7 casos y 250 aserciones**, usando PHP 8.5.13 y configuración PHPUnit temporal independiente, excluida de Git. Comando de esta ejecución desde la raíz: `php storage/framework/testing/pickup-qa.php test`. Ese runner es un artefacto local, no un requisito versionado: la clase requiere una conexión MySQL QA migrada y `WEB_PICKUP_MYSQL_DATABASE` igual al destino efectivo, con formato `lubristore_pickup_*_test`; rechaza destinos que no cumplan esa guarda.

El proceso principal adquiere primero el lock de `orders`; un proceso PHP independiente carga el pedido y entra al servicio competidor. Antes de ejecutar la primera operación y liberar el lock, la prueba verifica en `performance_schema.data_lock_waits` los IDs de ambas conexiones como solicitante y bloqueador. No se considera un retardo como prueba del solapamiento. El proceso que esperó debe resolver usando el estado persistido nuevo, aunque hubiera cargado el pedido previamente.

| Orden de adquisición del lock | Resultado persistido comprobado |
| --- | --- |
| Recojo → recojo | Primero aprobado; segundo 422. Un pago de S/ 20 con cierre financiero canónico, un evento de recojo. |
| Recojo → cancelación | Pedido recogido y pagado; cancelación 422, sin reposición. |
| Cancelación → recojo | Pedido cancelado y pago pendiente; recojo 422, sin cobro, una reposición de las dos unidades ya consumidas. |
| Recojo → expiración, listo | Cobro/recojo aprobado; expiración sin efecto. |
| Expiración → recojo, listo | Expiración sin efecto; cobro/recojo aprobado. |
| Recojo → expiración, reservado con plazo pasado | Recojo 422 por no estar listo; expiración excluye el pago offline. Sin cobro ni salida de stock. |
| Expiración → recojo, reservado con plazo pasado | La misma exclusión y rechazo, sin efectos parciales. |

Las reservas de pedidos listos ya están `consumed`: no se fabrica una reserva activa para simular una carrera imposible en el flujo normal. El saldo inicial de 5 queda en físico 3/reservado 0 tras preparación, o vuelve a físico 5/reservado 0 si gana la cancelación. La reserva consumida conserva su trazabilidad y la reposición queda como movimiento compensatorio. En pedidos aún reservados se conserva físico 5/reservado 2, sin salida ni liberación automática: `InventoryReservationExpirationService::classify()` excluye `pago_en_sede` mediante `offline_payment_excluded`. Un plazo pasado sigue impidiendo iniciar preparación; esta prueba no renueva la reserva ni cambia esa política.

Se verificaron además proyección `products.stock`, cantidad exacta de pagos/movimientos/historial, fechas de pago y recojo, y reintentos posteriores sin duplicados. El reintento del recojo finalizado o cancelado responde 422; cancelar nuevamente devuelve el resultado existente; expirar nuevamente no produce efectos. No hubo modificaciones productivas adicionales en este cierre, ni necesidad de repetir las suites anteriores. Pint, sintaxis PHP y `git diff --check` se verificaron sobre los archivos añadidos/modificados.

## Límites

La preparación previa al pago se admite para Pago en sede + recojo en sede; contraentrega conserva su flujo de entrega existente. El checkout ya rechaza Pago en sede con delivery y contraentrega con pickup. Transferencia y tarjeta mantienen su verificación de pago antes del recojo. Las reservas vencidas, pedidos solo de servicios, pedidos mixtos y pedidos POS no reciben excepciones nuevas. El recorrido del pedido #1 en Hostinger QA continúa pendiente; no se accedió ni se afirma que se haya validado una instancia desplegada.
