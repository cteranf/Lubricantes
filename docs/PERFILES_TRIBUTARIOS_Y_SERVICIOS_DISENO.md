# Perfiles tributarios y servicios — diseño técnico

**Estado de este diseño y del código al 2026-12-03:** Etapas 1 y 2 están implementadas. En `main` (`a81896073a8aaa59a279a87f24d9736102bd13c4`), la Etapa 3 admite servicios en checkout web y la Etapa 4 admite ventas POS/proformas de productos y servicios; sus límites y evidencias fechadas están en §9.1–§9.3. La Etapa 5 está implementada en `feature/service-work-orders`, todavía no integrada en `main`; conserva `OrderServiceExecutionEvent` como única fuente de ejecución. La implementación y su evidencia actual están en §7 y §9.4.
**Fuentes SUNAT consultadas:** 2026-12-01.
**Modelo:** una instalación representa un negocio vendedor. No se propone multitenencia.

Este diseño separa hechos del código, resúmenes de orientación oficial y decisiones pendientes. No determina la elegibilidad de ningún contribuyente ni constituye asesoría contable.

## 1. Diagnóstico vigente

### Configuración y cálculo

- BusinessProfile (app/Models/BusinessProfile.php) es un perfil singleton del vendedor: nombre comercial/legal, identificación, dirección, contacto y opciones boleta/factura. BusinessProfileService (app/Services/BusinessProfileService.php) gestiona su persistencia. No hay régimen ni vigencias históricas.
- BusinessTaxConfiguration (app/Models/BusinessTaxConfiguration.php) es otro singleton; guarda tasas IGV/IPM en puntos base, fecha efectiva, precio con impuesto, tratamiento de envío, versión y estado configurado. La migración es database/migrations/2026_11_19_071100_create_business_tax_configurations_table.php. No es una declaración del régimen ni un motor de impuesto a la renta.
- La configuración se expone en las rutas administrativas GET/PUT /api/v1/admin/electronic-invoicing/tax-configuration mediante BusinessTaxConfigurationController; es configuración de tasas y no un punto válido para guardar silenciosamente la historia del régimen.
- OrderTaxCalculationService (app/Services/OrderTaxCalculationService.php) admite afectaciones por línea 10 (gravada onerosa), 20 (exonerada onerosa) y 30 (inafecta onerosa). Para gravadas aplica la tasa configurada y produce snapshots de línea/totales. Ante datos incompletos usa pending_configuration o review_required; no calcula renta, cuota NRUS, libros ni declaraciones.
- products.tax_affectation es nullable y se asigna explícitamente. No hay asignación automática durante la migración.
- Order y OrderItem guardan snapshots tributarios nullable y versión del cálculo según database/migrations/2026_11_19_071110_add_tax_snapshots_to_orders_and_order_items.php. Pedidos históricos sin snapshot no se reinterpretan.
- OrderController y ProductPricingService cotizan en servidor con precio/promoción actuales y guardan precios regular/aplicado, cantidad, descuento/promoción y afectación histórica. El motor marca pendiente descuentos globales y algunos tratamientos de envío; no se deben alterar al incorporar régimen.
- CheckoutTaxQuoteService firma una cotización temporal y CheckoutPriceConfirmationService controla cambios; deben incorporar cualquier versión tributaria al fingerprint para impedir confirmar una cotización hecha con otro perfil. InventoryService e InventoryBalanceLockService conservan el orden común de locks y las reservas; el catálogo de servicios no debe introducir locks de saldo innecesarios. PaymentProcessingService y OrderPaymentService siguen siendo los responsables de los contratos de pago.
- ElectronicDocumentService prepara documentos a partir del snapshot del pedido, la solicitud del comprador y el BusinessProfile consultado al preparar. Hoy no captura régimen ni versión de perfil tributario. Readiness actual valida cálculo, datos y tipo documental; no determina elegibilidad del vendedor por régimen.
- El perfil técnico de facturación (ambiente, conexión, certificado, XSD, series/colas) y el switch comercial son independientes de un perfil legal/tributario. La emisión electrónica sigue su propia habilitación y bloqueos actuales.

### Catálogo, venta e inventario

- Product contiene producto físico, precio y afectación. ProductPromotion y ProductPricingService resuelven promociones temporales.
- PosSaleService construye borradores versionados y confirma pedido, pago, caja e inventario atómicamente. Las líneas y cotizaciones parten de product_id; la disponibilidad usa saldo físico menos reservas y la confirmación descuenta stock. POS_DISENO_TECNICO.md documenta los contratos y límites actuales.
- PosSaleProforma guarda snapshot inmutable de una cotización; generar/imprimir no cobra ni reserva. CommercialOrderPdfService produce resumen y constancia privada; ambos son documentos comerciales, no fiscales.
- Existe catálogo independiente `services` (Etapa 2). La migración `2026_12_01_110000_add_service_lines_to_order_items.php` agrega discriminador, referencia nullable y snapshots; `product_id` sigue pudiendo ser null en líneas históricas por producto eliminado. Checkout web ya distingue servicios de productos. POS continúa limitado a productos y rechaza referencias de servicio.
- Servicios no generan reservas, movimientos ni picking/packing. Los pedidos solo de servicios usan modalidad de recojo comercial, sin stock; su ejecución queda pendiente de coordinación fuera del flujo de entrega. En pedidos mixtos, el flujo físico opera solo sobre líneas de producto. No existe aún orden de trabajo.
- El acceso se aplica en backend por roles y asignaciones. Admin, Facturación, Tesorería y cajero POS no son permisos intercambiables.

**Integraciones pendientes:** vínculo de perfil tributario y readiness documental; orden de trabajo; soporte fiscal electrónico de servicios; materiales y modalidades especiales. Las líneas de checkout y snapshots tributarios por tipo se incorporaron en la Etapa 3. Cada consumidor debe conservar los contratos históricos de productos.

## 2. Matriz de regímenes

Resumen de restricciones SUNAT publicado/consultado el 2026-12-01. Topes, actividades y condiciones deben revalidarse contra la norma vigente y la situación del negocio justo antes de codificar. Una opción de formulario no valida elegibilidad.

