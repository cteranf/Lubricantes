# Procedimiento para un perfil tributario sintético en Hostinger QA

Este procedimiento usa el contexto versionado `synthetic_qa` para distinguir una declaración de prueba de una declaración del negocio. La etiqueta fija es **ESCENARIO SINTÉTICO QA — NO ES DECLARACIÓN TRIBUTARIA REAL**. No atribuye un régimen al RUC real del propietario, no cambia `pending_review` a aprobado y no valida elegibilidad contable.

## Requisitos y guardas

- Ejecutar únicamente en la instalación QA con `APP_ENV=staging`, `ELECTRONIC_INVOICING_ENABLED=true` y `ELECTRONIC_INVOICING_LOCAL_ONLY=true`. El switch local-only se verifica en la configuración efectiva de Laravel; no basta revisar el archivo `.env`.
- Base autorizada para este procedimiento: `u387317232_qa_lubricantes`. Antes de cualquier escritura, verificar desde la conexión efectiva `SELECT DATABASE()`, versión y motor InnoDB. No ejecutar migraciones ni registrar el perfil desde esta guía.
- Usar un administrador autenticado y activo. El endpoint conserva middleware `auth:sanctum`, `active_user` e `is_admin`.
- Aplicar primero la migración `2026_12_09_000000_add_context_to_business_tax_profile_versions.php` mediante el procedimiento de cambio aprobado para QA. Su rollback se niega si hay versiones que contengan contexto para evitar borrar la marca histórica.
- No cambiar pagos, inventario, clasificación, tasas, solicitudes de comprobante ni switches de transporte. La generación fiscal continúa limitada a generación local de documentos dentro de `staging + local-only`.

## Registro por la interfaz

1. Abrir **Datos del negocio** (`/admin/business-profile`) con la cuenta de administración QA.
2. En **Régimen tributario declarado**, seleccionar **Régimen MYPE Tributario (RMT)**, la fecha efectiva acordada para el escenario y **Escenario sintético de QA** como contexto.
3. Confirmar que se muestra la etiqueta fija completa y registrar la versión. La elegibilidad debe seguir indicando **pendiente de revisión contable**.
4. Verificar en la versión vigente y en el historial la etiqueta, el actor, la fecha efectiva, la fecha de registro y el número de versión.

No selecciones contexto vacío para esta prueba: eso registra una declaración ordinaria, no un escenario sintético.

## Contrato API disponible

El mismo flujo administrativo puede ejecutarse mediante `POST /api/v1/admin/business-tax-profile/versions` con sesión/token de administrador activo:

```json
{
  "action": "declared",
  "regime_code": "rmt",
  "effective_from": "YYYY-MM-DD",
  "reason_code": "initial_declaration",
  "profile_context": "synthetic_qa",
  "expected_version": 0,
  "idempotency_key": "UUID-nuevo-para-esta-solicitud"
}
```

Para una instalación que ya tenga versiones, usar `reason_code` y `expected_version` que correspondan a la transición aprobada; las versiones posteriores no admiten retroactividad. La clave UUID debe ser estable al reintentar la misma solicitud y nueva cuando cambien sus datos. Reutilizarla con otro contexto produce conflicto. El backend rechaza `synthetic_qa` fuera de `APP_ENV=staging` o con local-only apagado, independientemente de los datos enviados.

## Venta futura y preservación histórica

1. Crear una venta QA futura sintética por el flujo normal de checkout con el producto QA de S/ 118 y los datos tributarios/clasificación ya configurados para ese caso. No modificar el pedido #1 ni reutilizar su borrador.
2. Consultar la venta nueva y comprobar `business_tax_profile_version_id` y `tax_profile_snapshot`: debe incluir versión, RMT, fecha/instante de operación, zona horaria, `profile_context=synthetic_qa`, etiqueta fija y `eligibility_status=pending_review`.
3. Preparar su documento fiscal por la bandeja de Facturación. El documento nuevo debe copiar el snapshot del pedido, sin resolver el perfil actual otra vez. Generarlo solo mediante la acción local permitida, tras satisfacer pago y demás requisitos ya vigentes. No confirmar emisión externa, crear resúmenes ni consultar tickets.
4. Comparar, antes y después, los snapshots guardados del pedido #1 y de su documento. Deben permanecer byte-equivalentes/JSON-equivalentes a la evidencia previa; no se ejecuta backfill ni se actualizan históricos.
5. Una boleta sintética solo puede incluirse en un resumen `LOCAL-SIM` mientras la instalación esté en `APP_ENV=staging` y `electronic_invoicing.local_only=true`. El resumen congela el contexto sintético en su snapshot y permanece en `local_simulation`; ni sus intentos ni su identificador `LOCAL-SIM` se convierten en ticket Beta. El worker y las consultas simuladas vuelven a comprobar el modo persistido y el contexto actual antes de procesar. Si el entorno o local-only cambia, no se procesa ni consulta localmente; los documentos y resúmenes sintéticos siguen bloqueados para gateways, tickets, CDR, transporte, workers/reintentos externos y resúmenes Beta, aunque los switches externos se activen después. Los resultados, identificadores y descargas simulados no son una aceptación SUNAT ni generan una CDR.

Consulta de solo lectura para comparación manual; reemplazar `<ID_NUEVO>` por el ID obtenido desde la respuesta autenticada, nunca actualizar filas:

```sql
SELECT id, business_tax_profile_version_id, tax_profile_snapshot
FROM orders
WHERE id IN (1, <ID_NUEVO>);

SELECT id, order_id, status, series, document_number,
       JSON_EXTRACT(amounts_snapshot, '$.tax_profile_snapshot') AS tax_profile_snapshot
FROM electronic_documents
WHERE order_id IN (1, <ID_NUEVO>)
ORDER BY order_id, id;
```

