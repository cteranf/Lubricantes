<?php

namespace Tests\Feature;

use App\Models\CatalogService;
use App\Models\ElectronicDocument;
use App\Models\ElectronicInvoiceSetting;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\ElectronicDocumentSpotAssessmentService;
use App\Services\ElectronicReceiptIssuanceService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\SyntheticCertificate;
use Tests\TestCase;

/** @group mysql */
class MySqlElectronicServiceUblGenerationConcurrencyTest extends TestCase
{
    private const DATABASE = 'lubristore_service_ubl_local_20261205_test';

    private string $connectionName = 'service_ubl_mysql_qa';

    private string $originalConnection;

    private array $certificate;

    private string $issuerRuc;

    private array $privatePaths = [];

    private string $workerRoot;

    private array $workerRoots = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalConnection = config('database.default');
        $this->assertSame(self::DATABASE, getenv('SERVICE_UBL_MYSQL_DATABASE'));
        $this->assertStringEndsWith('_test', self::DATABASE);
        $this->assertNotContains(self::DATABASE, ['lubricantes', 'lubristore_remote_payments_test']);
        $mysql = config('database.connections.mysql');
        $mysql['database'] = self::DATABASE;
        $mysql['engine'] = 'InnoDB';
        config(['database.connections.'.$this->connectionName => $mysql, 'database.default' => $this->connectionName]);
        DB::purge($this->connectionName);
        $target = DB::selectOne('SELECT DATABASE() AS database_name, VERSION() AS mysql_version, @@default_storage_engine AS default_engine');
        $this->assertSame(self::DATABASE, $target->database_name);
        $this->assertStringStartsWith('8.4.', $target->mysql_version);
        $this->assertSame('InnoDB', $target->default_engine);
        Artisan::call('migrate', ['--force' => true]);
        $this->assertSame('InnoDB', DB::table('information_schema.tables')->where('table_schema', self::DATABASE)->where('table_name', 'electronic_documents')->value('ENGINE'));
        $this->assertSame('InnoDB', DB::table('information_schema.tables')->where('table_schema', self::DATABASE)->where('table_name', 'electronic_document_series')->value('ENGINE'));

        config([
            'electronic_invoicing.enabled' => true,
            'electronic_invoicing.sunat.xsd_directory' => resource_path('sunat/xsd'),
            'electronic_invoicing.sunat.invoice_xsd' => resource_path('sunat/xsd/Archivos XSD/2.1/maindoc/UBL-Invoice-2.1.xsd'),
        ]);
        $this->issuerRuc = '20123456789';
        $this->certificate = SyntheticCertificate::issue(['commonName' => $this->issuerRuc], 'synthetic-pass');
        config(['electronic_invoicing.openssl_config' => $this->certificate['openssl_config']]);
        $certificatePath = 'electronic-invoices/testing/service-ubl-mysql-'.Str::lower(Str::random(10)).'.p12';
        Storage::disk('local')->put($certificatePath, $this->certificate['pkcs12']);
        $this->privatePaths[] = $certificatePath;
        ElectronicInvoiceSetting::query()->updateOrCreate(['singleton_key' => 'primary'], [
            'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'certificate_path' => $certificatePath, 'certificate_password_encrypted' => 'synthetic-pass',
            'certificate_expires_at' => now()->addDay(),
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->connectionName)) {
            Storage::disk('local')->delete($this->privatePaths);
            foreach ($this->workerRoots as $root) {
                foreach (glob($root.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
                    if (is_file($path)) {
                        unlink($path);
                    }
                }
                if (is_dir($root)) {
                    rmdir($root);
                }
            }
            DB::disconnect($this->connectionName);
            DB::purge($this->connectionName);
            DB::setDefaultConnection($this->originalConnection);
        }
        parent::tearDown();
    }

