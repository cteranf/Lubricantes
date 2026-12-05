<?php

namespace Tests\Feature;

use App\Models\CatalogService;
use App\Models\ElectronicDocument;
use App\Models\ElectronicDocumentEvent;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ServiceSpotAssessment;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class ServiceSpotAssessmentMySqlConcurrencyTest extends TestCase
{
    private const DATABASE = 'lubristore_service_units_spot_20261205_b7f4_test';

    private string $connectionName = 'service_spot_mysql_qa';

    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalConnection = config('database.default');
        $this->assertSame(self::DATABASE, getenv('SERVICE_SPOT_MYSQL_DATABASE'), 'Refusing to run without the dedicated QA database name.');
        $this->assertStringEndsWith('_test', self::DATABASE);
        $this->assertNotContains(self::DATABASE, ['lubricantes', 'lubristore_remote_payments_test']);

        $mysql = config('database.connections.mysql');
        $mysql['database'] = self::DATABASE;
        $mysql['engine'] = 'InnoDB';
        $mysql['options'] = ($mysql['options'] ?? []) + [\PDO::ATTR_TIMEOUT => 10];
        config(['database.connections.'.$this->connectionName => $mysql]);
        DB::purge($this->connectionName);
        DB::setDefaultConnection($this->connectionName);

        $target = DB::selectOne('SELECT DATABASE() AS database_name, VERSION() AS mysql_version, @@default_storage_engine AS default_engine');
        $this->assertSame(self::DATABASE, $target->database_name);
        $this->assertSame('InnoDB', $target->default_engine);
        Artisan::call('migrate:fresh', ['--force' => true]);
        $engine = DB::table('information_schema.tables')->where('table_schema', self::DATABASE)->where('table_name', 'service_spot_assessments')->value('ENGINE');
        $this->assertSame('InnoDB', $engine);
    }

    protected function tearDown(): void
    {
        DB::disconnect($this->connectionName);
        DB::purge($this->connectionName);
        DB::setDefaultConnection($this->originalConnection);
        parent::tearDown();
    }

    public function test_same_assessment_request_serializes_across_connections_and_migration_rollback_is_guarded(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $documentTableEngine = DB::table('information_schema.tables')->where('table_schema', self::DATABASE)->where('table_name', 'electronic_documents')->value('ENGINE');
        $this->assertSame('InnoDB', $documentTableEngine);
        $indexes = DB::table('information_schema.statistics')->selectRaw('INDEX_NAME AS index_name')
            ->where('table_schema', self::DATABASE)->where('table_name', 'service_spot_assessments')->get()->pluck('index_name')->all();
        $this->assertContains('spot_assessment_idempotency_unique', $indexes);
        $this->assertContains('spot_assessment_line_version_unique', $indexes);
        $foreignKeys = DB::table('information_schema.table_constraints')->where('constraint_schema', self::DATABASE)
            ->where('table_name', 'service_spot_assessments')->where('constraint_type', 'FOREIGN KEY')->count();
        $this->assertSame(3, $foreignKeys);

        Artisan::call('migrate:rollback', ['--force' => true, '--step' => 1]);
        $this->assertFalse(Schema::hasTable('service_spot_assessments'));
        Artisan::call('migrate', ['--force' => true, '--path' => 'database/migrations/2026_12_05_120000_add_service_units_and_spot_assessments.php']);
        $this->assertTrue(Schema::hasTable('service_spot_assessments'));

        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        $service = CatalogService::query()->create([
            'code' => 'MYSQL-SPOT-QA', 'normalized_code' => 'MYSQL-SPOT-QA', 'name' => 'Servicio de prueba',
            'price' => '50.00', 'currency' => 'PEN', 'unit_code' => 'ZZ', 'quantity_nature' => 'quantifiable', 'is_active' => true,
        ]);
        try {
            DB::table('services')->where('id', $service->id)->update(['quantity_nature' => null]);
            $this->fail('MySQL must reject a partial unit/nature pair.');
        } catch (QueryException) {
            $this->assertDatabaseHas('services', ['id' => $service->id, 'unit_code' => 'ZZ', 'quantity_nature' => 'quantifiable']);
        }
        $order = Order::query()->create([
            'user_id' => $customer->id, 'status' => 'pending', 'total' => '50.00', 'subtotal' => '50.00',
            'shipping_amount' => '0.00', 'discount_total' => '0.00', 'shipping_info' => [],
            'payment_method' => 'transferencia', 'payment_status' => 'pending', 'delivery_type' => 'pickup',
            'tracking_status' => 'pending', 'requested_receipt_type' => 'boleta', 'requested_recipient_name' => 'Receptor QA',
        ]);
        $line = OrderItem::query()->create([
            'order_id' => $order->id, 'line_type' => 'service', 'service_id' => $service->id, 'product_id' => null,
            'product_name' => $service->name, 'line_name_snapshot' => $service->name, 'line_code_snapshot' => $service->code,
            'service_unit_code_snapshot' => 'ZZ', 'service_quantity_nature_snapshot' => 'quantifiable',
            'quantity' => 1, 'regular_price' => '50.00', 'price' => '50.00', 'subtotal' => '50.00',
        ]);
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(),
            'preparation_key' => (string) Str::uuid(), 'document_type' => 'boleta', 'status' => 'draft',
            'environment' => 'testing', 'connection_type' => 'direct_sunat', 'seller_snapshot' => ['commercial_name' => 'QA', 'tax_id_number' => '20123456789'],
            'recipient_snapshot' => ['name' => 'Receptor QA'], 'lines_snapshot' => ['items' => [[
                'order_item_id' => $line->id, 'line_type' => 'service', 'name' => $service->name, 'code' => $service->code,
                'service_unit_code' => 'ZZ', 'service_quantity_nature' => 'quantifiable', 'quantity' => 1, 'unit_price' => '50.00',
            ]]], 'amounts_snapshot' => ['total' => '50.00'], 'currency' => 'PEN', 'tax_calculation_status' => 'pending_configuration',
            'version' => 1, 'prepared_at' => now(),
        ]);

        $root = $this->createTempDirectory();
        $key = (string) Str::uuid();
        $config = config('database.connections.'.$this->connectionName);
        $fixture = [
            'database' => self::DATABASE,
            'host' => (string) $config['host'], 'port' => (string) $config['port'],
            'username' => (string) $config['username'], 'password' => (string) $config['password'],
            'actor_id' => (int) $actor->id, 'document_id' => (int) $document->id, 'line_id' => (int) $line->id,
            'idempotency_key' => $key, 'root' => $root,
        ];
        $processes = [];
        $connection = DB::connection();
        try {
            file_put_contents($root.DIRECTORY_SEPARATOR.'fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR));
            $connection->beginTransaction();
            ElectronicDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            $processes['A'] = $this->startWorker($root, 'A', $fixture, $config);
            $processes['B'] = $this->startWorker($root, 'B', $fixture, $config);
            $this->assertTrue($this->waitForFile($root.DIRECTORY_SEPARATOR.'ready-A', 15));
            $this->assertTrue($this->waitForFile($root.DIRECTORY_SEPARATOR.'ready-B', 15));
            touch($root.DIRECTORY_SEPARATOR.'start');
            $this->assertTrue($this->waitForFile($root.DIRECTORY_SEPARATOR.'attempting-A', 15));
            $this->assertTrue($this->waitForFile($root.DIRECTORY_SEPARATOR.'attempting-B', 15));
            $deadline = microtime(true) + 10;
            $waiters = 0;
            while (microtime(true) < $deadline) {
                $waiters = (int) DB::table('performance_schema.data_lock_waits as waits')
                    ->join('performance_schema.data_locks as requested', 'requested.ENGINE_LOCK_ID', '=', 'waits.REQUESTING_ENGINE_LOCK_ID')
                    ->where('requested.OBJECT_SCHEMA', self::DATABASE)
                    ->where('requested.OBJECT_NAME', 'electronic_documents')
                    ->count();
                if ($waiters > 0) {
                    break;
                }
                usleep(20000);
            }
            $this->assertGreaterThan(0, $waiters, 'Both requests must overlap while the document row is locked.');
            $connection->commit();
            foreach ($processes as $role => $process) {
                $this->assertSame(0, $this->finishWorker($process), "Worker {$role} failed.");
            }
            $resultA = json_decode((string) file_get_contents($root.DIRECTORY_SEPARATOR.'result-A.json'), true, 16, JSON_THROW_ON_ERROR);
            $resultB = json_decode((string) file_get_contents($root.DIRECTORY_SEPARATOR.'result-B.json'), true, 16, JSON_THROW_ON_ERROR);
            $this->assertSame($resultA['assessment_id'], $resultB['assessment_id']);
            $this->assertSame(1, ServiceSpotAssessment::query()->count());
            $this->assertSame(1, ElectronicDocumentEvent::query()->where('event_type', 'service_spot_assessed')->count());

            $migration = require database_path('migrations/2026_12_05_120000_add_service_units_and_spot_assessments.php');
            try {
                $migration->down();
                $this->fail('Rollback must preserve assessment history and referenced snapshots.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('assessment history', $exception->getMessage());
            }
            $this->assertSame(1, ServiceSpotAssessment::query()->count());
            $this->assertSame(1, DB::table('information_schema.table_constraints')->where('constraint_schema', self::DATABASE)->where('constraint_name', 'service_spot_assessments_order_item_id_foreign')->count());
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            $this->stopWorkers($processes);
            $this->removeTempDirectory($root);
        }
    }

    private function startWorker(string $root, string $role, array $fixture, array $config)
    {
        $environment = array_merge(getenv(), [
            'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => (string) config('app.key'),
            'SERVICE_SPOT_MYSQL_DATABASE' => $fixture['database'], 'SERVICE_SPOT_MYSQL_HOST' => $fixture['host'],
            'SERVICE_SPOT_MYSQL_PORT' => $fixture['port'], 'SERVICE_SPOT_MYSQL_USERNAME' => $fixture['username'],
            'SERVICE_SPOT_MYSQL_PASSWORD' => $fixture['password'], 'SERVICE_SPOT_MYSQL_ROLE' => $role,
            'SERVICE_SPOT_MYSQL_FIXTURE' => $root.DIRECTORY_SEPARATOR.'fixture.json',
        ]);
        $process = proc_open(
            [PHP_BINARY, base_path('tests/Support/service-spot-mysql-worker.php'), '--role', $role],
            [0 => ['file', 'NUL', 'r'], 1 => ['file', $root.DIRECTORY_SEPARATOR.'stdout-'.$role.'.log', 'a'], 2 => ['file', $root.DIRECTORY_SEPARATOR.'stderr-'.$role.'.log', 'a']],
            $pipes,
            base_path(),
            $environment,
            ['bypass_shell' => true],
        );
        $this->assertTrue(is_resource($process), "Worker {$role} must start.");

        return $process;
    }

    private function finishWorker($process): int
    {
        $deadline = microtime(true) + 20;
        do {
            $status = proc_get_status($process);
            if (! $status['running']) {
                $exit = (int) $status['exitcode'];
                proc_close($process);

                return $exit;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        proc_terminate($process);
        proc_close($process);

        return 124;
    }

    private function stopWorkers(array $processes): void
    {
        foreach ($processes as $process) {
            if (is_resource($process)) {
                $status = proc_get_status($process);
                if ($status['running']) {
                    proc_terminate($process);
                }
                proc_close($process);
            }
        }
    }

    private function waitForFile(string $path, int $timeout): bool
    {
        $deadline = microtime(true) + $timeout;
        while (! is_file($path) && microtime(true) < $deadline) {
            usleep(10000);
        }

        return is_file($path);
    }

    private function createTempDirectory(): string
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'spot-assessment-'.bin2hex(random_bytes(8));
        if (! mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new RuntimeException('Cannot create private test coordination directory.');
        }

        return $root;
    }

    private function removeTempDirectory(string $root): void
    {
        foreach (glob($root.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($root);
    }
}
