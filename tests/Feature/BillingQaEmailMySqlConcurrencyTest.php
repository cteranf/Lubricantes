<?php

namespace Tests\Feature;

use App\Models\ElectronicDocument;
use App\Models\ElectronicReceiptSummary;
use App\Models\ElectronicReceiptSummaryItem;
use App\Models\Order;
use App\Models\User;
use App\Services\BillingQaEmailService;
use App\Services\SunatXmlSignatureService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\Feature\Concerns\RequiresMySqlDriver;
use Tests\Support\SyntheticCertificate;
use Tests\TestCase;

#[Group('mysql')]
class BillingQaEmailMySqlConcurrencyTest extends TestCase
{
    use RequiresMySqlDriver;

    private const DATABASE = 'lubristore_billing_qa_email_20261212_test';

    private string $storageRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(self::DATABASE, getenv('BILLING_QA_EMAIL_MYSQL_TEST_DB'), 'Refusing to write outside the explicitly authorized disposable schema.');
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('127.0.0.1', config('database.connections.mysql.host'));
        $this->assertSame(3306, (int) config('database.connections.mysql.port'));
        $this->assertFalse($this->app->configurationIsCached());

        $identity = DB::selectOne('SELECT DATABASE() AS db, VERSION() AS version, @@default_storage_engine AS default_engine');
        $this->assertSame(self::DATABASE, $identity->db);
        $this->assertNotSame('', $identity->version);
        $this->assertSame('InnoDB', $identity->default_engine);

        foreach (['electronic_documents', 'billing_qa_email_dispatches', 'billing_qa_email_events', 'jobs'] as $table) {
            $engine = DB::selectOne('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
            $this->assertNotNull($engine, "Missing required QA table: {$table}");
            $this->assertSame('InnoDB', $engine->ENGINE, "Expected InnoDB for {$table}.");
        }

        $this->app['env'] = 'staging';
        config([
            'electronic_invoicing.local_only' => true,
            'electronic_invoicing.qa_email.enabled' => true,
            'electronic_invoicing.qa_email.recipients' => ['qa-recipient@example.test'],
            'electronic_invoicing.qa_email.queue_connection' => 'database',
            'electronic_invoicing.qa_email.queue' => 'billing-qa-email',
            'queue.default' => 'database',
            'queue.connections.database.driver' => 'database',
            'queue.connections.database.connection' => 'mysql',
            'queue.connections.database.table' => 'jobs',
            'queue.connections.database.after_commit' => false,
            'mail.default' => 'array',
        ]);

        $this->storageRoot = storage_path('framework/testing/billing-qa-email-20261212-test-storage');
        if (! is_dir($this->storageRoot)) {
            mkdir($this->storageRoot, 0700, true);
        }
        config(['filesystems.disks.local.root' => $this->storageRoot]);
        Storage::forgetDisk('local');
    }

    public function test_two_independent_workers_claim_the_same_dispatch_but_only_one_calls_the_fake_transport(): void
    {
        [$actor, $document] = $this->eligibleReceipt();
        $jobsBefore = DB::table('jobs')->where('queue', 'billing-qa-email')->count();
        $dispatch = app(BillingQaEmailService::class)->request($document, $actor, 'qa-recipient@example.test', (string) Str::uuid());
        $directory = $this->coordinationDirectory();
        $results = $this->runTwoWorkers('handle', $document, $actor, '', $dispatch->id, $directory);

        $this->assertSame(1, array_sum(array_column($results, 'transport_invocations')));
        $this->assertSame(2, count(array_unique(array_column($results, 'connection_id'))), 'Workers must use independent MySQL connections.');
        $this->assertSame('accepted_by_transport', $dispatch->fresh()->status);
        $this->assertSame(3, $dispatch->events()->count());
        $this->assertSame($jobsBefore + 1, DB::table('jobs')->where('queue', 'billing-qa-email')->count());
    }