    public function test_concurrent_duplicate_generation_recovers_one_number_and_serializes_assessment(): void
    {
        [$actor, $document] = $this->fixture();
        app(ElectronicDocumentSpotAssessmentService::class)->assess($document, $actor, [
            'document_version' => 1, 'idempotency_key' => (string) Str::uuid(), 'outcome' => 'not_subject',
            'facts_considered' => 'Datos sintéticos completos del documento.',
            'rationale' => 'Evaluación no sujeta únicamente para verificar generación local QA.',
        ]);

        $firstNumber = $this->nextNumber();
        $this->runWorkers($document, $actor, ['generate', 'generate']);
        $results = $this->readResults();
        $this->assertSame($results[0]['status'], $results[1]['status']);
        $this->assertSame('locally_generated', $results[0]['status']);
        $this->assertSame($results[0]['document_number'], $results[1]['document_number']);
        $this->assertSame($results[0]['xml_hash'], $results[1]['xml_hash']);
        $document->refresh();
        $this->assertSame($firstNumber, (int) $document->document_number);
        $this->assertSame('locally_generated', $document->status);
        $this->assertSame(0, $document->attempts()->count());
        $this->assertSame(1, $document->events()->where('event_type', 'numbered_and_frozen')->count());
        $this->assertSame(1, $document->events()->where('event_type', 'local_service_ubl_generated')->count());
        $this->assertSame($firstNumber + 1, $this->nextNumber());
        $recovered = app(ElectronicReceiptIssuanceService::class)->generateServicesLocally($document->fresh(), $actor, (int) $document->fresh()->version);
        $this->assertSame($document->document_number, $recovered->document_number);
        $this->assertSame($document->xml_hash, $recovered->xml_hash);
        $this->assertSame(1, $recovered->events()->where('event_type', 'numbered_and_frozen')->count());
        $this->assertSame($firstNumber + 1, $this->nextNumber());

        [$actor, $document] = $this->fixture();
        app(ElectronicDocumentSpotAssessmentService::class)->assess($document, $actor, [
            'document_version' => 1, 'idempotency_key' => (string) Str::uuid(), 'outcome' => 'not_subject',
            'facts_considered' => 'Datos sintéticos completos del documento.',
            'rationale' => 'Evaluación inicial no sujeta para verificar carrera concurrente.',
        ]);
        $nextBeforeRace = $this->nextNumber();
        $this->runWorkers($document, $actor, ['generate', 'assess_subject']);
        $results = $this->readResults();
        $document->refresh();
        $assessmentResult = collect($results)->firstWhere('kind', 'assess_subject');
        $generationResult = collect($results)->firstWhere('kind', 'generate');
        $this->assertNotNull($assessmentResult);
        $this->assertNotNull($generationResult);
        if ($document->status === 'locally_generated') {
            $this->assertSame('success', $generationResult['result']);
            $this->assertSame($nextBeforeRace, (int) $document->document_number);
            $this->assertSame($nextBeforeRace + 1, $this->nextNumber());
            $this->assertSame(409, $assessmentResult['http_status']);
            $frozenEvent = $document->events()->where('event_type', 'numbered_and_frozen')->first();
            $this->assertSame(1, (int) data_get($frozenEvent->changed_fields, 'document_spot_assessment_version'));
        } else {
            $this->assertSame('draft', $document->status);
            $this->assertSame(409, $generationResult['http_status']);
            $this->assertSame('success', $assessmentResult['result']);
            $this->assertNull($document->document_number);
            $this->assertSame($nextBeforeRace, $this->nextNumber());
            $this->assertSame('subject', DB::table('electronic_document_spot_assessments')->where('electronic_document_id', $document->id)->orderByDesc('version')->value('outcome'));
            $this->assertSame(0, $document->attempts()->count());
        }
    }

    public function test_concurrent_distinct_documents_receive_unique_series_numbers(): void
    {
        [$actorA, $documentA] = $this->fixture();
        [$actorB, $documentB] = $this->fixture();
        foreach ([[$actorA, $documentA], [$actorB, $documentB]] as [$actor, $document]) {
            app(ElectronicDocumentSpotAssessmentService::class)->assess($document, $actor, [
                'document_version' => 1, 'idempotency_key' => (string) Str::uuid(), 'outcome' => 'not_subject',
                'facts_considered' => 'Datos sintéticos completos del documento.',
                'rationale' => 'Evaluación no sujeta para comprobar numeración concurrente.',
            ]);
        }

        $firstNumber = $this->nextNumber();
        $this->runConcurrentWorkers([
            ['document' => $documentA, 'actor' => $actorA, 'role' => 'generate'],
            ['document' => $documentB, 'actor' => $actorB, 'role' => 'generate'],
        ]);

        $numbers = [$documentA->fresh()->document_number, $documentB->fresh()->document_number];
        sort($numbers);
        $this->assertSame([$firstNumber, $firstNumber + 1], array_map('intval', $numbers));
        foreach ([$documentA, $documentB] as $document) {
            $fresh = $document->fresh();
            $this->assertSame('locally_generated', $fresh->status);
            $this->assertSame(1, $fresh->events()->where('event_type', 'numbered_and_frozen')->count());
            $this->assertSame(0, $fresh->attempts()->count());
        }
        $this->assertSame($firstNumber + 2, $this->nextNumber());
    }

