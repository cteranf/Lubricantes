# Índice de documentación

La documentación de LubriStore reúne descripción funcional, contratos técnicos, auditorías y resultados de validación. Los informes fechados son evidencia de un corte: verifica código, pruebas, configuración y base efectiva antes de usarlos como descripción actual.

## Orientación general

- [Instalación y preparación comercial](INSTALACION_Y_PREPARACION_COMERCIAL.md): requisitos, instalación, operación, actualización/recuperación, preparación de piloto y decisiones de venta pendientes. No autoriza despliegues ni afirma emisión fiscal real.
- [Resumen funcional](RESUMEN_FUNCIONAL_LUBRISTORE.md): capacidades de negocio y contexto histórico. Algunas secciones anteriores al módulo de facturación electrónica están desactualizadas; consulta las fases 1–5 y el código actual para ese tema.
- [Informe técnico](INFORME_TECNICO_LUBRISTORE.md): arquitectura, API, modelos, reglas y operación; contiene cortes históricos y debe leerse con sus fechas.
- [Actualización PHP 8.5 / Laravel 13](ACTUALIZACION_PHP85_LARAVEL13.md): versión, adaptación, plataforma y evidencia de pruebas de esa actualización.
- [Cierre técnico de facturación y plataforma](CIERRE_TECNICO_FACTURACION_Y_PHP85_LARAVEL13.md): inventario, configuración reproducible, pruebas y pendientes del corte documentado.

## Facturación electrónica

- [Fase 1: base del módulo](FACTURACION_ELECTRONICA_FASE_1.md)
- [Fase 2: cálculo tributario y snapshots](FACTURACION_ELECTRONICA_FASE_2.md)
- [Fase 3: facturas y transporte Beta](FACTURACION_ELECTRONICA_FASE_3.md)
- [Fase 4: boletas y resúmenes locales](FACTURACION_ELECTRONICA_FASE_4_BOLETAS.md)
- [Fase 5: transporte Beta de resúmenes](FACTURACION_ELECTRONICA_FASE_5_RESUMENES_BETA.md)
- [Correo manual de comprobantes QA](FACTURACION_CORREO_QA.md): envío confirmado a destinatarios permitidos, con cola database dedicada, historial e incertidumbre sin reintento automático. No implica aceptación SUNAT.
- La vista `Ventas → Facturación` separa **Comprobantes** (cada documento y borrador), **Solicitudes pendientes** (pedidos con solicitud sin documento o con borrador editable) y **Resúmenes diarios** (historial paginado). Los filtros y la página se conservan en la URL; los listados son consultas y no inician procesamiento fiscal.
- [Generación local-only en QA staging](FACTURACION_ELECTRONICA_QA_LOCAL_ONLY.md): rutas locales permitidas para boletas, facturas con servicios y factura solo de productos; guardas de staging/local-only y bloqueos de transporte externo.
- [Seeder protegido de QA Hostinger](FACTURACION_ELECTRONICA_HOSTINGER_QA_SEEDER.md): comando manual, destino exacto, fixture determinista de producto gravado e inventario y condiciones de conflicto; no forma parte del despliegue.
- [Auditoría Composer de Fase 3 (JSON)](FACTURACION_ELECTRONICA_FASE_3_COMPOSER_AUDIT.json)

Los informes documentan capacidades y pruebas, no autorizan producción ni demuestran que SUNAT haya aceptado un documento. `LOCAL-SIM`, respuestas interceptadas y llamadas externas son categorías diferentes.

## Perfiles tributarios y servicios

