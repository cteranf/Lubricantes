<?php

namespace Tests\Feature;

use App\Models\BusinessTaxProfileControl;
use App\Models\Order;
use App\Models\User;
use App\Services\BusinessTaxProfileService;
use App\Services\OrderTaxProfileSnapshotService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** Requires ORDER_TAX_PROFILE_MYSQL_DATABASE to name this disposable QA schema. */
class OrderTaxProfileMySqlConcurrencyTest extends TestCase
{
    private const DATABASE = 'lubristore_order_tax_profile_snapshots_20261203_test';

    private string $connectionName = 'order_tax_profile_mysql_qa';

    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalConnection = config('database.default');
        $database = (string) getenv('ORDER_TAX_PROFILE_MYSQL_DATABASE');
        $this->assertSame(self::DATABASE, $database, 'Refusing to write outside the dedicated order-tax-profile QA schema.');
        $this->assertNotContains($database, ['lubricantes', 'lubristore_remote_payments_test']);

        config([
            'database.connections.'.$this->connectionName => [
                'driver' => 'mysql',
                'host' => (string) getenv('ORDER_TAX_PROFILE_MYSQL_HOST'),
                'port' => (string) getenv('ORDER_TAX_PROFILE_MYSQL_PORT'),
                'database' => $database,
                'username' => (string) getenv('ORDER_TAX_PROFILE_MYSQL_USERNAME'),
                'password' => (string) getenv('ORDER_TAX_PROFILE_MYSQL_PASSWORD'),
                'unix_socket' => '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'prefix_indexes' => true,
                'strict' => true,
                'engine' => 'InnoDB',
                'options' => [\PDO::ATTR_TIMEOUT => 10],
            ],
            'database.default' => $this->connectionName,
        ]);
        DB::purge($this->connectionName);

        $target = DB::selectOne('SELECT DATABASE() AS database_name, VERSION() AS mysql_version, @@default_storage_engine AS default_engine');
        $this->assertSame(self::DATABASE, $target->database_name);
        $this->assertSame('InnoDB', $target->default_engine);
        $this->assertNotSame('', $target->mysql_version);