Si no existe evidencia previa legible del snapshot del pedido/documento #1, detener la comparación y registrar esa limitación; no inferir ni reparar el dato histórico.

## Validación local del esquema y del checkout

Ejecución local aislada del 2026-12-09:

- Base: `lubristore_synthetic_tax_context_20261209_test`; conexión verificada desde Laravel. Servidor MySQL 8.4.3, motor predeterminado InnoDB; `users` y `business_tax_profile_versions` también verificadas como InnoDB.
- Se aplicaron las 104 migraciones previas sobre el esquema QA nuevo, se registró antes de la migración una versión histórica sintética con contexto/etiqueta nulos, y luego se aplicó esta migración. Los dos campos quedaron nulos y la fila histórica permaneció intacta.
- El rollback sin marcador sintético retiró solo esta migración y conservó esa fila. La reaplicación funcionó. Se rechazaron seis combinaciones incompatibles de contexto/etiqueta tanto por `INSERT` como por `UPDATE`, incluidas diferencias solo de mayúsculas y etiqueta; la pareja fija válida se aceptó.
- Con una versión `synthetic_qa` existente, el rollback se detuvo antes de alterar la tabla. Se conservaron columnas, migración registrada, fila histórica nula y marcador sintético.
- La primera ejecución reveló el comportamiento SQL de `CHECK` cuando una expresión produce `NULL`: permitía una etiqueta no nula junto a un contexto nulo. La restricción ahora exige explícitamente ambos valores no nulos en la rama sintética y compara ambos textos en forma binaria. El rollback usa `DROP CONSTRAINT`, compatible con la sintaxis documentada de MySQL y MariaDB.
- `CartController` incluye `service_unit_code` y `service_quantity_nature` en la misma huella que valida la confirmación, manteniendo `null` para productos. `OrderTaxCheckoutTest` (7 pruebas, 96 aserciones) conserva el conflicto/recotización al cambiar el perfil y verifica snapshots sintéticos/históricos; `ServiceOrderLinesTest` pasó (13 pruebas, 342 aserciones), incluyendo checkout de servicios.

### MariaDB 12.3.4

Se revisó documentalmente la compatibilidad prevista, no se ejecutó esta migración sobre MariaDB 12.3.4 ni sobre Hostinger. La documentación oficial vigente de MariaDB describe restricciones `CHECK` aplicadas en `ALTER TABLE` y eliminación mediante `DROP CONSTRAINT` ([CONSTRAINT](https://mariadb.com/docs/server/reference/sql-statements/data-definition/constraint), [ALTER TABLE](https://mariadb.com/docs/server/reference/sql-statements/data-definition/alter/alter-table)). MariaDB Foundation registra 12.3.4 como versión estable publicada el 2026-11-16 ([releases](https://mariadb.org/mariadb/all-releases/)). Por ello, la sintaxis usada es compatible según documentación, pero su ejecución efectiva en la versión/servicio de Hostinger queda pendiente.

La base MySQL desechable anterior queda como evidencia local de QA. No se conectó a Hostinger, no se cambió `.env` y no se ejecutaron migraciones en bases normales.

## Corrección de resúmenes LOCAL-SIM — 2026-12-09

Una boleta con snapshot `synthetic_qa` puede incluirse en un resumen solo si el servidor resuelve `local_simulation` y la instalación está en `APP_ENV=staging` con `electronic_invoicing.local_only=true`. La selección no admite un campo `simulated` del cliente; el modo se calcula en backend a partir de configuración y queda congelado en el resumen.

El snapshot conserva `synthetic_tax_profile_context=synthetic_qa` tanto en el resumen como en los snapshots documentales congelados. La bandeja marca el contexto y limita la elegibilidad a LOCAL-SIM. El resumen, su identificador `LOCAL-SIM`, intentos y resultados no se convierten a Beta ni se reutilizan como ticket externo. Procesamiento, outbox, consulta y persistencia de respuestas vuelven a validar modo y snapshots; una respuesta externa o una respuesta falsa no se asocia al resumen local. Al cambiar el entorno o desactivar local-only, no continúa la simulación. Las rutas de gateway, Beta, workers externos y reintentos siguen bloqueadas para los snapshots sintéticos aunque se activen switches externos.

Las respuestas simuladas siguen rotuladas como simulación, no generan CDR y no se presentan como aceptación SUNAT. La descarga LOCAL-SIM conserva el encabezado privado de simulación; la ruta CDR responde 404 en ese modo. Un resumen creado antes de que cambien los switches retiene su modo local y el contexto original.

Verificación local ejecutada con `phpunit.xml` (SQLite `:memory:`), PHP 8.5.13:

- `ElectronicReceiptSummaryTest`: 24 pruebas, 490 aserciones aprobadas.
- `ElectronicInvoicingFoundationTest`: 26 pruebas, 355 aserciones aprobadas.
- `ElectronicInvoicingFrontendTest`: 2 pruebas, 91 aserciones aprobadas.
- Pint `--test`, `php -l` en PHP afectados, `npm run build` y `git diff --check` aprobados.
- El build avisó que `caniuse-lite` está desactualizado y que algunos chunks superan 500 kB; terminó correctamente. No se actualizaron dependencias.

No se usó Hostinger, no se accedió ni modificó el pedido #2 o `B001-00000001`, no se cambió `.env`, no se ejecutaron migraciones y no hubo solicitudes a SUNAT. La revisión visual en Hostinger no forma parte de esta verificación. No se ejecutó MySQL porque este ajuste no añadió esquema ni dependencias nuevas de locks; la cobertura actual de esta corrección es SQLite aislado y transporte local interceptado/simulado.
