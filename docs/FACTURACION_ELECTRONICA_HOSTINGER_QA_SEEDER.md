# Seeder explícito para QA de facturación local-only

## Protección y uso

`Database\Seeders\HostingerLocalOnlyQaSeeder` crea únicamente fixtures sintéticos en la base QA alojada. No está registrado en `DatabaseSeeder`, no corre automáticamente al desplegar y no se ejecutó al preparar esta entrega.

El comando es explícito:

```powershell
php artisan db:seed --class='Database\Seeders\HostingerLocalOnlyQaSeeder'
```

Antes de escribir, la ejecución exige simultáneamente `APP_ENV=staging`, `ELECTRONIC_INVOICING_LOCAL_ONLY=true`, conexión Laravel `mysql`, `SELECT DATABASE()` exactamente `u387317232_qa_lubricantes`, motor predeterminado InnoDB, tablas requeridas existentes en InnoDB y bloqueo MySQL exclusivo. Producción, SQLite, otra base o motor, tablas incompletas y ejecuciones concurrentes que no obtengan el bloqueo se rechazan sin escribir.

**No ejecutar en esta tarea.** La ejecución queda a cargo del propietario en la instalación QA autorizada tras confirmar sus variables y conexión efectiva. No usar el comando en producción, instalaciones locales, otras bases QA ni como parte de automatizaciones de despliegue.

## Datos sintéticos

El seeder crea, sin alterar registros preexistentes:

- Categoría activa `Categoría QA facturación local-only`.
- Marca activa `Marca QA local-only`.
- Producto activo `Producto de prueba QA`, SKU `QA-LOCALONLY-118`, precio final `118.00` PEN y clasificación gravada `10` para este escenario sintético.
- Sede activa `Sede QA local-only`, habilitada para recojo y no publicada como sede de atención pública.
- Almacén activo `Almacén QA local-only`, vinculado a esa sede y no designado almacén web principal.
- Saldo inicial físico de 10 unidades mediante `InventoryService::initializeProduct()` y un único movimiento inicial idempotente.

No crea usuarios, permisos, cajas, asignaciones, perfiles, tasas, certificados, pedidos, pagos, documentos, jobs ni transmisiones. La unidad inicial es solo física: las reservas quedan intactas y en cero en una instalación limpia. No se manipula `products.stock` directamente.

## Repetición y conflictos

Identificadores fijos, restricciones únicas y un advisory lock MySQL serializan la ejecución del seeder. Las escrituras de catálogo e inventario se realizan en una transacción. Una repetición sin cambios valida los datos y no añade registros, movimientos ni unidades: el movimiento inicial usa la clave existente `initial-product-{product_id}`.

Si el producto se vendió, reservó, ajustó, tiene otro movimiento/saldo, se cambió su proyección `products.stock` o se modificaron los atributos deterministas, la transacción termina con un conflicto comprensible. No se restablecen existencias a 10 ni se actualiza ningún dato existente. No resolver el conflicto borrando movimientos o reservas; revisar el fixture en la base QA por separado.

## Verificación posterior a la ejecución autorizada

Primero, en Tinker o un comando de lectura, volver a comprobar la conexión desde Laravel:

```php
DB::selectOne('SELECT DATABASE() AS database_name, VERSION() AS mysql_version, @@default_storage_engine AS engine');
```

Consultar el fixture sin incluir datos personales:

```sql
SELECT p.id, p.name, p.sku, p.price, p.tax_affectation, p.stock,
       w.code AS warehouse_code, wi.quantity AS physical_quantity,
       wi.reserved_quantity, COUNT(im.id) AS movement_count
FROM products p
JOIN warehouse_inventories wi ON wi.product_id = p.id
JOIN warehouses w ON w.id = wi.warehouse_id
LEFT JOIN inventory_movements im ON im.product_id = p.id AND im.warehouse_id = w.id
WHERE p.sku = 'QA-LOCALONLY-118' AND w.code = 'QA-LOCALONLY-ALM'
GROUP BY p.id, w.id, wi.id;
```

En una primera ejecución limpia se espera precio `118.00`, clasificación `10`, `products.stock=10`, físico `10`, reservado `0` y un movimiento inicial. Una repetición sin cambios conserva los mismos valores y el mismo conteo. Tras cualquier venta o ajuste, el siguiente intento debe abortar y conservar el saldo alterado.

Las pruebas automatizadas usan la base aislada de PHPUnit/SQLite y no ejecutan el seeder protegido ni se conectan a Hostinger. La coincidencia de destino, rechazo de producción/base ajena, repetibilidad, conflicto de inventario y rollback ante fallo están cubiertos. La ejecución real en la QA alojada y la comprobación visual posterior permanecen pendientes del propietario.
