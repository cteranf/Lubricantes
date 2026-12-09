<?php

namespace Database\Seeders;

use App\Support\HostingerLocalOnlyQaSeederGuard;
use Database\Seeders\Support\HostingerLocalOnlyQaSeedPlan;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Explicit, guarded fixture for the separately hosted local-only billing QA. */
final class HostingerLocalOnlyQaSeeder extends Seeder
{
    private const LOCK_NAME = 'lubristore:hostinger-local-only-qa-seeder:u387317232_qa_lubricantes';

    private const REQUIRED_TABLES = [
        'categories', 'brands', 'products', 'branches', 'warehouses',
        'warehouse_inventories', 'inventory_movements', 'inventory_reservations', 'order_items',
    ];

    public function run(): void
    {
        $guard = app(HostingerLocalOnlyQaSeederGuard::class);
        $guard->assertEnvironment(
            (string) app()->environment(),
            (bool) config('electronic_invoicing.local_only', false),
        );

        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $database = null;
        $engine = null;
        if ($driver === 'mysql') {
            $identity = $connection->selectOne('SELECT DATABASE() AS database_name, @@default_storage_engine AS storage_engine');
            $database = isset($identity->database_name) ? (string) $identity->database_name : null;
            $engine = isset($identity->storage_engine) ? (string) $identity->storage_engine : null;
        }
        $guard->assertDatabase($driver, $database, $engine);
        $this->assertRequiredTablesUseInnoDb($connection);

        $lock = $connection->selectOne('SELECT GET_LOCK(?, 15) AS acquired', [self::LOCK_NAME]);
        if ((int) ($lock->acquired ?? 0) !== 1) {
            throw new RuntimeException('Seeder QA rechazado: no se pudo adquirir el bloqueo exclusivo; no se escribieron datos.');
        }

        try {
            $result = DB::transaction(fn () => app(HostingerLocalOnlyQaSeedPlan::class)->run(), 3);
        } finally {
            try {
                $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [self::LOCK_NAME]);
            } catch (Throwable) {
                // MySQL releases a named lock when this connection closes.
            }
        }

        $message = $result['created']
            ? 'Se creó el producto sintético QA con saldo inicial de 10 unidades.'
            : 'Los registros QA ya existen y no tienen ventas ni cambios; no se modificó el inventario.';
        $this->command?->info($message);
    }

    private function assertRequiredTablesUseInnoDb($connection): void
    {
        $rows = $connection->select(
            'SELECT TABLE_NAME AS table_name, ENGINE AS engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('.implode(',', array_fill(0, count(self::REQUIRED_TABLES), '?')).')',
            self::REQUIRED_TABLES,
        );
        $engines = collect($rows)->mapWithKeys(fn ($row) => [(string) $row->table_name => strtolower((string) $row->engine)]);
        $missing = array_values(array_diff(self::REQUIRED_TABLES, $engines->keys()->all()));
        if ($missing !== []) {
            throw new RuntimeException('Seeder QA rechazado: faltan tablas migradas requeridas: '.implode(', ', $missing).'.');
        }

        $nonTransactional = $engines->filter(fn (string $engine) => $engine !== 'innodb')->keys()->all();
        if ($nonTransactional !== []) {
            throw new RuntimeException('Seeder QA rechazado: estas tablas no usan InnoDB: '.implode(', ', $nonTransactional).'.');
        }
    }
}
