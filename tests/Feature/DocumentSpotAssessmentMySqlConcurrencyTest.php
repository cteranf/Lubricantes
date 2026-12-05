<?php

namespace Tests\Feature;

use App\Models\CatalogService;
use App\Models\ElectronicDocument;
use App\Models\ElectronicDocumentSpotAssessment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/** @group mysql */
class DocumentSpotAssessmentMySqlConcurrencyTest extends TestCase
{
    private const DATABASE = 'lubristore_document_spot_final_20261205_test';

    private string $connectionName = 'document_spot_assessment_qa';

    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalConnection = config('database.default');
        $this->assertSame(self::DATABASE, getenv('DOCUMENT_SPOT_ASSESSMENT_MYSQL_DATABASE'));
        $this->assertStringEndsWith('_test', self::DATABASE);
        $mysql = config('database.connections.mysql');
        $mysql['database'] = self::DATABASE;
        $mysql['engine'] = 'InnoDB';
        config(['database.connections.'.$this->connectionName => $mysql, 'database.default' => $this->connectionName]);
        DB::purge($this->connectionName);
        $target = DB::selectOne('SELECT DATABASE() AS database_name, VERSION() AS mysql_version, @@default_storage_engine AS default_engine');
        $this->assertSame(self::DATABASE, $target->database_name);
        $this->assertSame('InnoDB', $target->default_engine);
        Artisan::call('migrate', ['--force' => true]);
        $this->assertSame('InnoDB', DB::table('information_schema.tables')->where('table_schema', self::DATABASE)->where('table_name', 'electronic_documents')->value('ENGINE'));
        $migrationName = '2026_12_05_130000_create_electronic_document_spot_assessments_table';
        $migrationRecorded = DB::table('migrations')->where('migration', $migrationName)->exists();
        if (Schema::hasTable('electronic_document_spot_assessments') && ! $migrationRecorded) {
            $this->assertSame(0, DB::table('electronic_document_spot_assessments')->count(), 'An untracked partial table must be empty before QA cleanup.');
            Schema::drop('electronic_document_spot_assessments');
        }
        $this->assertTrue(Schema::hasTable('electronic_document_spot_assessments'));
    }

    protected function tearDown(): void
    {
        DB::disconnect($this->connectionName);
        DB::purge($this->connectionName);
        DB::setDefaultConnection($this->originalConnection);
        parent::tearDown();
    }

    public function test_migration_rollback_reapply_and_concurrent_same_key_are_safe(): void
    {
        if (ElectronicDocumentSpotAssessment::query()->count() === 0) {
            Artisan::call('migrate:rollback', ['--force' => true, '--step' => 1]);
            $this->assertFalse(Schema::hasTable('electronic_document_spot_assessments'));
            Artisan::call('migrate', ['--force' => true, '--path' => 'database/migrations/2026_12_05_130000_create_electronic_document_spot_assessments_table.php']);
        } else {
            $this->assertTrue(DB::table('migrations')->where('migration', '2026_12_05_130000_create_electronic_document_spot_assessments_table')->exists(), 'Existing assessment evidence forbids destructive migration rollback.');
        }
        $this->assertSame('InnoDB', DB::table('information_schema.tables')->where('table_schema', self::DATABASE)->where('table_name', 'electronic_document_spot_assessments')->value('ENGINE'));
        $indexes = DB::table('information_schema.statistics')->selectRaw('INDEX_NAME AS index_name')->where('table_schema', self::DATABASE)->where('table_name', 'electronic_document_spot_assessments')->pluck('index_name')->all();
        $this->assertContains('doc_spot_assessment_version_unique', $indexes);
        $this->assertContains('doc_spot_assessment_idempotency_unique', $indexes);

        [$actor, $document] = $this->fixture();
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'document-spot-'.bin2hex(random_bytes(8));
        mkdir($root, 0700, true);
        $connectionConfig = config('database.connections.'.$this->connectionName);
        $key = (string) Str::uuid();
        $fixture = ['document_id' => $document->id, 'actor_id' => $actor->id, 'database' => self::DATABASE, 'key' => $key, 'root' => $root];
        file_put_contents($root.DIRECTORY_SEPARATOR.'fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR));
        $processes = [];
        $connection = DB::connection();
        try {
            $connection->beginTransaction();
            ElectronicDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            foreach (['A', 'B'] as $role) {
                $environment = array_merge(getenv(), [
                    'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => (string) config('app.key'),
                    'DOCUMENT_SPOT_DB' => self::DATABASE, 'DOCUMENT_SPOT_HOST' => (string) $connectionConfig['host'],
                    'DOCUMENT_SPOT_PORT' => (string) $connectionConfig['port'], 'DOCUMENT_SPOT_USERNAME' => (string) $connectionConfig['username'],
                    'DOCUMENT_SPOT_PASSWORD' => (string) $connectionConfig['password'], 'DOCUMENT_SPOT_ROLE' => $role,
                    'DOCUMENT_SPOT_FIXTURE' => $root.DIRECTORY_SEPARATOR.'fixture.json',
                ]);
                $processes[$role] = proc_open([PHP_BINARY, base_path('tests/Support/document-spot-mysql-worker.php')], [
                    0 => ['file', 'NUL', 'r'], 1 => ['file', $root.DIRECTORY_SEPARATOR.'out-'.$role.'.log', 'a'], 2 => ['file', $root.DIRECTORY_SEPARATOR.'err-'.$role.'.log', 'a'],
                ], $pipes, base_path(), $environment, ['bypass_shell' => true]);
                $this->assertIsResource($processes[$role]);
            }
            $this->assertTrue($this->waitFor($root.DIRECTORY_SEPARATOR.'ready-A'));
            $this->assertTrue($this->waitFor($root.DIRECTORY_SEPARATOR.'ready-B'));
            touch($root.DIRECTORY_SEPARATOR.'start');
            $this->assertTrue($this->waitFor($root.DIRECTORY_SEPARATOR.'attempting-A'));
            $this->assertTrue($this->waitFor($root.DIRECTORY_SEPARATOR.'attempting-B'));
            $deadline = microtime(true) + 10;
            $waiters = 0;
            while (microtime(true) < $deadline) {
                $waiters = (int) DB::table('performance_schema.data_lock_waits as waits')
                    ->join('performance_schema.data_locks as requested', 'requested.ENGINE_LOCK_ID', '=', 'waits.REQUESTING_ENGINE_LOCK_ID')
                    ->where('requested.OBJECT_SCHEMA', self::DATABASE)->where('requested.OBJECT_NAME', 'electronic_documents')->count();
                if ($waiters > 0) {
                    break;
                }
                usleep(20000);
            }
            $this->assertGreaterThan(0, $waiters, 'Independent requests must overlap while the document row is locked.');
            $connection->commit();
            foreach ($processes as $role => $process) {
                $this->assertSame(0, $this->finish($process), "Worker {$role} failed.");
            }
            $a = json_decode((string) file_get_contents($root.DIRECTORY_SEPARATOR.'result-A.json'), true, 16, JSON_THROW_ON_ERROR);
            $b = json_decode((string) file_get_contents($root.DIRECTORY_SEPARATOR.'result-B.json'), true, 16, JSON_THROW_ON_ERROR);
            $this->assertSame($a['assessment_id'], $b['assessment_id']);
            $this->assertSame(1, ElectronicDocumentSpotAssessment::query()->where('electronic_document_id', $document->id)->count());
            $this->assertSame(1, $document->events()->where('event_type', 'document_spot_assessed')->count());

            [$editActor, $editDocument] = $this->fixture();
            $editFixture = ['document_id' => $editDocument->id, 'actor_id' => $editActor->id, 'database' => self::DATABASE, 'key' => (string) Str::uuid(), 'root' => $root, 'document_version' => 1];
            file_put_contents($root.DIRECTORY_SEPARATOR.'edit-fixture.json', json_encode($editFixture, JSON_THROW_ON_ERROR));
            $connection->beginTransaction();
            ElectronicDocument::query()->whereKey($editDocument->id)->lockForUpdate()->firstOrFail();
            $environment = array_merge(getenv(), [
                'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => (string) config('app.key'),
                'DOCUMENT_SPOT_DB' => self::DATABASE, 'DOCUMENT_SPOT_HOST' => (string) $connectionConfig['host'],
                'DOCUMENT_SPOT_PORT' => (string) $connectionConfig['port'], 'DOCUMENT_SPOT_USERNAME' => (string) $connectionConfig['username'],
                'DOCUMENT_SPOT_PASSWORD' => (string) $connectionConfig['password'], 'DOCUMENT_SPOT_ROLE' => 'C',
                'DOCUMENT_SPOT_FIXTURE' => $root.DIRECTORY_SEPARATOR.'edit-fixture.json',
            ]);
            $editWorker = proc_open([PHP_BINARY, base_path('tests/Support/document-spot-mysql-worker.php')], [
                0 => ['file', 'NUL', 'r'], 1 => ['file', $root.DIRECTORY_SEPARATOR.'out-C.log', 'a'], 2 => ['file', $root.DIRECTORY_SEPARATOR.'err-C.log', 'a'],
            ], $pipes, base_path(), $environment, ['bypass_shell' => true]);
            $this->assertIsResource($editWorker);
            $processes['C'] = $editWorker;
            $this->assertTrue($this->waitFor($root.DIRECTORY_SEPARATOR.'ready-C'));
            touch($root.DIRECTORY_SEPARATOR.'start');
            $this->assertTrue($this->waitFor($root.DIRECTORY_SEPARATOR.'attempting-C'));
            $deadline = microtime(true) + 10;
            $editWaiters = 0;
            while (microtime(true) < $deadline) {
                $editWaiters = (int) DB::table('performance_schema.data_lock_waits as waits')
                    ->join('performance_schema.data_locks as requested', 'requested.ENGINE_LOCK_ID', '=', 'waits.REQUESTING_ENGINE_LOCK_ID')
                    ->where('requested.OBJECT_SCHEMA', self::DATABASE)->where('requested.OBJECT_NAME', 'electronic_documents')->count();
                if ($editWaiters > 0) {
                    break;
                }
                usleep(20000);
            }
            $this->assertGreaterThan(0, $editWaiters, 'Assessment must wait for a concurrent draft edit on the same row.');
            $editDocument->forceFill(['recipient_snapshot' => [...$editDocument->recipient_snapshot, 'name' => 'Receptor editado concurrentemente'], 'version' => 2])->save();
            $connection->commit();
            $this->assertSame(0, $this->finish($editWorker));
            $editResult = json_decode((string) file_get_contents($root.DIRECTORY_SEPARATOR.'result-C.json'), true, 16, JSON_THROW_ON_ERROR);
            $this->assertSame(409, $editResult['http_status']);
            $this->assertSame(0, ElectronicDocumentSpotAssessment::query()->where('electronic_document_id', $editDocument->id)->count());

            $migration = require database_path('migrations/2026_12_05_130000_create_electronic_document_spot_assessments_table.php');
            try {
                $migration->down();
                $this->fail('Rollback must be protected when assessment history exists.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('history', $exception->getMessage());
            }
            $this->assertTrue(Schema::hasTable('electronic_document_spot_assessments'));
            $this->assertSame(1, ElectronicDocumentSpotAssessment::query()->where('electronic_document_id', $document->id)->count());
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            foreach ($processes as $process) {
                if (is_resource($process)) {
                    proc_terminate($process);
                    proc_close($process);
                }
            }
            foreach (glob($root.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($root);
        }
    }

    private function fixture(): array
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        $serviceCode = 'DOC-SPOT-MYSQL-'.Str::upper(Str::random(8));
        $service = CatalogService::query()->create(['code' => $serviceCode, 'normalized_code' => $serviceCode, 'name' => 'Servicio QA', 'price' => '10.00', 'currency' => 'PEN', 'unit_code' => 'ZZ', 'quantity_nature' => 'non_quantifiable', 'is_active' => true]);
        $order = Order::query()->create(['user_id' => $customer->id, 'status' => 'pending', 'total' => '10.00', 'subtotal' => '10.00', 'shipping_amount' => '0.00', 'discount_total' => '0.00', 'shipping_info' => [], 'payment_method' => 'transferencia', 'payment_status' => 'pending', 'delivery_type' => 'pickup', 'tracking_status' => 'pending', 'requested_receipt_type' => 'boleta']);
        $line = OrderItem::query()->create(['order_id' => $order->id, 'line_type' => 'service', 'service_id' => $service->id, 'product_name' => $service->name, 'line_name_snapshot' => $service->name, 'line_code_snapshot' => $service->code, 'service_unit_code_snapshot' => 'ZZ', 'service_quantity_nature_snapshot' => 'non_quantifiable', 'quantity' => 1, 'regular_price' => '10.00', 'price' => '10.00', 'subtotal' => '10.00']);
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(), 'preparation_key' => (string) Str::uuid(), 'document_type' => 'boleta', 'status' => 'draft',
            'environment' => 'testing', 'connection_type' => 'direct_sunat', 'seller_snapshot' => ['legal_name' => 'Emisor QA', 'tax_id_number' => '20123456789'],
            'recipient_snapshot' => ['name' => 'Receptor QA'], 'lines_snapshot' => ['items' => [['order_item_id' => $line->id, 'line_type' => 'service', 'name' => $service->name, 'code' => $service->code, 'quantity' => 1, 'service_unit_code' => 'ZZ', 'service_quantity_nature' => 'non_quantifiable', 'unit_price' => '10.00', 'subtotal' => '10.00', 'tax' => ['tax' => '0.00']]]],
            'amounts_snapshot' => ['subtotal' => '10.00', 'discount_total' => '0.00', 'shipping_amount' => '0.00', 'total' => '10.00', 'currency' => 'PEN', 'tax_snapshot' => ['status' => 'pending']],
            'currency' => 'PEN', 'tax_calculation_status' => 'pending_configuration', 'version' => 1, 'prepared_at' => now(),
        ]);

        return [$actor, $document];
    }

    private function waitFor(string $file): bool
    {
        $deadline = microtime(true) + 15;
        while (! is_file($file) && microtime(true) < $deadline) {
            usleep(10000);
        }

        return is_file($file);
    }

    private function finish($process): int
    {
        $deadline = microtime(true) + 20;
        do {
            $status = proc_get_status($process);
            if (! $status['running']) {
                proc_close($process);

                return (int) $status['exitcode'];
            } usleep(20000);
        } while (microtime(true) < $deadline);
        proc_terminate($process);
        proc_close($process);

        return 124;
    }
}