    public function test_two_independent_requests_with_the_same_key_create_one_dispatch_and_one_durable_job(): void
    {
        [$actor, $document] = $this->eligibleReceipt();
        $key = (string) Str::uuid();
        $jobsBefore = DB::table('jobs')->where('queue', 'billing-qa-email')->count();
        $directory = $this->coordinationDirectory();
        $results = $this->runTwoWorkers('request', $document, $actor, $key, null, $directory);

        $ids = array_unique(array_column($results, 'dispatch_id'));
        $this->assertCount(1, $ids, 'Both callers must recover the same persisted dispatch.');
        $dispatchId = (int) array_values($ids)[0];
        $this->assertSame(2, count(array_unique(array_column($results, 'connection_id'))));
        $this->assertSame(1, DB::table('billing_qa_email_dispatches')->where('electronic_document_id', $document->id)->where('request_key', $key)->count());
        $this->assertSame($jobsBefore + 1, DB::table('jobs')->where('queue', 'billing-qa-email')->count());
        $this->assertSame(1, DB::table('billing_qa_email_events')->where('billing_qa_email_dispatch_id', $dispatchId)->count());
        $this->assertSame('pending', DB::table('billing_qa_email_dispatches')->where('id', $dispatchId)->value('status'));
    }

    public function test_mysql_rollback_refuses_existing_dispatch_history_without_dropping_either_table(): void
    {
        [$actor, $document] = $this->eligibleReceipt();
        $jobsBefore = DB::table('jobs')->where('queue', 'billing-qa-email')->count();
        $dispatch = app(BillingQaEmailService::class)->request($document, $actor, 'qa-recipient@example.test', (string) Str::uuid());
        $migration = require database_path('migrations/2026_12_11_100000_create_billing_qa_email_tables.php');
        $blocked = false;

        try {
            $migration->down();
        } catch (\RuntimeException $exception) {
            $blocked = str_contains($exception->getMessage(), 'envíos QA existentes');
        }

        $this->assertTrue($blocked);
        $this->assertTrue(Schema::hasTable('billing_qa_email_dispatches'));
        $this->assertTrue(Schema::hasTable('billing_qa_email_events'));
        $this->assertSame($jobsBefore + 1, DB::table('jobs')->where('queue', 'billing-qa-email')->count());
        $this->assertSame(1, DB::table('billing_qa_email_dispatches')->where('id', $dispatch->id)->count());
        $this->assertSame(1, DB::table('billing_qa_email_events')->where('billing_qa_email_dispatch_id', $dispatch->id)->count());
    }