        Artisan::call('migrate:fresh', ['--force' => true]);
        $engine = DB::table('information_schema.tables')
            ->where('table_schema', self::DATABASE)
            ->where('table_name', 'orders')
            ->value('ENGINE');
        $this->assertSame('InnoDB', $engine);
    }

    protected function tearDown(): void
    {
        DB::disconnect($this->connectionName);
        DB::purge($this->connectionName);
        DB::setDefaultConnection($this->originalConnection);
        parent::tearDown();
    }

    public function test_profile_update_waits_for_sale_snapshot_and_snapshot_migration_rollback_is_protected(): void
    {
        $migration = require database_path('migrations/2026_12_03_000000_add_business_tax_profile_snapshots_to_orders.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('orders', 'tax_profile_snapshot'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('orders', 'tax_profile_snapshot'));

        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $profiles = app(BusinessTaxProfileService::class);
        $profiles->record([
            'action' => 'declared', 'regime_code' => 'rer',
            'effective_from' => now(config('app.timezone'))->toDateString(),
            'reason_code' => 'initial_declaration', 'expected_version' => 0,
            'idempotency_key' => 'c260e40e-7676-4c51-a28a-d4c93e34683c',
        ], $admin);

        $temporary = sys_get_temp_dir().DIRECTORY_SEPARATOR.'order-tax-profile-lock-'.bin2hex(random_bytes(8));
        if (! mkdir($temporary, 0700)) {
            throw new RuntimeException('Could not create the temporary concurrency barrier.');
        }
        $connection = DB::connection();
        $worker = null;

        try {
            $connection->beginTransaction();
            BusinessTaxProfileControl::query()->whereKey(BusinessTaxProfileControl::SINGLETON_KEY)->lockForUpdate()->firstOrFail();
            $snapshot = app(OrderTaxProfileSnapshotService::class)->resolveForOperation(lock: true);

            $worker = $this->startProfileWriter($temporary, $admin->id);
            $this->assertTrue($this->waitForFile($temporary.DIRECTORY_SEPARATOR.'attempting', 15), 'Profile writer did not enter the update call.');
            usleep(300000);
            $this->assertFileDoesNotExist($temporary.DIRECTORY_SEPARATOR.'result.json', 'Writer must wait while sale resolution holds the profile control lock.');

            $order = Order::query()->create([
                'user_id' => $customer->id, 'status' => 'pending', 'subtotal' => '10.00',
                'shipping_amount' => '0.00', 'discount_total' => '0.00', 'total' => '10.00',
                'shipping_info' => [], 'payment_method' => 'transferencia', 'payment_status' => 'pending',
                'delivery_type' => 'pickup', 'tracking_status' => 'pending',
                'business_tax_profile_version_id' => $snapshot['version_id'],
                'tax_profile_snapshot' => $snapshot, 'tax_profile_resolved_at' => $snapshot['resolved_at'],
            ]);
            $connection->commit();

            $this->assertSame(0, $this->finishWorker($worker));
            $worker = null;
            $result = json_decode((string) file_get_contents($temporary.DIRECTORY_SEPARATOR.'result.json'), true, 16, JSON_THROW_ON_ERROR);
            $this->assertSame(2, $result['version']);
            $this->assertSame(1, $order->fresh()->tax_profile_snapshot['version']);
            $this->assertSame('rer', $order->fresh()->tax_profile_snapshot['regime_code']);
            $this->assertSame('rmt', $profiles->resolve(CarbonImmutable::now(config('app.timezone')))?->regime_code);

            try {
                $migration->down();
                $this->fail('Rollback must preserve order tax profile snapshots.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('snapshots de perfil tributario', $exception->getMessage());
            }
            $this->assertTrue(Schema::hasColumn('orders', 'tax_profile_snapshot'));
            $this->assertSame(1, Order::query()->whereKey($order->id)->count());
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            if (is_resource($worker)) {
                proc_terminate($worker);
                proc_close($worker);
            }
            foreach (glob($temporary.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($temporary);
        }
    }

    private function startProfileWriter(string $temporary, int $actorId)
    {
        $environment = array_merge(getenv(), [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_KEY' => (string) config('app.key'),
            'ORDER_TAX_PROFILE_MYSQL_DATABASE' => self::DATABASE,
            'ORDER_TAX_PROFILE_MYSQL_HOST' => (string) getenv('ORDER_TAX_PROFILE_MYSQL_HOST'),
            'ORDER_TAX_PROFILE_MYSQL_PORT' => (string) getenv('ORDER_TAX_PROFILE_MYSQL_PORT'),
            'ORDER_TAX_PROFILE_MYSQL_USERNAME' => (string) getenv('ORDER_TAX_PROFILE_MYSQL_USERNAME'),
            'ORDER_TAX_PROFILE_MYSQL_PASSWORD' => (string) getenv('ORDER_TAX_PROFILE_MYSQL_PASSWORD'),
            'ORDER_TAX_PROFILE_MYSQL_ACTOR_ID' => (string) $actorId,
            'ORDER_TAX_PROFILE_MYSQL_BARRIER' => $temporary,
        ]);
        $process = proc_open(
            [PHP_BINARY, base_path('tests/Support/order-tax-profile-mysql-writer.php')],
            [0 => ['file', 'NUL', 'r'], 1 => ['file', $temporary.DIRECTORY_SEPARATOR.'stdout.log', 'a'], 2 => ['file', $temporary.DIRECTORY_SEPARATOR.'stderr.log', 'a']],
            $pipes,
            base_path(),
            $environment,
            ['bypass_shell' => true],
        );
        $this->assertTrue(is_resource($process), 'Independent profile writer process must start.');

        return $process;
    }

    private function waitForFile(string $path, int $timeoutSeconds): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            if (is_file($path)) {
                return true;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);

        return false;
    }

    private function finishWorker($process): int
    {
        $deadline = microtime(true) + 20;
        do {
            $status = proc_get_status($process);
            if (! $status['running']) {
                $exitCode = (int) $status['exitcode'];
                proc_close($process);

                return $exitCode;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);

        proc_terminate($process);
        proc_close($process);

        return 124;
    }
}