    private function fixture(): array
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        $code = 'SVC-MYSQL-'.Str::upper(Str::random(8));
        $service = CatalogService::query()->create([
            'code' => $code, 'normalized_code' => $code, 'name' => 'Servicio sintético concurrencia', 'price' => '118.00',
            'currency' => 'PEN', 'unit_code' => 'ZZ', 'quantity_nature' => 'non_quantifiable', 'is_active' => true,
        ]);
        $order = Order::query()->create([
            'user_id' => $customer->id, 'status' => 'paid', 'total' => '118.00', 'subtotal' => '118.00',
            'shipping_amount' => '0.00', 'discount_total' => '0.00', 'shipping_info' => [],
            'payment_method' => 'efectivo', 'payment_status' => 'approved', 'delivery_type' => 'pickup',
            'tracking_status' => 'picked_up', 'requested_receipt_type' => 'factura',
        ]);
        $item = OrderItem::query()->create([
            'order_id' => $order->id, 'line_type' => 'service', 'service_id' => $service->id,
            'product_name' => $service->name, 'line_name_snapshot' => $service->name, 'line_code_snapshot' => $service->code,
            'service_unit_code_snapshot' => 'ZZ', 'service_quantity_nature_snapshot' => 'non_quantifiable',
            'quantity' => 1, 'regular_price' => '118.00', 'price' => '118.00', 'subtotal' => '118.00',
        ]);
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(), 'preparation_key' => (string) Str::uuid(),
            'document_type' => 'factura', 'status' => 'draft', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => ['commercial_name' => 'LubriStore QA', 'legal_name' => 'LubriStore QA S.A.C.', 'tax_id_type' => 'RUC', 'tax_id_number' => $this->issuerRuc, 'country_code' => 'PE', 'fiscal_address' => 'Av. QA 123, Lima'],
            'recipient_snapshot' => ['document_type' => 'RUC', 'document_number' => '20111111111', 'name' => 'Cliente QA'],
            'lines_snapshot' => ['items' => [[
                'order_item_id' => $item->id, 'line_type' => 'service', 'name' => $service->name, 'code' => $service->code,
                'quantity' => 1, 'service_unit_code' => 'ZZ', 'service_quantity_nature' => 'non_quantifiable',
                'regular_price' => '118.00', 'unit_price' => '118.00', 'subtotal' => '118.00',
                'tax' => ['calculation_status' => 'complete', 'tax_affectation' => ['code' => '10'], 'base' => '100.00', 'tax' => '18.00'],
            ]]],
            'amounts_snapshot' => [
                'total' => '118.00', 'shipping_amount' => '0.00', 'operation_type' => '0101',
                'payment_terms' => ['type' => 'cash', 'amount' => '118.00', 'source' => 'order_payment_status'],
                'missing_fields' => [], 'tax_profile_blockers' => [],
                'tax_profile_snapshot' => ['declaration_status' => 'declared', 'regime_code' => 'general', 'version' => 1],
                'tax_snapshot' => [
                    'status' => 'complete', 'missing_fields' => [], 'shipping' => ['gross' => '0.00', 'status' => 'complete'], 'rate_basis_points' => 1800,
                    'totals' => ['gross_minor' => '118.00', 'taxable_base_minor' => '100.00', 'exempt_base_minor' => '0.00', 'unaffected_base_minor' => '0.00', 'tax_minor' => '18.00', 'igv_minor' => '18.00', 'ipm_minor' => '0.00'],
                ],
            ],
            'currency' => 'PEN', 'tax_calculation_status' => 'complete', 'version' => 1, 'prepared_at' => now(),
        ]);

        return [$actor, $document];
    }

    private function runWorkers(ElectronicDocument $document, User $actor, array $roles): void
    {
        $this->runConcurrentWorkers(array_map(
            static fn (string $role): array => ['document' => $document, 'actor' => $actor, 'role' => $role],
            $roles,
        ));
    }

    private function runConcurrentWorkers(array $workers): void
    {
        $root = storage_path('framework/testing/service-ubl-worker-'.Str::lower(Str::random(10)));
        mkdir($root, 0700, true);
        $this->workerRoot = $root;
        $this->workerRoots[] = $root;
        $connection = DB::connection();
        $mysql = config('database.connections.'.$this->connectionName);
        $fixturePaths = [];
        foreach ($workers as $index => $worker) {
            $fixturePath = $root.DIRECTORY_SEPARATOR.'fixture-'.$index.'.json';
            file_put_contents($fixturePath, json_encode([
                'document_id' => $worker['document']->id,
                'actor_id' => $worker['actor']->id,
                'database' => self::DATABASE,
                'root' => $root,
            ], JSON_THROW_ON_ERROR));
            $fixturePaths[$index] = $fixturePath;
        }
        $processes = [];
        try {
            $connection->beginTransaction();
            $orderIds = collect($workers)->map(fn (array $worker): int => (int) $worker['document']->order_id)->unique()->sort()->values();
            Order::query()->whereIn('id', $orderIds)->orderBy('id')->lockForUpdate()->get();
            $documentIds = collect($workers)->map(fn (array $worker): int => (int) $worker['document']->id)->unique()->sort()->values();
            ElectronicDocument::query()->whereIn('id', $documentIds)->orderBy('id')->lockForUpdate()->get();
            foreach ($workers as $index => $worker) {
                $environment = array_merge(getenv(), [
                    'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => (string) config('app.key'),
                    'DB_CONNECTION' => 'mysql', 'DB_HOST' => (string) $mysql['host'], 'DB_PORT' => (string) $mysql['port'],
                    'DB_DATABASE' => self::DATABASE, 'DB_USERNAME' => (string) $mysql['username'], 'DB_PASSWORD' => (string) $mysql['password'],
                    'SERVICE_UBL_DB' => self::DATABASE, 'SERVICE_UBL_HOST' => (string) $mysql['host'], 'SERVICE_UBL_PORT' => (string) $mysql['port'],
                    'SERVICE_UBL_USERNAME' => (string) $mysql['username'], 'SERVICE_UBL_PASSWORD' => (string) $mysql['password'],
                    'SERVICE_UBL_OPENSSL_CONFIG' => (string) $this->certificate['openssl_config'],
                    'SERVICE_UBL_ROLE' => $worker['role'], 'SERVICE_UBL_SLOT' => (string) $index,
                    'SERVICE_UBL_FIXTURE' => $fixturePaths[$index],
                    'SERVICE_UBL_XSD' => resource_path('sunat/xsd/Archivos XSD/2.1/maindoc/UBL-Invoice-2.1.xsd'),
                ]);
                $processes[$index] = proc_open([PHP_BINARY, base_path('tests/Support/service-ubl-mysql-worker.php')], [
                    0 => ['file', 'NUL', 'r'], 1 => ['file', $root.DIRECTORY_SEPARATOR.'out-'.$index.'.log', 'a'], 2 => ['file', $root.DIRECTORY_SEPARATOR.'err-'.$index.'.log', 'a'],
                ], $pipes, base_path(), $environment, ['bypass_shell' => true]);
                $this->assertIsResource($processes[$index]);
            }
            foreach (array_keys($workers) as $index) {
                $this->assertTrue($this->waitFor($root.DIRECTORY_SEPARATOR.'ready-'.$index));
            }
            touch($root.DIRECTORY_SEPARATOR.'start');
            foreach (array_keys($workers) as $index) {
                $this->assertTrue($this->waitFor($root.DIRECTORY_SEPARATOR.'attempting-'.$index));
            }
            $deadline = microtime(true) + 10;
            $waiters = 0;
            while (microtime(true) < $deadline) {
                $waiters = (int) DB::table('performance_schema.data_lock_waits as waits')
                    ->join('performance_schema.data_locks as requested', 'requested.ENGINE_LOCK_ID', '=', 'waits.REQUESTING_ENGINE_LOCK_ID')
                    ->where('requested.OBJECT_SCHEMA', self::DATABASE)->whereIn('requested.OBJECT_NAME', ['orders', 'electronic_documents'])->count();
                if ($waiters > 0) {
                    break;
                }
                usleep(20000);
            }
            $this->assertGreaterThan(0, $waiters, 'Independent worker connections must overlap on the locked order/document rows.');
            $connection->commit();
            foreach ($processes as $index => $process) {
                $exitCode = $this->finish($process);
                $errorLog = (string) @file_get_contents($root.DIRECTORY_SEPARATOR.'err-'.$index.'.log');
                $this->assertSame(0, $exitCode, "Worker {$index} failed: ".trim($errorLog));
            }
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
        }
    }

    private function nextNumber(): int
    {
        return (int) (DB::table('electronic_document_series')
            ->where('issuer_tax_id', $this->issuerRuc)
            ->where('environment', 'testing')
            ->where('document_type', 'factura')
            ->value('next_number') ?? 1);
    }

    private function readResults(): array
    {
        $paths = glob($this->workerRoot.DIRECTORY_SEPARATOR.'result-*.json') ?: [];
        if ($paths === []) {
            $errors = collect(glob($this->workerRoot.DIRECTORY_SEPARATOR.'err-*.log') ?: [])
                ->map(fn (string $path): string => basename($path).': '.trim((string) file_get_contents($path)))
                ->implode(' | ');
            throw new \RuntimeException('No worker result was persisted. '.$errors);
        }

        return collect($paths)
            ->map(fn (string $path): array => json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR))
            ->sortBy('kind')->values()->all();
    }

    private function waitFor(string $path): bool
    {
        $deadline = microtime(true) + 15;
        while (! is_file($path) && microtime(true) < $deadline) {
            usleep(10000);
        }

        return is_file($path);
    }

    private function finish($process): int
    {
        $deadline = microtime(true) + 30;
        do {
            $status = proc_get_status($process);
            if (! $status['running']) {
                proc_close($process);

                return (int) $status['exitcode'];
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        proc_terminate($process);
        proc_close($process);

        return 124;
    }
}