    /** @return array{0: User, 1: ElectronicDocument} */
    private function eligibleReceipt(): array
    {
        $issuer = '20123456789';
        $series = 'BQ'.strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $order = Order::query()->create([
            'user_id' => $customer->id, 'status' => 'paid', 'total' => '118.00', 'subtotal' => '118.00',
            'shipping_amount' => '0.00', 'discount_total' => '0.00', 'shipping_info' => [],
            'payment_method' => 'transferencia', 'payment_status' => 'approved', 'delivery_type' => 'pickup',
            'tracking_status' => 'picked_up', 'requested_receipt_type' => 'boleta',
            'requested_recipient_name' => 'Receptor sintético MySQL', 'requested_identity_type' => 'DNI',
            'requested_identity_number' => '12345678', 'requested_receipt_email' => 'qa-recipient@example.test',
        ]);
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(), 'preparation_key' => (string) Str::uuid(),
            'document_type' => 'boleta', 'status' => 'reported', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => ['commercial_name' => 'LubriStore QA', 'legal_name' => 'LubriStore QA SAC', 'tax_id_type' => 'RUC', 'tax_id_number' => $issuer, 'country_code' => 'PE', 'fiscal_address' => 'Dirección sintética'],
            'recipient_snapshot' => ['name' => 'Receptor sintético MySQL', 'document_type' => 'DNI', 'document_number' => '12345678'],
            'lines_snapshot' => ['items' => [['name' => 'Producto sintético QA', 'quantity' => 1, 'unit_price' => '118.00', 'subtotal' => '118.00']]],
            'amounts_snapshot' => ['total' => '118.00'], 'currency' => 'PEN', 'tax_calculation_status' => 'complete',
            'version' => 2, 'prepared_at' => now(), 'series' => $series, 'document_number' => 1,
        ]);

        $certificate = SyntheticCertificate::issue(['commonName' => 'QA '.$issuer], 'synthetic-pass');
        $xml = new \DOMDocument('1.0', 'UTF-8');
        $xml->preserveWhiteSpace = true;
        $xml->loadXML('<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2" xmlns:ext="urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"><ext:UBLExtensions><ext:UBLExtension><ext:ExtensionContent/></ext:UBLExtension></ext:UBLExtensions><cbc:ID>'.$series.'-00000001</cbc:ID></Invoice>');
        $signedXml = app(SunatXmlSignatureService::class)->signAndVerify($xml, $certificate['pkcs12'], 'synthetic-pass', $issuer, $certificate['openssl_config']);
        $xmlPath = 'electronic-invoices/documents/'.$document->id.'/'.$series.'-00000001.xml';
        Storage::disk('local')->put($xmlPath, $signedXml);
        $document->forceFill(['xml_path' => $xmlPath, 'xml_hash' => hash('sha256', $signedXml)])->save();

        $summary = ElectronicReceiptSummary::query()->create([
            'issuer_tax_id' => $issuer, 'environment' => 'testing', 'issue_date' => now()->toDateString(),
            'sequence' => $document->id, 'document_id' => 'RC-QA-'.$document->id, 'status' => 'simulated_accepted', 'document_count' => 1,
            'snapshot' => ['communication_mode' => 'local_simulation'], 'confirmed_at' => now(),
            'communication_status' => 'accepted', 'local_simulation_id' => 'LOCAL-SIM-QA-'.$document->id,
        ]);
        ElectronicReceiptSummaryItem::query()->create([
            'electronic_receipt_summary_id' => $summary->id, 'electronic_document_id' => $document->id,
            'line_number' => 1, 'result_status' => 'simulated_accepted',
        ]);

        return [$actor, $document->fresh()];
    }

    private function coordinationDirectory(): string
    {
        $directory = storage_path('framework/testing/billing-qa-email-race-'.bin2hex(random_bytes(8)));
        mkdir($directory, 0700, true);

        return $directory;
    }

    private function runTwoWorkers(string $action, ElectronicDocument $document, User $actor, string $key, ?int $dispatchId, string $directory): array
    {
        $processes = [];
        $php = [PHP_BINARY];
        $ini = php_ini_loaded_file();
        if (is_string($ini) && $ini !== '') {
            array_push($php, '-c', $ini);
        }
        $environment = array_merge(getenv() ?: [], $_ENV, $_SERVER, [
            'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'DB_CONNECTION' => 'mysql',
            'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306', 'DB_DATABASE' => self::DATABASE,
            'BILLING_QA_EMAIL_MYSQL_TEST_DB' => self::DATABASE,
        ]);

        foreach (['first', 'second'] as $role) {
            $process = new Process([
                ...$php, base_path('tests/Support/billing_qa_email_concurrency_worker.php'), $action,
                (string) $document->id, (string) $actor->id, $key, (string) ($dispatchId ?? ''),
                $role, $directory, $this->storageRoot,
            ], base_path(), $environment);
            $process->setTimeout(90);
            $process->start();
            $processes[$role] = $process;
        }

        $deadline = microtime(true) + 60;
        while (microtime(true) < $deadline) {
            $ready = is_file($directory.'/first.ready') && is_file($directory.'/second.ready');
            $failed = array_filter($processes, fn (Process $process): bool => ! $process->isRunning() && ! $process->isSuccessful());
            if ($ready || $failed !== []) {
                break;
            }
            usleep(20000);
        }

        $this->assertFileExists($directory.'/first.ready', 'First independent worker did not reach the barrier. '.$processes['first']->getErrorOutput().' '.$processes['first']->getOutput());
        $this->assertFileExists($directory.'/second.ready', 'Second independent worker did not reach the barrier. '.$processes['second']->getErrorOutput().' '.$processes['second']->getOutput());
        $firstReady = json_decode((string) file_get_contents($directory.'/first.ready'), true, 512, JSON_THROW_ON_ERROR);
        $secondReady = json_decode((string) file_get_contents($directory.'/second.ready'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(self::DATABASE, $firstReady['database']);
        $this->assertSame(self::DATABASE, $secondReady['database']);
        $this->assertNotSame($firstReady['connection_id'], $secondReady['connection_id']);
        file_put_contents($directory.'/go', 'release');

        foreach ($processes as $process) {
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().' '.$process->getOutput());
        }

        $results = [];
        foreach (['first', 'second'] as $role) {
            $results[] = json_decode((string) file_get_contents($directory.'/'.$role.'.result'), true, 512, JSON_THROW_ON_ERROR);
        }

        return $results;
    }
}