- [Diseño técnico de perfiles tributarios y catálogo de servicios](PERFILES_TRIBUTARIOS_Y_SERVICIOS_DISENO.md): etapas 1–5, 6A y 6B.1/6B.2 están integradas hasta el SHA base anterior a las extensiones locales de factura de productos. La generación UBL de servicios conserva su alcance documentado; adicionalmente, §11.10 describe factura compuesta solo por productos, generada exclusivamente en staging + local-only. Ninguna ruta local implica transmisión o aceptación SUNAT. Producción y las demás operaciones enumeradas como pendientes siguen bloqueadas. La revisión QA del catálogo y órdenes de trabajo se completó el 2026-12-05; el defecto demostrado en el selector de responsables tiene una corrección y regresión local todavía no integrada.
- La página pública `/services` permite buscar y paginar servicios activos, agregarlos al carrito y continuar por el checkout autenticado existente. En la navegación de escritorio, Catálogo y Servicios permanecen visibles y Categorías, Nosotros y Contacto se agrupan en «Más»; el menú móvil conserva todos los enlaces. No gestiona reservas de horario ni muestra datos tributarios internos.
- [Despliegue de servicios y perfiles tributarios](DESPLIEGUE_SERVICIOS_Y_PERFILES_TRIBUTARIOS.md): procedimiento condicionado a identificar el SHA realmente desplegado, revisar migraciones pendientes, respaldos, compatibilidad histórica, actualización y recuperación segura.
- [Perfil tributario sintético para QA](QA_PERFIL_TRIBUTARIO_SYNTHETIC.md): contrato existente de registro versionado, guardas staging/local-only y preservación de snapshots; no declara un régimen real.

## Inventario, pagos y datos comerciales

- [Fase 2 de inventario: sedes, almacenes y reservas](FASE_2_INVENTARIO.md)
- [Auditoría del flujo de pagos y Tesorería](AUDITORIA_FLUJO_PAGOS_Y_TESORERIA.md): informe evolutivo; propuestas y cierres históricos están marcados por fase/fecha.
- [Auditoría de configuración del negocio y documentos de venta](AUDITORIA_CONFIGURACION_NEGOCIO_Y_DOCUMENTOS_VENTA.md): análisis inicial y etapas posteriores; las tablas de carencias del corte inicial no representan necesariamente el estado actual.
- [PDF comerciales](../app/Services/CommercialOrderPdfService.php): resumen del pedido y constancia de pago privados, independientes de SUNAT.
- [Certificación local de auditoría general](CERTIFICACION_LOCAL_AUDITORIA_GENERAL.md)
- [Certificación local de pagos remotos](CERTIFICACION_LOCAL_PAGOS_REMOTOS.md)
- [Certificación local de tablas administrativas](CERTIFICACION_LOCAL_TABLAS_ADMINISTRATIVAS.md)
- [Certificación local de verificación de correo](CERTIFICACION_LOCAL_VERIFICACION_CORREO.md)
- [QA de pago en sede y recojo](QA_PAGO_EN_SEDE_RECOJO.md): pasos manuales para preparar un pedido web antes del cobro y registrar cobro/recojo en la operación administrativa existente; no es un flujo POS.

## Datos territoriales

- [Transición del catálogo territorial](territorial-catalog-transition.md)
- [Seeder territorial oficial](official-territory-seeder.md)

## Cautelas al interpretar el historial

- [Resumen funcional, sección “Posibles ampliaciones”](RESUMEN_FUNCIONAL_LUBRISTORE.md) conserva el corte de noviembre 18 que dice que la emisión/registro de boletas y facturas aún requiere diseño. Las fases 1–5 y los servicios/rutas electrónicos que existen en el árbol actual son posteriores; para capacidades vigentes consulta esos documentos y verifica el código. Esto no prueba emisión real ni aceptación SUNAT.
- [Auditoría de configuración del negocio](AUDITORIA_CONFIGURACION_NEGOCIO_Y_DOCUMENTOS_VENTA.md) declara expresamente un alcance estático en un commit anterior y contiene una matriz de carencias previa a las etapas posteriores.
- [Auditoría de pagos y Tesorería](AUDITORIA_FLUJO_PAGOS_Y_TESORERIA.md) mezcla propuestas iniciales con cierres posteriores. Usa el encabezado/fecha de cada fase y confirma contra servicios y middleware actuales.
- Los comandos de migración, estado de datos, resultados de pruebas y estado de despliegue pertenecen al entorno/corte que el documento identifica. Nunca asumas que se aplicaron en la base o instalación que estás usando.

## Punto de venta (POS)

- [Diseño técnico de POS y caja básica](POS_DISENO_TECNICO.md): contratos implementados para cajas, asignaciones, interfaz de cajero, borradores, venta en efectivo y proformas comerciales imprimibles, con límites y matriz de validación.