| Régimen | Restricciones relevantes | Documentos permitidos | Cálculo/presentación | Límite propuesto y certeza |
|---|---|---|---|---|
| **NRUS** | Orientado a persona natural o sucesión indivisa con negocio y consumidor final/oficio. SUNAT publica topes de ingresos brutos y compras de S/ 96 000 anuales o S/ 8 000 mensuales, una unidad de explotación y activos fijos hasta S/ 70 000, sujeto a exclusiones. Una unidad puede comprender local, almacén u oficina: revisar negocios con varias sedes/almacenes. | Boleta y ticket; no factura ni comprobante que dé crédito fiscal. | Cuota simplificada según categoría/ingresos y compras. No presentar el desglose IGV regular actual como impuesto de renta ni inferir afectaciones de producto del régimen. | Si se confirma NRUS, bloquear solicitud/emisión de factura. No hay cálculo NRUS en el producto. Elegibilidad depende de persona, unidades, operaciones, topes y actividades. [SUNAT NRUS](https://orientacion.sunat.gob.pe/nuevo-regimen-unico-simplificado-nuevo-rus), [comparativa y una unidad](https://emprender.sunat.gob.pe/ruc/regimenes-tributarios-mype/regimenes-tributarios), [condiciones y límites](https://orientacion.sunat.gob.pe/sites/default/files/inline-files/Nuevo_rus_carpeta_V2.pdf#page=3). |
| **RER** | Personas naturales/jurídicas que cumplan requisitos. SUNAT publica ingresos netos y compras hasta S/ 525 000, activos fijos hasta S/ 126 000 (exclusiones legales) y máximo 10 trabajadores por turno cuando aplique. SUNAT excluye la comercialización de combustibles líquidos y otros productos derivados de hidrocarburos **de acuerdo con el reglamento sectorial**. El reglamento define ciertos derivados no destinados a generar energía y comercializados a granel, incluyendo lubricantes, y delimita actores/actividades del subsector. La fuente no permite concluir que toda venta minorista de lubricantes envasados ni todo “lubricentro” cae automáticamente en esa exclusión. Deben verificarse producto, venta a granel o envasada, actividad efectiva y papel/registro sectorial del negocio, con contador/SUNAT. | Facturas, boletas y otros permitidos. | Renta RER mensual separada del IGV. Para operaciones gravadas IGV, SUNAT indica que en 2026 la tasa total es 18%: 15.5% IGV + 2.5% IPM. La tasa de renta no es un recargo por línea. | No calcular renta ni decidir elegibilidad automáticamente. El registro del régimen será una declaración pendiente de revisión, no aprobación. Afectación de cada bien/servicio se define separadamente. [Actividades excluidas del RER](https://orientacion.sunat.gob.pe/2937-empresas-no-comprendidas-en-el-regimen-especial), [reglamento y alcance sectorial](https://www.gob.pe/institucion/minem/normas-legales/178105-0045-2001-mem), [definición sectorial de derivados a granel, incluidos lubricantes](https://www.osinergmin.gob.pe/seccion/centro_documental/hidrocarburos/SCOP/SCOP-DOCS/Archivos-SCOP/DS-045-2001-EM.pdf#page=6), [límites y condiciones RER](https://orientacion.sunat.gob.pe/sites/default/files/inline-files/RegimenEspecial_renta.pdf#page=4), [impuestos RER](https://orientacion.sunat.gob.pe/2945-calculo-del-monto-a-pagar-en-el-regimen-especial). |
| **RMT** | Personas naturales/jurídicas dentro del límite de 1 700 UIT de ingresos netos y fuera de exclusiones: entre otras, superar el límite, vinculación cuyos ingresos conjuntos superen el tope o establecimiento permanente de empresa extranjera. Al superar límites hay reglas para pasar a Régimen General. | Boletas, facturas y otros documentos permitidos, sujeto a obligación/condiciones de emisión electrónica. | IGV por naturaleza/afectación de operación. Renta tiene pagos a cuenta y determinación anual: SUNAT publica 1% hasta 300 UIT y coeficiente o 1.5% en el tramo superior bajo condiciones; no es una tasa de línea de venta. | La app no calcula renta ni valida ingresos/vinculaciones. RMT no es REMYPE: este último es un registro laboral del MTPE. [SUNAT RMT](https://emprender.sunat.gob.pe/ruc/regimenes-tributarios-mype/regimen-mype-tributario), [exclusiones](https://orientacion.sunat.gob.pe/6826-02-personas-no-comprendidas), [impuestos](https://orientacion.sunat.gob.pe/6829-05-impuestos-a-pagar), [MTPE REMYPE](https://www.gob.pe/279-registro-de-la-micro-y-pequena-empresa-remype). |
| **Régimen General** | Rentas empresariales de tercera categoría; sin los límites de ingresos/actividad propios de NRUS, RER o RMT, sin perjuicio de obligaciones sectoriales y especiales. | Todo tipo permitido por norma; siguen aplicando las obligaciones y condiciones de emisión electrónica. | Renta se calcula según reglas de renta anual/pagos a cuenta; no se asigna por producto. IGV tiene reglas propias. En 2026, 18% total (15.5% IGV + 2.5% IPM). | No equivale a contabilidad completa en la aplicación. No se calculan impuesto anual, crédito fiscal, libros, retenciones/percepciones, detracciones ni ISC. [SUNAT Régimen General](https://orientacion.sunat.gob.pe/concepto-del-impuesto-a-la-renta-regimen-general), [tasa IGV/IPM](https://orientacion.sunat.gob.pe/3053-concepto-tasa-y-operaciones-gravadas-igv-empresas), [base imponible](https://orientacion.sunat.gob.pe/3109-05-calculo-del-impuesto). |

### Reglas transversales verificables y límites

- El régimen de renta no determina por sí mismo la afectación IGV de cada producto, servicio o naturaleza de operación. Los códigos 10/20/30 vigentes son el vocabulario parcial del motor, no prueba de una calificación legal definitiva.
- SUNAT describe como base el valor de venta del bien y la retribución total por el servicio, incluyendo cargos y servicios complementarios en las condiciones indicadas. La operación mixta con envío ya puede quedar review_required; preservar esa guarda.
- Precios promocionales guardados son importes aplicados y el ahorro no se vuelve a restar. Esto no define el tratamiento documental de descuentos globales, bonificaciones, regalos o servicios gratis.
- La orientación SUNAT sobre servicios gratuitos trata beneficios concretos para donaciones a entidades calificadas; no valida automáticamente cortesías comerciales. Mantener emisión bloqueada hasta decidir el caso. [Base de IGV](https://orientacion.sunat.gob.pe/3109-05-calculo-del-impuesto), [servicios gratuitos en supuestos específicos](https://orientacion.sunat.gob.pe/6878-04-3-tratamiento-de-las-donaciones-de-bienes-y-prestacion-de-servicios-gratuitos-respecto-del-impuesto-general-a-las-ventas-e-impuesto-selectivo-al-consumo).

## 3. Separación de conceptos

| Capa | Contenido | Almacenamiento/uso propuesto |
|---|---|---|
| Régimen del vendedor | NRUS/RER/RMT/General vigente por periodo. | Perfil histórico del negocio; guardas de tipo documental y readiness. |
| Clasificación de producto/servicio | Afectación sustentada para cada línea. | Catálogo y snapshot inmutable por venta; no se deduce del régimen. |
| Naturaleza de operación | Onerosa, descuento, paquete, bonificación, gratuita, consumo interno. | Tipo explícito por línea/operación con reglas separadas. |
| Comprador y solicitud | Identidad/receptor, boleta/factura solicitada, dirección/contacto. | Snapshot del pedido y del documento. No es el régimen del comprador. |
| Emisión técnica | Switch, certificado, XSD, ambiente, serie, colas/conexión. | Configuración técnica separada y permisos específicos; no acredita situación tributaria ni aceptación SUNAT. |

## 4. Etapa 1: perfil tributario declarado del negocio

**Alcance implementado de Etapa 1:** administrar qué régimen declara el negocio, desde cuándo se declara y quién/cuándo registró el cambio. La etapa no certifica elegibilidad, no recalcula impuestos ni incorpora reglas fiscales nuevas a ventas o emisión.

### 4.1 Estados y responsabilidades separados

El panel y el API deben distinguir explícitamente:

1. **Perfil declarado:** uno de `nrus`, `rer`, `rmt` o `general`, acompañado de fecha efectiva, versión y actor. Significa “dato ingresado por un administrador”, no “régimen confirmado por SUNAT”.
2. **Elegibilidad:** estado inicial y permanente de etapa 1 `pending_review`. No ofrecer un botón “validar”, no convertir la selección en una aprobación y no bloquear el flujo comercial existente. La revisión posterior requerirá una fuente y un responsable autorizados que hoy no están definidos.
3. **Capacidad implementada:** lista de funciones verificables por código y configuración, no derivada del régimen. En esta etapa se muestra que el perfil no habilita nuevas capacidades. Cálculo IGV, clasificación por línea, solicitudes documentales y emisión electrónica siguen sus contratos actuales y bloqueos actuales; escoger NRUS/RER/RMT/General no los activa, desactiva ni modifica.

No inferir régimen a partir del RUC, nombre, CIIU, productos, ubicación, `BusinessProfile`, tasa IGV, ni tipo de boleta/factura solicitado. No asignar régimen por defecto en instalaciones actuales o nuevas.

### 4.2 Almacenamiento implementado

El modelo queda independiente de `business_tax_configurations`, que representa tasas/condiciones del cálculo y no el régimen del contribuyente. La migración `database/migrations/2026_12_01_000000_create_business_tax_profile_versions_tables.php` crea dos tablas:

- `business_tax_profile_controls`: fila singleton técnica (clave fija, `current_version`, timestamps) usada como mutex transaccional y control optimista. Crear esa fila no equivale a crear/declarar un perfil.
- `business_tax_profile_versions`: `id`, `version` (única), `action` (`declared` o `withdrawn`), `regime_code` nullable y restringido al vocabulario de cuatro regímenes, `effective_from` DATE, `reason_code`, `actor_id` FK a users con borrado restringido, `recorded_at` timestamp, `idempotency_key` única, `request_hash` y timestamps. Para `withdrawn`, `regime_code` es null y `reason_code` es `withdrawal`; para `declared`, el régimen es obligatorio y no se acepta ese motivo. MySQL usa CHECK y SQLite triggers equivalentes. No se almacenan Clave SOL, certificados, credenciales ni datos de terceros.

Las versiones son append-only. La vigencia termina en la fecha efectiva del siguiente evento. Para resolver el perfil en una fecha local `D`, elegir entre las filas con `effective_from <= D` la de mayor `effective_from` y, si hay varias en esa fecha, la de mayor `version`; `withdrawn` produce “sin perfil” desde esa fecha. Las filas reemplazadas el mismo día se conservan en historial y tienen intervalo efectivo de duración cero; las ventanas efectivas no se solapan. `effective_until` puede exponerse calculado como la próxima fecha distinta, sin actualizar versiones anteriores.

Los cambios se ejecutan en una transacción: bloquear la fila singleton de control, buscar primero una clave de idempotencia ya registrada (misma huella devuelve el mismo resultado; huella distinta devuelve conflicto), comparar `expected_version`, validar el evento contra la línea de tiempo, insertar versión siguiente, avanzar `current_version` y registrar auditoría. Índice/unique de `version` y de `idempotency_key`, junto con el bloqueo de fila, serializan escritores MySQL/InnoDB; las restricciones únicas son la última defensa ante carrera. En SQLite se prueba el contrato funcional; la garantía concurrente se debe probar también en MySQL/InnoDB con conexiones distintas. Un `expected_version` obsoleto responde conflicto 409 y no deja evento parcial.

### 4.3 Fechas, solapamientos y correcciones

- `effective_from` es una fecha civil `Y-m-d`, no una hora. La fecha de hoy y las presentaciones se interpretan en la zona de negocio que el sistema ya expone como `config('app.timezone')`; `recorded_at` sigue la precisión y normalización temporal del contrato actual de auditoría.
- La primera declaración puede llevar la fecha real de inicio indicada por el administrador, incluso anterior al alta del perfil. Es una declaración histórica, queda `pending_review` y no se usa para modificar ventas, proformas o documentos previos.
- Después de la primera declaración, las nuevas versiones solo pueden ser efectivas desde hoy local o una fecha futura; no pueden tener una fecha anterior al último evento. No permitir insertar eventos retroactivos “entre” versiones existentes desde este formulario. Una corrección prospectiva conserva la declaración equivocada y su auditoría.
- Se permite programar cambios futuros. Una corrección adicional en la misma fecha se admite solo con `expected_version` vigente; la versión superior de ese día es efectiva y la anterior se conserva como evento supersedido de duración cero. Mostrar fecha inicial, próxima fecha efectiva y estado (vigente, programado, supersedido o retirado).
- `withdrawn` permite registrar que desde determinada fecha no existe declaración vigente; no borra historia. No usar “desactivar” como si el contribuyente hubiera cambiado de régimen sin una fecha declarada.
- Si la zona de negocio o configuración temporal falta, el API devuelve bloqueo de configuración y no persiste fechas ambiguas; no asumir silenciosamente UTC como zona comercial.

### 4.4 Acceso, API, auditoría y pantalla implementados

- `GET /api/v1/admin/business-tax-profile` y `POST /api/v1/admin/business-tax-profile/versions` están bajo `auth:sanctum`, `active_user` e `is_admin`. La lectura devuelve perfil/evento efectivo, próximo evento e historial paginado; la escritura crea una versión y requiere `expected_version` y `idempotency_key`. No hay endpoint público ni consumo desde checkout/POS.
- La tarjeta “Régimen tributario declarado” está integrada en `resources/js/views/admin/BusinessProfile.vue`, separada de cálculo tributario y de los controles técnicos de emisión. Incluye declaración inicial, cambio, retiro, vigencia, motivo, historial y estados de carga/error/conflicto. Un 409 conserva el formulario y permite recargar la versión vigente antes de volver a enviar.
- `AuditEventContract` incorpora `business_tax_profile.version_created`, tipo auditable `business_tax_profile` y allowlist de versión, tipo de evento, régimen, fecha efectiva y motivo. El evento se registra dentro de la misma transacción; un fallo de auditoría revierte la nueva versión. Actor, fecha registrada, versión y datos de la declaración también permanecen en el historial append-only.
- El API expone de forma separada `declaration_status`, `eligibility_status` y `capabilities`; las capacidades de evaluación, cambio del cálculo y habilitación de emisión permanecen en `false`. No hay transición de revisión/aprobación.

### 4.5 Instalaciones existentes y compatibilidad comercial

Una instalación actual empieza con control técnico de versión 0 y **sin perfil**. No se crea una fila de régimen por seeder ni se infiere NRUS, General, RMT o RER. La interfaz muestra “Sin perfil declarado” y “Elegibilidad pendiente de revisión”. El administrador puede registrar la situación real y su fecha, pero la aplicación no la certifica.

La etapa 1 no toca `BusinessTaxConfiguration`, `products.tax_affectation`, `orders`, `order_items`, proformas ni documentos electrónicos; no recalcula ni modifica snapshots. Checkout/POS continúan con el cálculo y los bloqueos fiscales que ya tienen, aunque falte perfil o haya una declaración pendiente. La selección no altera `requested_receipt_type`, readiness, `ELECTRONIC_INVOICING_ENABLED`, conexión, certificado, XSD, colas ni transporte.

La integración posterior con ventas deberá ser explícita: agregar a cada pedido nuevo una FK nullable a `business_tax_profile_versions` y un snapshot JSON de los datos declarados consumidos (versión, código, fecha efectiva, acción y estado de revisión), tomado dentro de la transacción de creación con la fecha local de venta. Proformas congelarán la referencia/snapshot de su cotización; documentos electrónicos copiarán la referencia/snapshot guardados del pedido, nunca leerán el perfil vigente para reconstruir historia. Pedidos, proformas y documentos existentes quedan null y se siguen mostrando conforme a sus snapshots actuales; no habrá backfill ni reinterpretación. Esta asociación no forma parte de etapa 1.

### 4.6 Criterios y validación de Etapa 1

1. Instalación nueva y actualizada sin declaración responde `unconfigured`; no se asigna un régimen automáticamente y checkout/POS mantienen el comportamiento actual.
2. Solo administrador activo puede leer/escribir; clientes, Tesorería, Facturación, usuarios inactivos y solicitudes anónimas no pueden leer historial privado ni crear versiones. La UI no se considera frontera de autorización.
3. Registrar cada uno de los cuatro códigos crea una versión declarada `pending_review`; no se alteran tasas, switches, solicitudes de comprobante, readiness ni capacidades fiscales.
4. Resolver para antes de la primera fecha, dentro de una fecha vigente, en fecha de cambio, en fecha futura y luego de `withdrawn` produce el resultado documentado. Un cambio futuro no reemplaza el perfil vigente antes de su fecha.
5. La primera fecha histórica es aceptada y etiquetada como declarada/no revisada sin reescrituras; cambios posteriores anteriores al último evento se rechazan, mientras correcciones en la misma fecha y cambios futuros siguen la regla de versionado. Fechas se interpretan en zona de negocio configurada.
6. Dos versiones con fechas distintas no se solapan; la unicidad, orden por `version`, 409 obsoleto y clave idempotente resisten doble clic, reintento tras respuesta perdida y dos conexiones MySQL concurrentes sin versiones duplicadas ni audit logs huérfanos.
7. La prueba de auditoría confirma actor, acción, fecha efectiva, régimen y versión con metadata allowlisted; falla de auditoría revierte el cambio; no aparecen secretos/payloads completos.
8. Crear/corregir/retirar el perfil no cambia filas ni snapshots de pedidos, proformas, líneas, pagos, inventario o documentos electrónicos, tampoco los importes de checkout/POS; ejecutar una muestra antes/después verifica igualdad de valores persistidos.
9. Migración de ida/vuelta en SQLite aislado y MySQL/InnoDB desechable conserva todos los pedidos, importes, perfiles comerciales y configuración de tasas anteriores. Rollback debe conservar o bloquearse ante versiones declaradas, nunca borrar historia en silencio.
10. La interfaz diferencia declaración, revisión pendiente y capacidades existentes; maneja carga, vacío, errores de validación, conflicto y programación futura, en escritorio y móvil.

**Resultado de implementación:** las pruebas de la etapa cubren permisos, declaración sin habilitación fiscal, fechas efectivas, cambios programados y el mismo día, retiro, paginación, validación, idempotencia, versión obsoleta, auditoría atómica y protección de rollback. La prueba MySQL/InnoDB usa dos procesos y conexiones independientes, verifica el bloqueo concurrente sobre la fila singleton, un resultado 201 y un conflicto 409, una única versión/auditoría y rollback/reaplicación. En SQLite y MySQL el rollback de la migración se bloquea cuando existe historial.

Validación de código realizada: `BusinessTaxProfileTest.php`, `BusinessProfileTest.php` y `BusinessProfileFrontendTest.php` pasaron en conjunto (18 pruebas; 206 assertions tras incluir la prueba contractual de confirmación); después de localizar el mensaje de régimen obligatorio en inglés, se añadió su localización y regresión: la ejecución final de `BusinessTaxProfileTest.php` pasó (6 pruebas; 70 assertions). `BusinessTaxProfileMySqlConcurrencyTest.php` pasó en MySQL 8.4.3/InnoDB (1 prueba, 28 assertions). Los resultados describen estas ejecuciones, no una instalación desplegada. En QA sintético, conectado a `lubristore_business_tax_profiles_test`, se observó el estado sin perfil vigente, una declaración QA, elegibilidad pendiente y ausencia de capacidades fiscales habilitadas. La sesión final fue `http://127.0.0.1:8033/admin/business-profile`: se revisaron formulario, mensajes, historial de 11 versiones sintéticas, paginación (ambas páginas), confirmaciones de corrección y retiro, y cancelación sin mutación. El error de régimen requerido se verificó en español; la corrección no creó una versión y la cancelación conservó los valores visibles. La vista estaba disponible a aproximadamente 700 px. No se pudo controlar el viewport a 1280 px ni 390 px, así que la revisión exacta de escritorio ancho y teléfono sigue pendiente; no se afirma que esos tamaños hayan pasado.

**Decisiones operativas para uso posterior:** un administrador del negocio debe aportar el régimen declarado y su fecha real; la aplicación no lo infiere. La autoridad y evidencia de una revisión contable, y cualquier transición fuera de `pending_review`, no están definidas y quedan fuera de Etapa 1. La implementación guarda declaraciones; no constituye soporte tributario completo.

### 4.7 Integración con ventas (fase posterior, no etapa 1)

Cada pedido futuro debe congelar versión de perfil/régimen y fecha efectiva junto con identidad de vendedor, clasificación/naturaleza por línea, precios, descuentos, tasas, bases, impuestos, envío, moneda y versión del cálculo. Un documento electrónico debe copiar el snapshot de vendedor y de líneas asociado al pedido, no consultar el perfil vigente actual para reconstruir una venta antigua. Las correcciones documentales preservan versionado y auditoría. La referencia nullable conserva compatibilidad de históricos; no asignarles retrospectivamente una versión.

## 5. Catálogo de servicios y materiales

Catálogo services: código único, nombre, descripción, precio, moneda, duración estimada opcional, estado, clasificación tributaria declarativa y timestamps. Sin existencias, almacén, SKU físico ni reservas. Promociones de servicios requieren una regla explícita compatible; no copiar automáticamente promociones de producto.

**Etapa 2 implementada en `feature/service-catalog`:** catálogo administrativo independiente en `services`, con código único normalizado, nombre, descripción, precio final positivo en PEN con dos decimales, duración estimada opcional en minutos, estado y clasificación opcional 10/20/30. Las clasificaciones se registran sin inferencia y se identifican en la interfaz como declaración del catálogo; no certifican SUNAT ni aprobación contable. La lista busca por código/nombre, pagina en servidor y filtra activos/inactivos. La unicidad tiene índice de base de datos; altas/ediciones traducen la colisión concurrente a validación controlada. Solo administración activa puede consultar o modificar. No existe borrado físico en la API administrativa. Esta etapa no integra servicios en POS, promociones, orden de trabajo ni emisión fiscal.

Materiales deben tener una sola vía de consumo:

1. Si se venden al cliente, son líneas producto normales y el pedido/POS descuenta stock una vez. La orden de trabajo solo referencia esas líneas.
2. Si son consumo interno, registrar movimiento específico e idempotente ligado a work order, sin segundo movimiento de venta.
3. Si se entregan incluidos/gratis, no fingir consumo interno: definir si es bien bonificado, paquete o línea con precio asignado y aprobar su tratamiento fiscal y de inventario.

## 6. Venta de servicio y modelo de líneas

**Etapa 3 (alcance actual, parcial):** checkout web admite servicio independiente y líneas mixtas. Cada línea usa `line_type` explícito; producto y servicio son referencias mutuamente excluyentes en la base. Los payloads históricos que contienen solo `product_id` se normalizan como producto. Solo servicios activos se pueden añadir; cliente no puede enviar precio ni clasificación autoritativos. La cotización toma precio y afectación del catálogo del servidor; los precios, cantidad, nombre/código y tributación quedan en snapshots. Clasificación ausente sigue pendiente. Promociones siguen aplicándose solo a productos. Servicios no reservan ni consumen inventario.

Una venta solo de servicios se registra con `delivery_type=pickup` como **recojo comercial** para conservar el contrato del pedido, sin crear reserva ni picking. Su ejecución permanece pendiente fuera del flujo de entrega. En pedidos mixtos se mantiene la entrega/recojo del pedido para bienes; no afirma que el servicio se haya ejecutado. El detalle/seguimiento identifica las líneas y este estado separado. Los filtros y KPI operativos de preparación excluyen pedidos únicamente de servicios.

Pedidos de cliente, seguimiento, listado y detalle administrativo, Recursos de Facturación y PDFs comerciales deben proyectar nombre/código de snapshots y no convertir una línea de servicio en producto. Pagos y refunds conservan sus servicios; los caminos de inventario operan únicamente sobre productos. Se permite solicitud comercial de boleta/factura en el checkout, pero `ElectronicDocumentService` rechaza preparar documentos cuando hay líneas de servicio, antes de crear un borrador fiscal. En `main` (Etapa 4, §9.3), POS/proformas también admiten servicios; emisión fiscal de líneas de servicio continúa bloqueada.

La Etapa 3 no incluye trabajo ejecutado, materiales, paquetes, gratuidades ni descuentos/promociones de servicios. La constancia de pago continúa requiriendo aprobación financiera verificable; pagar un servicio no cambia su ejecución pendiente.

La migración `database/migrations/2026_12_01_110000_add_service_lines_to_order_items.php` agrega `line_type`, `service_id`, `line_name_snapshot` y `line_code_snapshot`. `line_type` por defecto conserva filas anteriores como productos. Triggers en MySQL y SQLite fuerzan la referencia exclusiva producto/servicio. En MySQL se requieren triggers porque su motor no permite que un CHECK use `product_id` mientras la FK histórica mantiene `ON DELETE SET NULL`; se conserva la posibilidad de `product_id` null en filas históricas de productos eliminados. La FK a servicios restringe el borrado de referencias. El rollback se niega si hay líneas de servicio para evitar pérdida de referencias/snapshots.

El checkout no confía en precio/total/clasificación del cliente y rechaza líneas con referencias ausentes, duplicadas, incompatibles o servicios inactivos. Los IDs de servicio se consultan con bloqueo durante la creación del pedido. Al cotizar se usa precio positivo vigente de catálogo; los productos conservan `ProductPricingService` y promociones. El frontend ofrece búsqueda de servicios activos en carrito; servicio solo fuerza recojo comercial en checkout. Ninguna de estas acciones altera inventario.

Antes de la Etapa 4, POS/proformas eran solo para productos. En `main`, `PosSaleService` cotiza y conserva snapshots de productos/servicios y las proformas consultan esos snapshots. La emisión electrónica de servicios continúa bloqueada; el documento debe explicar el bloqueo y no generar XML fiscal incompleto. Los PDFs comerciales se basan en snapshots; no tienen serie ni carácter tributario.

## 7. Etapa 5 — órdenes de trabajo (implementada en `feature/service-work-orders`)

### 7.1 Contrato de una orden

- Aquí, venta confirmada significa que la transacción persistió el pedido y sus líneas; no implica que el pago esté aprobado. La venta web o POS crea una orden de trabajo dentro de esa misma transacción cuando contiene líneas `service`. La entidad representa organización y asignación; **no copia ni sustituye** las líneas del pedido, su cotización ni sus estados de ejecución.
- Existe una orden por pedido, con unicidad de `order_id`; sus líneas se obtienen de `orders.items` donde `line_type=service`. No hay una tabla pivote. Un pedido solo de productos no genera orden de trabajo.
- Una proforma y un borrador POS no son pedidos confirmados: no generan órdenes de trabajo. Recuperar una venta POS confirmada sí devuelve/asegura la misma orden, sin crear otra.
- Idempotencia: `ensureForConfirmedOrder(order)` vuelve a comprobar, bajo el lock del pedido, si existe la orden. Un índice `UNIQUE(order_id)` es la última defensa ante concurrencia. Si falla la transacción de la venta, se revierten pedido, líneas, eventos iniciales y orden juntos. La creación automática se registra como evento del sistema; el detalle del técnico no expone al comprador como actor creador.
- Las líneas de servicio confirmadas guardan su estado inicial en `OrderServiceExecutionEvent` mediante el flujo existente. La orden de trabajo no tiene `status`, `execution_status` ni eventos paralelos que repliquen `not_started/in_progress/completed/cancelled/unknown`.

### 7.2 Avance, agrupación y cantidades

- `OrderServiceExecutionService` sigue siendo la única autoridad de las transiciones. El controlador de órdenes de trabajo puede dirigir una acción a una `order_item_id`, pero llama al mismo servicio, conserva la transacción, el lock de `orders` primero, la validación de pertenencia al pedido y el append-only/idempotency key actual.
- El avance visible de la orden se deriva al consultar sus líneas: mostrar estados por servicio y una síntesis calculada para filtros/resumen. No persistir un segundo estado agregado. Los resultados mixtos se presentan como distribución de líneas (por ejemplo, 1 pendiente / 1 en curso), no como un nuevo estado de negocio persistido.
- Cada `OrderItem` de servicio conserva su cantidad. En esta propuesta toda la cantidad de una línea se inicia y completa como una unidad lógica; varias líneas de servicio del pedido avanzan independientemente. No se crean ejecuciones, eventos ni consumos por unidad. **No habrá cumplimiento parcial de una línea** en la primera entrega; si el negocio necesita iniciar/completar solo algunas unidades, habrá que dividir explícitamente la línea o diseñar una granularidad por unidad antes de implementarlo.
- Pagar, recoger productos o completar trabajo no cambia las otras dimensiones. La asignación y edición de datos de la orden de trabajo no toca `payment_status`, caja, inventario, reservas, picking, delivery ni PDFs comerciales.

### 7.3 Pago y comienzo del trabajo

- La creación de la orden de trabajo solo organiza una venta persistida; no autoriza a comenzar. La pantalla muestra el pedido como pendiente de pago cuando no existe aprobación financiera.
- `start` y `complete` requieren `payment_status=approved`, `paid_at` y transacciones `PAYMENT/APPROVED` cuya suma en unidades monetarias menores sea exactamente igual a `orders.total`. Una transacción de refund bloquea la ejecución. La comprobación se repite en el servicio, bajo el lock del pedido; estado aprobado sin transacción verificable, voucher, abono en revisión, pago parcial, crédito y contraentrega aún no cobrada no habilitan inicio.
- El detalle calcula `execution_ready` con el mismo total aprobado verificable más sede activa, responsable técnico activo y autorización de sede. La interfaz es informativa; el endpoint vuelve a validar todo. No hay elegibilidad de anticipo ni inicio previo al pago completo.
- Completar una ejecución ya iniciada describe trabajo físico y no genera/cambia pagos. No debe mostrarse como comprobante, cobro ni documento fiscal.

### 7.4 Sede, responsable y autorización

- `branch_id` se resuelve para POS desde `pos_register.warehouse.branch_id` y para pedidos web de recojo desde `pickup_branch_id`. Para pedidos de envío sin sede de recojo queda nulo y administración la selecciona. No derivar sede desde una dirección de envío ni inferirla del almacén de despacho.
- Un pedido mixto con envío a domicilio puede carecer de sede de servicio. En ese caso la orden se crea en una bandeja central sin asignar (`branch_id` y responsable nulos); una persona administradora activa selecciona la sede autorizada antes de asignar o iniciar. Hasta entonces no es visible para personal de sede ni iniciable. Si en una misma venta los servicios deben ejecutarse en sedes distintas, el modelo propuesto de una orden por pedido no basta y hace falta decisión/diseño de órdenes por sede.
- Permisos implementados: administración activa consulta y gestiona globalmente, enruta sede, asigna/reasigna y ve auditoría. El rol explícito `service_technician` más su autorización activa por sede habilita la bandeja del técnico; no se hereda de Tesorería, Facturación, cajero POS ni cliente. Su bandeja y detalle solo muestran órdenes actualmente asignadas a él en sedes autorizadas. Las rutas validan rol, actividad, pertenencia de línea, sede, asignación y estado en backend; los intentos sobre órdenes no autorizadas reciben 404.
- La asignación del responsable debe pertenecer a la misma sede. Revocar la asignación de sede elimina acceso futuro y bloquea nuevas acciones; no borra órdenes ni historial. Una orden en curso debe conservar responsable histórico y requerir reasignación administrativa antes de continuar.
- El rol `service_technician` está disponible en administración de usuarios. Se fuerza `can_deliver=false`; esta cuenta no recibe facultades de reparto ni POS. La asignación de sede se concede, reactiva o revoca por administración y cada cambio queda en historial append-only.

### 7.5 Vehículo y datos operativos implementados

- Vehículo opcional como snapshot de esta visita, sin crear un catálogo/global de vehículos: placa opcional en mayúsculas normalizadas, kilometraje opcional como entero no negativo y observaciones acotadas a 2.000 caracteres. La ausencia de vehículo/placa es válida para servicios que no lo requieren.
- No copiar datos del vehículo desde texto libre de checkout ni enriquecerlos desde terceros. No usar placa como identidad de cliente. Guardar solo los datos necesarios para la operación y mostrarlos según permiso de sede.
- Sede, responsable, vehículo, kilometraje y observaciones pueden corregirse antes del inicio. Después del primer inicio, las ediciones operativas requieren autorización y una entrada append-only de auditoría que identifique actor, fecha y campos modificados. Esa auditoría registra metadatos; nunca el estado de ejecución.

### 7.6 Bandeja, detalle e historial

- La API protegida pagina en servidor con 25 filas por defecto y máximo 100; filtra por sede, responsable, estado derivado y canal `web/pos`. Busca ID/número de pedido, nombre/código snapshot del servicio, responsable y placa; ordena por actualización/ID. No incluye filtro de fecha ni de elegibilidad de pago en esta entrega. No carga la tabla completa ni filtra filas en Vue.
- Administración ve la bandeja global y pendientes de enrutar; el técnico ve órdenes asignadas a su usuario dentro de sedes activas autorizadas. El detalle contiene pedido/canal/total, líneas snapshot de servicios con cantidades y precio, historial de `OrderServiceExecutionEvent` (actor, hora, observación), responsable/sede/vehículo y estado de elegibilidad. Las notas y auditorías administrativas solo se devuelven a administración. No expone comprador, contacto, `payment_data`, referencias bancarias ni snapshots de pago privados.
- Incluir estados vacíos, filtros, paginación, errores de autorización/conflicto y acciones deshabilitadas por razones explícitas: falta pago completo, orden sin sede/responsable, estado `unknown`, cancelación o ejecución ya finalizada.

### 7.7 Cancelación, refund e históricos

- La orden de trabajo no tiene acción independiente de cancelar. La cancelación sigue perteneciendo al pedido y a las validaciones existentes: solo servicios pueden cancelarse si todas las líneas están conocidas y `not_started`; pedidos mixtos aplican además sus protecciones de producto. Inicio y cancelación se excluyen con el lock de `orders` y `OrderServiceExecutionService` registra `cancelled` en las mismas líneas.
- Refund continúa siendo una decisión separada de Tesorería. Solo se ofrece tras cancelación válida y con el contrato financiero actual; la orden de trabajo no aprueba, solicita ni registra una devolución. No se alteran reglas de abonos en revisión ni se afirma una devolución bancaria.
- Las líneas históricas sin eventos permanecen `unknown`. La migración no las convierte en `not_started`, no crea órdenes históricas ni asume que no se ejecutaron. `unknown` no se puede iniciar, completar ni cancelar/refundear hasta revisión explícita conforme a la política existente.
- La creación manual de una orden para una venta anterior no se recomienda en el primer corte. Si el negocio la exige, debe ser explícita, auditable, solo para líneas con evidencia conocida y sin reescribir eventos históricos.

**Fuera de alcance de esta etapa:** materiales/consumos, agenda, turnos, comisiones, planillas, paquetes, descuentos/gratuidades, trabajos por unidad parcial y emisión fiscal de servicios. La orden no altera pagos, caja, inventario ni reservas.

### 7.8 Esquema y transición implementados

1. `service_branch_assignments`: `branch_id`, `user_id`, activa/revocada, actor/fechas; unicidad de la pareja y sin borrado físico. Es el vínculo explícito de capacidad operativa por sede. `service_branch_assignment_events` conserva concesiones, reactivaciones y revocaciones.
2. `service_work_orders`: `id`, `order_id` único y FK restrictiva, `branch_id` nullable durante enrutamiento, responsable nullable, placa/marca/modelo/kilometraje/notas internas, creador opcional, timestamps e índices por sede/responsable/creación. No tiene columna de estado ni subtotal/precio duplicado.
3. `service_work_order_audits`: orden, actor, tipo de cambio, datos mínimos antes/después y fecha; append-only, protegido contra actualización/borrado. Los eventos de ejecución continúan exclusivamente en `order_service_execution_events`.

No backfill ni migración de datos de ventas. Las nuevas ventas confirmadas con servicios crean su orden en la transacción de confirmación; los pedidos previos conservan solo los eventos que realmente tengan. Rollback debe bloquearse si hay órdenes/auditoría, para no perder historia, y preservar los pedidos/líneas. En SQLite/MySQL, probar FKs, unicidad e índices; no se alteran las tablas de pagos, caja ni inventario.

### 7.9 Pruebas y aceptación de Etapa 5

- Contratos automatizados actuales y resultados de la ejecución se registran en §9.4. Las validaciones de esta sección describen criterios, no sustituyen la evidencia por entorno.

### Decisiones aprobadas para esta etapa

- Pago completo con transacciones aprobadas verificables; no anticipos, crédito ni inicio previo al pago.
- Una orden, una sede y una persona responsable por pedido. Cada línea avanza por separado, pero la cantidad de una línea es indivisible.
- Capacidad explícita `service_technician` y autorización revocable por sede. Administración gestiona; un técnico no obtiene acceso general ni acceso a PDFs/pagos del cliente.
- Para una venta sin sede de recojo, administración elige la sede; no se infiere desde el almacén de despacho.
- Reasignaciones quedan auditadas y no se cambia la sede luego del primer inicio.

No bloquea esta entrega ninguna decisión pendiente. Asignar responsables distintos por línea/sede y completar cantidades parcialmente siguen fuera de alcance.

## 8. Modalidades comerciales y bloqueos

| Modalidad | Diferencia de datos | Regla de seguridad propuesta |
|---|---|---|
| Servicio cobrado | Precio/retribución acordada; operación onerosa. | Clasificación por servicio validada antes de producir desglose/emitir. |
| Incluido en paquete | Paquete y regla explícita de asignación del precio conjunto. | No asumir precio cero; bloquear emisión hasta que contabilidad apruebe reparto y snapshots. |
| Descuento | Precio de referencia, monto/regla y precio final separados. | No duplicar ahorro; descuentos globales siguen pendientes de asignación fiscal. |
| Realmente gratuito | Naturaleza gratuita y motivo, valor referencial cuando corresponda, sin pago atribuido. | No codificar como precio 0 o descuento 100%; bloquear emisión hasta validar IGV, valor/leyenda y materiales. |

Pendientes tributarios de emisión: servicios gratis/cortesías/garantía, paquetes mixtos, valor de materiales incluidos, bonificaciones, descuentos globales, promociones de servicios, asignación entre afectaciones, cargos de diagnóstico, anticipos y pagos parciales, detracciones/percepciones/retenciones/ISC. Conservar pedido y total comercial; representar el cálculo como pendiente/revisión, no como tasa cero.

## 9. Plan de implementación y aceptación

| Fase | Cambio propuesto | Migraciones posibles y pruebas clave |
|---|---|---|
| 0 Política | Aprobación del contador y negocio de actividad, régimen, servicios, materiales, descuentos/gratuidad y perfil faltante. | Ninguna. Matriz por caso y bloqueos explícitos. |
| 1 Perfil | **Implementada en `feature/business-tax-profiles`:** declaración/versionado del régimen, vigencia, historial, permisos y auditoría. No conecta el régimen con readiness ni ventas. | Control singleton y eventos append-only de perfil. Sin columnas en orders en esta etapa. Pruebas SQLite y concurrencia MySQL/InnoDB indicadas en §4.6; revisión visual QA parcial a ~700 px, con escritorio ancho y teléfono pendientes por limitación de viewport. |
| 2 Catálogo | **Implementada en `feature/service-catalog`:** gestión administrativa paginada, búsqueda, filtro de estado y clasificación declarativa opcional. No implica aprobación fiscal. | Tabla `services`, unicidad de código normalizado e índices. Sin stock/reservas ni vínculos a ventas. |
| 3 Líneas/cotización | **Implementada en `main`:** tipo producto/servicio, checkout web, cotización/snapshots, seguimiento y proyección administrativa; POS/proformas y emisión fiscal de servicios bloqueados en esa etapa. | Ver resultados de pruebas y QA visual en §9.1. La revisión visual de escritorio completo y teléfono quedó pendiente en el cierre de esa etapa. |
| 4 POS/proformas | **Implementada en `main` (integración `a81896073a8aaa59a279a87f24d9736102bd13c4`); ver §9.3.** | La clase MySQL/InnoDB aprobó 6 tests/177 assertions; la evidencia visual y sus límites están fechados en §9.3. |
| 5 Órdenes de trabajo | **Implementada en `feature/service-work-orders`; ver §9.4.** Un pedido, una sede/responsable, rol `service_technician`, pago total verificable y eventos de ejecución existentes. | Migración dedicada con unicidad, FKs y auditoría; sin backfill. Ver pruebas y pendiente MySQL en §9.4. |
| 6 Documentos | PDF comercial generalizado y readiness electrónico por snapshots/clasificación. | PDFs históricos, roles/privacidad, pagos aprobados, perfil/régimen y bloqueos; emisión técnica continúa separada y debe admitir servicios mediante alcance explícito. |

Regresiones transversales: checkout, ofertas, reservas/inventario, POS/caja, pagos/Tesorería, proformas, PDFs, snapshots y permisos. Usar SQLite aislado para lógica compatible y MySQL/InnoDB desechable con conexión efectiva verificada para locks, constraints y concurrencia. No ejecutar migraciones en base normal.

### 9.1 Cierre QA de Etapa 3 — `feature/service-order-lines` (2026-12-01)

**Implementado y probado:**

- El carrito permite agregar servicios activos por nombre/código. El servidor cotiza el precio y la clasificación configurada; precios, nombres, códigos y snapshots tributarios se conservan en la línea del pedido.
- Pedido solo de servicios usa recojo comercial, importe de envío cero, y no crea reservas ni movimientos físicos. Pagar o completar el recojo no marca el trabajo ejecutado: la coordinación queda pendiente fuera del flujo disponible.
- En pedidos mixtos, la promoción y los estados de inventario aplican solo a productos; el servicio conserva su línea y snapshot propio. La cancelación física devuelve únicamente los productos.
- Corregida la vigencia de reserva física: los pedidos solo de servicios no reciben `reserved_until`; los caminos de selección, envío y aprobación de pagos no exigen una reserva de almacén inexistente. La expiración física no cancela ni bloquea estos pedidos.
- Corregida la proyección del detalle administrativo: conserva `service_only`, muestra coordinación pendiente en pedidos solo de servicios y mixtos, y evita confundir pago/recojo de productos con ejecución del servicio.
- La confirmación del cliente distingue los mensajes de recojo para productos, servicios y pedidos mixtos. Seguimiento muestra `Servicio pendiente de coordinación`; el PDF comercial usa snapshots de la venta.
- La preparación electrónica rechaza líneas de servicio antes de crear documentos; POS/proformas admiten servicios únicamente en la rama de Etapa 4 identificada en §9.3.

**Validaciones actuales de este cierre (`2026-12-01`):**

- `ServiceOrderLinesTest`: 5 tests, 98 assertions. Incluye servicio solo, cero reservas/movimientos y stock, aprobación de transferencia tras avanzar el tiempo, expiración sin reserva, pedido mixto con promoción, reserva y consumo/restitución solo del producto, snapshots después de editar el catálogo, seguimiento/PDF comercial, estado administrativo y rechazo de preparación fiscal. El fixture del PDF contiene “Diagnóstico de alineación” para revisar caracteres acentuados.
- `CommercialOrderPdfTest`: 6 tests, 66 assertions; `CommercialOrderPdfFrontendTest`: 1/30. El caso de constancia se generó con un registro financiero sintético aprobado; no se usó un voucher pendiente como pago.
- `MySqlServiceOrderLinesConcurrencyTest`: 1 test, 21 assertions; detalle separado abajo.
- `vendor/bin/pint --test` y `php -l` para los PHP modificados en este cierre pasaron; `git diff --check` pasó.

**Evidencia previa conservada (no repetida):**

- `OrderFulfillmentPhaseThreeBTest`: 21 tests, 413 assertions; `TreasuryPaymentRefundServiceTest`: 65/245; `CustomerPaymentSubmissionTest`: 34/359; `CustomerTransferPaymentOptionTest`: 20/125.
- `OrderStabilizationTest`: 29/442 (compatibilidad con pedidos existentes); `AdminOrdersFrontendTest`: 11/521; `OrderSuccessFrontendContractTest`: 1/22.
- `npm run build` completó con el aviso existente de `caniuse-lite` desactualizado y el de chunk grande. No se repitió: este cierre solo cambió PHP, plantillas Blade y documentación.
- Las pruebas PHPUnit de la implementación se ejecutaron con `--no-configuration` y variables de entorno aisladas, porque en PHP 8.5 CLI la ruta de bootstrap de `phpunit.xml` no pasó `is_readable()` aunque el archivo existía y podía cargarse con `require`. No se cambió la configuración del proyecto.

**Evidencia MySQL/InnoDB:**

- El cierre anterior documentó que no había ejecutado la concurrencia MySQL durante su validación SQLite; no se toma ese informe como resultado aprobado.
- En este cierre, como el cambio de `OrderController` afectó la ruta concurrente, se verificó desde Laravel `lubristore_service_order_lines_20261201_test`, MySQL 8.4.3 e InnoDB. Se ejecutó únicamente `MySqlServiceOrderLinesConcurrencyTest`: 1 test, 21 assertions, aprobado. La prueba recreó solo ese esquema dedicado y comprobó dos conexiones, el bloqueo real sobre la sede y una sola orden/línea de servicio sin reservas ni movimientos. No se tocó una base normal.

**PDFs comerciales sintéticos inspeccionados:**

- Se generaron el resumen y la constancia de un pedido solo de servicios pagado (S/ 179.80), y el resumen de un pedido mixto con promoción (producto: S/ 20.00 → S/ 15.00, 2 unidades; ahorro S/ 10.00; servicio S/ 35.50; total S/ 65.50; envío S/ 0.00). Se renderizaron para inspección visual junto con un resumen largo de cuatro páginas.
- La inspección confirmó nombres y código de servicio, acentos, cantidades, precios aplicados, ahorro, envío en cero, total, aviso comercial y saltos de página. El resumen ahora titula su tabla “Detalle de líneas”, usa “Producto o servicio” y “Subtotal de líneas”, evitando referirse a productos inexistentes en pedidos de servicios. El aviso se presenta dentro del contenido de cada tipo de PDF. No se observaron referencias vacías a productos ni texto recortado en los documentos revisados.

**Recorrido visual en instancia QA:** SQLite desechable cargada por Laravel, conexión y archivo efectivo comprobados desde Laravel, SQLite 3.54.1; switches `electronic_invoicing.enabled` y `electronic_invoicing.receipt_beta.enabled` apagados. Se usaron cuenta cliente y administrador sintéticas; no se contactó SUNAT.

- Cliente: servicio agregado al carrito; checkout de servicio solo con recojo sin costo (S/ 49.00) y pedido mixto producto+servicio con promoción de S/ 120.00 a S/ 100.00, servicio de S/ 89.90, envío S/ 0.00 y total S/ 189.90. Confirmación mostró pago pendiente; seguimiento mostró `Servicio pendiente de coordinación`, separó el pago del trabajo y permitió descargar resumen comercial. No se realizó pago real.
- Administración: listado diferenció `Servicio pendiente`; el detalle del pedido de servicio indicó que el pago no registra ejecución y mostró `No requiere inventario`. El detalle mixto indicó coordinación pendiente del servicio junto al progreso físico del producto. La acción de descarga del resumen estuvo disponible; la constancia explicó que no existía pago aprobado verificable.
- La inspección de la interfaz se hizo en la ventana disponible de aproximadamente 703 × 768 px. No fue posible establecer los viewports de escritorio amplio ni de teléfono; esas dos revisiones visuales siguen pendientes. La inspección renderizada de PDFs descrita arriba es independiente de esos viewports. La instancia QA utilizada durante esta corrida ya no se considera persistente.

**Refund de pedidos solo de servicios (QA focalizado):** con un pedido sintético de S/ 179.80, un pago aprobado verificable y el `fulfillment_status=reserved` explícito que asigna el checkout actual, `TreasuryPaymentRefundService::markPending()` devuelve el conflicto previsto en dos intentos. Ese estado operativo no terminal bloquea la solicitud financiera, aunque el pedido no tenga reservas físicas. No cambia pedido, pago ni timestamps; no crea `PaymentRefund`, asiento de refund, historial, reserva o movimiento; y no altera saldos ni `products.stock`. La constancia privada sigue disponible y presenta S/ 179.80 aprobados/netos, S/ 0.00 devueltos y “Pago completo”. La prueba usa una SQLite de QA separada, verificada desde Laravel; no acredita concurrencia MySQL ni modifica documentos reales.

El estado al cierre de Etapa 3 anterior era que cancelar servicios y luego solicitar un refund no tenía flujo. La implementación acotada de §9.2 resuelve la cancelación operativa y habilita Tesorería a aplicar el proceso de refund ya existente cuando sus comprobaciones financieras y de compensación pasen.

## 9.2 Control mínimo de ejecución y cancelación de servicios

**Decisiones vigentes de esta entrega:**

- `order_service_execution_events` es el registro append-only de transiciones de cada línea de servicio. Estados permitidos: `not_started`, `in_progress`, `completed`, `cancelled`. Una línea histórica sin eventos se presenta como `unknown`; no se backfillea ni se infiere desde pago, entrega o recojo.
- El checkout registra `not_started` para cada línea nueva de servicio dentro de la transacción de creación del pedido. Una administración activa puede registrar `in_progress` y luego `completed`, con actor, fecha y observación opcional. El inicio debe registrarse antes del trabajo físico. No hay asignaciones, materiales ni orden de trabajo en esta entrega.
- Una cancelación de pedido solo de servicios requiere que todas sus líneas estén explícitamente `not_started`. Las líneas pasan a `cancelled` y el pedido a `canceled` en una única transacción auditable. La operación no cambia `payment_status`, no crea un refund y no altera inventario.
- En pedidos mixtos, cualquier servicio `in_progress`, `completed` o `unknown` bloquea la cancelación completa antes de compensar productos. Si todos los servicios están `not_started`, se cancelan dentro de la transacción existente y se conserva sin cambios la compensación de las líneas físicas.
- Inicio, cancelación y aprobación financiera se serializan tomando primero el lock del pedido. Las líneas y sus eventos se bloquean por ID. Repeticiones no agregan eventos/cancelaciones. Una notificación remota de pago aprobado recibida tras cancelar queda en revisión financiera manual; no se descarta el cobro ni se acredita automáticamente el pedido cancelado.
- Tesorería usa su servicio de refund vigente, con permiso financiero y pago aprobado verificable. Para servicios la comprobación requiere evidencia de ejecución cancelada y ausencia de reservas/movimientos físicos atribuibles. Abonos en revisión no se borran ni cambian de estado. La constancia refleja los registros internos; registrar un refund no demuestra que el banco o la pasarela hayan devuelto el dinero.
- Los eventos de ejecución tienen FK restrictiva a la línea y triggers de base que rechazan UPDATE/DELETE masivos, además de las protecciones Eloquent. El rollback de la migración se bloquea si hay eventos persistidos; no existe procedimiento automático de archivo.

**Validación de esta entrega (2026-12-01):** `ServiceOrderLinesTest.php` pasó (10 pruebas, 185 assertions); `OrderFulfillmentPhaseThreeBTest.php` (21, 421); `TreasuryPaymentRefundServiceTest.php` (65, 245); `TreasuryPaymentRefundAvailabilityTest.php` (144, 1450); `TreasuryPaymentApprovalTest.php` (111, 1074); `CommercialOrderPdfTest.php` (6, 66); `PaymentApprovedOrderSecondRemotePaymentTest.php` (11, 117); `RemotePaymentStatusTransitionTest.php` (9, 98); `AdminOrdersFrontendTest.php` (11, 530); y `OrderTrackingFrontendContractTest.php` (8, 127). En `lubristore_service_order_lines_20261201_test`, Laravel verificó la base efectiva y motor InnoDB antes de migrar; `MySqlServiceOrderLinesConcurrencyTest.php` pasó (3 pruebas, 71 assertions), observando espera real de lock y verificando el resultado persistido de las carreras de inicio/cancelación y cancelación/aprobación. La carrera puede serializarse con cualquiera de las acciones primero; el resultado respeta ambas operaciones sin estados ni efectos parciales incompatibles. Pint y `pint --test` pasaron en los PHP del lote; `php -l` pasó en los 18 archivos PHP, y volvió a pasar en `ServiceOrderLinesTest.php` tras añadir la cobertura mixta.

**Pendiente visual:** se preparó una instancia QA sobre SQLite aislada, con switches de facturación y transporte Beta apagados, pero Computer Use no pudo identificar con confianza la URL de la sesión de navegador existente. No se afirma que la interfaz se haya inspeccionado. La revisión manual de escritorio y teléfono debe cubrir el detalle administrativo y el seguimiento del cliente.

**Fuera de alcance:** transición operativa de servicios hacia trabajo físico por técnicos, asignaciones, órdenes de trabajo, materiales, cambios de reglas de pago/refund y emisión electrónica.

## 9.3 Etapa 4 — servicios en POS y proformas (integrada en `main`)

**Implementado en `main` (commit `a81896073a8aaa59a279a87f24d9736102bd13c4`):**

- El listado POS reutiliza la ruta actual de búsqueda y devuelve productos y servicios activos tipados. Productos se buscan con sus identificadores existentes y servicios por nombre o código. El frontend conserva `line_type` y una clave de línea distinta por tipo; los payloads antiguos de borradores con solo `product_id` siguen interpretándose como productos.
- La cotización POS relee precios y clasificación tributaria en el servidor. Promociones solo se aplican a productos. Un servicio desactivado o una cotización que cambió requiere actualizar/revisar la cotización aceptada antes del cobro. No se aceptan descuentos manuales ni servicios con precio cero.
- La confirmación mantiene el lock de caja/sesión/borrador, valida la sede y almacén activos, y bloquea los productos/saldos con el flujo existente. Las líneas de servicio no crean saldos, reservas ni movimientos de inventario. Pedido, pago en efectivo, caja, líneas y estado del borrador quedan en la misma transacción. La clave idempotente de venta y su recuperación no cambian.
- Cada línea de servicio recién vendida genera el evento `registered_at_checkout` en estado `not_started`; cobrar o recoger los productos no la marca como ejecutada. Los endpoints de inicio/finalización siguen protegidos por administración activa; el permiso de cajero no se amplía. Para una venta POS con entrega de mostrador ya finalizada, la acción administrativa de ejecución de servicio permanece disponible de forma separada.
- Las proformas reutilizan los snapshots inmutables del borrador, distinguen Producto/Servicio y SKU/Código, conservan promociones de producto y el subtotal de todas las líneas en A4/80 mm/58 mm. Generar o recuperar proforma no crea pago, venta, movimiento de caja, reserva, inventario o evento de ejecución. Resumen y constancia comerciales existentes muestran snapshots y continúan en rutas privadas POS. La solicitud de boleta/factura no se presenta como emisión; el preparador electrónico mantiene el rechazo de líneas de servicio.
- No se habilitan cancelación/refund POS, órdenes de trabajo, asignaciones, materiales, descuentos/promociones de servicios, gratuidades ni ejecución por cajero.

**Pruebas ejecutadas en el estado actual:** `PosCashSalesTest` (11 tests, 215 assertions) y `PosCashSalesFrontendTest` (10 tests, 81 assertions) aprobaron después de corregir el refresco de una venta confirmada; la prueba nueva fija que la confirmación cargue el pedido sin anidar el guard de operación. `PosSaleProformaTest` (5, 144), `ServiceOrderLinesTest` (10, 185) y `tests/js/posSalePayload.test.mjs` (3 pruebas) aprobaron previamente en este lote sobre SQLite en memoria. `CommercialOrderPdfTest` (6, 66) también aprobó anteriormente; no se repitió porque el cambio final fue de interfaz POS y su prueba contractual. No se agregaron migraciones.

**Validaciones de cierre (01/12/2026):** Pint y `php -l` aprobaron los archivos PHP del lote; tras añadir la regresión, `pint --test tests/Feature/PosCashSalesFrontendTest.php tests/Feature/PosCashSalesTest.php` y `php -l` en ambos archivos volvieron a aprobar. `npm run build` aprobó (Vite 4.5.14; mostró advertencias existentes de datos Browserslist antiguos y un chunk mayor a 500 kB). El cierre volvió a ejecutar `git diff --check` después de documentar los resultados.

**QA MySQL/InnoDB (02/12/2026):** Laravel verificó el esquema desechable `lubristore_pos_services_20261202_test`, MySQL 8.4.3 e InnoDB; la base estaba vacía antes de migrar. Una configuración PHPUnit temporal aislada evitó `phpunit.mysql.xml`, que apunta a `lubristore_remote_payments_test`. La clase completa `MySqlPosCashSalesConcurrencyTest` aprobó: 6 tests, 177 assertions. Con conexiones independientes, la prueba confirmó doble confirmación de servicio sin duplicar pedido/pago/caja y sin inventario, ejecución `not_started`; venta mixta serializada frente al cierre, incluida íntegramente en efectivo esperado; POS mixto frente a checkout web por la última unidad sin sobreventa ni reserva duplicada; y recuperación de la venta tras cerrar caja sin duplicados. El test de rollback/reaplicación retira primero la migración de proformas con FK a `pos_sale_drafts`, luego la migración POS y reaplica ambas. Una corrida inicial detectó ese defecto de orden en el test; la clase completa pasó después de corregirlo, sin cambios productivos.

**QA visual y documentos (01/12/2026):** en `http://127.0.0.1:8026/pos`, Laravel confirmó la conexión a una SQLite QA aislada y switches de facturación/SUNAT Beta apagados. En escritorio y 390×844 se revisaron búsqueda, venta solo de servicios, mezcla con producto promocionado, cotización, vuelto, confirmación y estado `not_started`. Las ventas sintéticas #1 y #3 (solo servicio) quedaron pagadas por S/ 35 cada una; la #1 recibió S/ 40 y dio S/ 5 de vuelto, la #3 fue exacta. La venta #2 (producto promocionado + servicio) quedó pagada por S/ 135, efectivo S/ 140, vuelto S/ 5. La base muestra un pago y un movimiento de caja por pedido; los eventos de servicio quedaron `not_started`. En el producto, físico y `products.stock` bajaron de 5 a 4, reserva permaneció en 1, y hubo un movimiento POS de inventario; las ventas solo de servicios no generaron movimientos de inventario. Se generaron y renderizaron proformas para ambos tipos de venta en A4/80 mm/58 mm: una página por formato, nombres/acento legibles, precio regular S/ 109 y promocional S/ 100, total mixto S/ 135, aviso comercial y condiciones visibles, sin recortes. También se renderizaron el resumen y la constancia privados del pedido #1, con pago completo y saldo cero. La venta sintética #3 confirmó además que la pantalla cambia inmediatamente a venta confirmada y ofrece iniciar otra venta. La compatibilidad con impresoras físicas no se probó.

## 9.4 Implementación y cierre QA de Etapa 5 — `feature/service-work-orders` (2026-12-03)

### Implementado

- Una orden de trabajo por pedido confirmado que contenga servicios, creada dentro de la transacción de checkout web o confirmación POS. No se crea para productos solos, borradores, proformas ni pedidos históricos por backfill. La restricción `UNIQUE(order_id)` y el lock del pedido sostienen la idempotencia.
- Migración `2026_12_02_130000_create_service_work_orders_tables.php`: asignaciones por sede, eventos de asignación, órdenes y auditorías append-only con FKs e índices. El rollback se niega si existen asignaciones, órdenes o eventos que perderían historial.
- Administración activa enruta, asigna/reasigna, edita datos operativos, consulta globalmente e inspecciona auditoría. El rol explícito `service_technician` tiene que estar activo y contar con asignación activa a la misma sede; su bandeja/detalle queda limitada a sus trabajos asignados. El rol no tiene permiso de reparto (`can_deliver=false`).
- Inicio y finalización llaman al `OrderServiceExecutionService` compartido. El backend requiere pago completo verificable (estado, timestamp y suma exacta de transacciones aprobadas sin refund) y asignación vigente. El estado por línea sigue únicamente en `OrderServiceExecutionEvent`; pago, entrega o la orden no infieren ejecución.
- La bandeja usa paginación del servidor, búsqueda por pedido/servicio snapshot/técnico/placa y filtros de sede, responsable, canal y estado derivado. La interfaz está integrada al menú administrativo para administración y técnicos.
- Las rutas de asignar/iniciar mantienen el orden `orders` primero. La comprobación de si alguna línea inició es una lectura bloqueante/current read; esto evita que MySQL `REPEATABLE READ` use un snapshot previo mientras una reasignación espera el lock del pedido.
- La asignación, datos del vehículo y ejecución no escriben pagos, caja, inventario, reservas ni movimientos. Las cancelaciones y refunds siguen usando los servicios y protecciones existentes.

### Validaciones ejecutadas en este cierre

- `ServiceWorkOrdersTest`: 3 tests, 56 assertions; permisos, creación, pago verificable, asignación, ejecución, privacidad, auditoría, rollback protegido y ausencia de efectos de inventario.
- `ServiceWorkOrdersFrontendTest`: 1 test, 14 assertions; rutas, menú y contrato frontend.
- Regresiones de frontend existentes: `AdminUsersFrontendTest` (1/44), `AdminSidebarFrontendTest` (2/72) y `PosCashSalesFrontendTest` (10/81) aprobaron tras actualizar expectativas para el rol técnico explícito y su navegación limitada.
- `ServiceOrderLinesTest`: 10 tests, 191 assertions; checkout, cancelación/refund y compatibilidad de líneas de servicio.
- `PosCashSalesTest`: 11 tests, 217 assertions; integración POS y disponibilidad de acciones de ejecución.
- La clase de concurrencia completa `MySqlServiceOrderLinesConcurrencyTest`: 4 tests, 97 assertions en Laravel contra `lubristore_service_order_lines_20261201_test`, MySQL 8.4.3/InnoDB. Usa conexiones independientes y cubre creación repetida, inicio/cancelación, inicio/reasignación y cancelación/aprobación de pago. La carrera inicio/reasignación detectó primero un snapshot obsoleto; tras cambiar a current read, la prueba focalizada aprobó con 24 assertions y la clase completa aprobó. El fixture de asignación inicial también registra su auditoría esperada.
- Las pruebas SQLite usaron la configuración PHPUnit por defecto con `:memory:`. PHP 8.5.13 imprimió una advertencia de inicio existente: el cargador de `php_zip.dll` fue bloqueado por Control de aplicaciones; no impidió las suites ejecutadas.

**Cierre QA adicional (2026-12-03):**

- La migración `2026_12_02_130000_create_service_work_orders_tables` se aplicó en la base desechable `lubristore_service_work_orders_20261203_a1_test`, verificada desde Laravel como MySQL 8.4.3/InnoDB. El rollback sin registros dependientes retiró únicamente sus cuatro tablas y conservó las tablas históricas `orders` y `order_service_execution_events`; después se reaplicó la migración.
- Con una asignación y eventos sintéticos presentes, el rollback lanzó la protección esperada (`Cannot roll back service work order history while audit events exist`). La conexión posterior confirmó que la migración seguía registrada, las cuatro tablas seguían completas y los registros de asignación/auditoría continuaban presentes. No se perdió evidencia ni se retiró parcialmente el esquema. La base QA queda conservada; no se ejecutó rollback sobre la base normal.
- `ServiceWorkOrdersTest`: 4 tests, 80 assertions; incluye revocación, cuenta técnica desactivada, denegación de la ruta administrativa antigua al técnico y lectura/ejecución administrativa de un pedido histórico sin orden de trabajo. También verifica que el detalle técnico no incluya notas internas, auditorías, precios, subtotales ni información financiera.
- `ServiceWorkOrdersFrontendTest`: 1 test, 14 assertions. `vendor/bin/pint --test` pasó para los dos PHP modificados en este cierre; `php -l` pasó para ambos. `npm run build` pasó; quedaron los avisos existentes de `caniuse-lite` desactualizado y chunk grande. `git diff --check` pasó.
- La revisión visual no se pudo completar. Para este intento se preparó una SQLite nueva, se verificó desde Laravel el archivo efectivo y los switches `electronic_invoicing.enabled` y `electronic_invoicing.receipt_beta.enabled` apagados, y se sembraron solo cuentas, pedidos, servicios y órdenes de trabajo sintéticos. La URL nueva y explícita fue `http://127.0.0.1:8041/login`; el servidor informó que inició, pero la petición HTTP expiró y el navegador devolvió `net::ERR_CONNECTION_TIMED_OUT`. El proceso QA se detuvo. No se usó ni se interactuó con la pestaña preexistente `127.0.0.1:8026`. No se afirma una inspección visual.

### Pendientes y límites de verificación

- Falta la revisión visual en 1280×900 y 390×844: bandeja, filtros, detalle, sede/responsable, vehículo, observaciones e historial; vista técnica restringida a trabajos propios; bloqueo de pedido no pagado y ejecución por línea tras pago; reasignación y confirmaciones; cancelación de diálogos sin perder datos; y accesibilidad/desbordamientos. El intento QA identificable expiró en `127.0.0.1:8041`; no se usó la pestaña preexistente `127.0.0.1:8026`.
- El rollback/reaplicación sin registros y el bloqueo de rollback con historial ya se comprobaron en el cierre QA adicional descrito arriba; sus resultados reemplazan el pendiente histórico de la ejecución inicial.
- Los casos de servicios históricos `unknown`, cancelación/refund y conciliación conservan cobertura de `ServiceOrderLinesTest`; esta fase no cambia las reglas de cancelación ni financieras. No se afirma una validación separada para cada modalidad de refund desde el nuevo módulo.
- No se prueba una instalación/despliegue ni se integra esta rama en `main`. No se ejecutaron migraciones en la base normal ni llamadas externas.

Revisión manual pendiente sugerida: iniciar una instancia QA nueva con SQLite desechable y switches SUNAT apagados; comprobar primero la conexión efectiva desde Laravel y que el servidor responda HTTP antes de abrirlo. Abrir `/admin/service-work-orders` como administración activa y como técnico asignado; revisar listado, filtros, detalle, historial, reasignación con motivo, datos de vehículo, bloqueo antes del pago completo y acciones por línea. Repetir a 1280×900 y 390×844 y verificar que un técnico no acceda a trabajos ajenos modificando la URL.

## 10. Decisiones de fases posteriores (no bloquean etapa 1)

Estas decisiones corresponden a la integración posterior del régimen con operaciones y a las fases de servicios, no a guardar una declaración versionada:

1. Revisar con asesor el RUC, personalidad, CIIU principal/secundarios, productos y rol comercial regulado para establecer elegibilidad real, en especial cualquier posible exclusión RER; el nombre “lubricentro” no resuelve el análisis.
2. Confirmar sedes, almacenes, oficinas y unidades de explotación al evaluar NRUS.
3. Decidir en una fase posterior si la ausencia de perfil o `pending_review` bloquea ventas, solo documentos fiscales o ninguna operación comercial. Etapa 1 conserva el flujo actual.
4. Definir obligación/tipos documentales por régimen, actividad y operación; la regla NRUS contra facturas se deberá integrar y probar antes de ofrecerla como control productivo.
5. Aprobar clasificación legal por servicio/producto y evidencia/rol responsable.
6. Aprobar asignación de precio en paquetes mixtos y tratamiento fiscal de descuentos/promociones.
7. Definir incluido, cortesía, garantía, bonificación y gratuito, y naturaleza de materiales.
8. Definir anticipos/pagos parciales de servicios y su interacción con orden de trabajo.
9. Determinar campos mínimos del vehículo, privacidad/retención y roles que asignan/completan trabajos.
10. Cualquier necesidad de corregir declaraciones con vigencia retroactiva requiere una decisión y control contable independiente; etapa 1 no la ofrece.
11. Si el módulo exportará información para libros/declaraciones; calcular impuestos de venta no implica esas capacidades.

## Fuentes oficiales consultadas

Fecha de consulta: **2026-12-01**. Los límites y reglas deben contrastarse de nuevo con norma vigente al implementar.

- [SUNAT Emprender — comparativa de regímenes](https://emprender.sunat.gob.pe/ruc/regimenes-tributarios-mype/regimenes-tributarios)
- [SUNAT — concepto NRUS](https://orientacion.sunat.gob.pe/nuevo-regimen-unico-simplificado-nuevo-rus)
- [SUNAT — condiciones, topes y exclusiones NRUS (PDF)](https://orientacion.sunat.gob.pe/sites/default/files/inline-files/Nuevo_rus_carpeta_V2.pdf#page=3)
- [SUNAT — actividades excluidas RER](https://orientacion.sunat.gob.pe/2937-empresas-no-comprendidas-en-el-regimen-especial)
- [SUNAT — límites e impuestos RER (PDF)](https://orientacion.sunat.gob.pe/sites/default/files/inline-files/RegimenEspecial_renta.pdf#page=4)
- [SUNAT Emprender — RMT](https://emprender.sunat.gob.pe/ruc/regimenes-tributarios-mype/regimen-mype-tributario), [exclusiones](https://orientacion.sunat.gob.pe/6826-02-personas-no-comprendidas) y [pagos](https://orientacion.sunat.gob.pe/6829-05-impuestos-a-pagar)
- [MTPE — REMYPE](https://www.gob.pe/279-registro-de-la-micro-y-pequena-empresa-remype), registro laboral distinto del régimen tributario RMT.
- [SUNAT — Régimen General](https://orientacion.sunat.gob.pe/concepto-del-impuesto-a-la-renta-regimen-general)
- [SUNAT — IGV/IPM por año](https://orientacion.sunat.gob.pe/3053-concepto-tasa-y-operaciones-gravadas-igv-empresas)
- [SUNAT — base imponible IGV](https://orientacion.sunat.gob.pe/3109-05-calculo-del-impuesto)
- [SUNAT — servicios gratuitos en supuestos específicos](https://orientacion.sunat.gob.pe/6878-04-3-tratamiento-de-las-donaciones-de-bienes-y-prestacion-de-servicios-gratuitos-respecto-del-impuesto-general-a-las-ventas-e-impuesto-selectivo-al-consumo)

> El perfil futuro sería información declarada/versionada por el negocio y una entrada a reglas de elegibilidad; no sería certificación SUNAT ni asesoría tributaria.
