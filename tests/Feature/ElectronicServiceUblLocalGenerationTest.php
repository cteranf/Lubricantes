<?php

namespace Tests\Feature;

use App\Contracts\ElectronicInvoiceGateway;
use App\Jobs\ProcessElectronicDocument;
use App\Models\CatalogService;
use App\Models\ElectronicDocument;
use App\Models\ElectronicDocumentAttempt;
use App\Models\ElectronicInvoiceSetting;
use App\Models\ElectronicReceiptSummaryItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\BillingQaEmailPolicy;
use App\Services\DirectSunatGateway;
use App\Services\ElectronicDocumentJobOutboxPublisher;
use App\Services\ElectronicDocumentSpotAssessmentService;
use App\Services\ElectronicReceiptIssuanceService;
use App\Services\ElectronicReceiptSummaryService;
use App\Services\ElectronicServiceUblLocalEligibility;
use App\Services\SunatSchemaBundle;
use App\Services\SunatUblInvoiceBuilder;
use App\Services\SunatXmlSignatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\SyntheticCertificate;
use Tests\TestCase;

class ElectronicServiceUblLocalGenerationTest extends TestCase
{
    use RefreshDatabase;

    private array $certificate;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'electronic_invoicing.enabled' => true,
            'electronic_invoicing.local_only' => false,
            'electronic_invoicing.sunat.xsd_directory' => resource_path('sunat/xsd'),
            'electronic_invoicing.sunat.invoice_xsd' => resource_path('sunat/xsd/Archivos XSD/2.1/maindoc/UBL-Invoice-2.1.xsd'),
            'electronic_invoicing.sunat.summary_xsd' => resource_path('sunat/xsd/Archivos XSD/2.0/maindoc/UBLPE-SummaryDocuments-1.0.xsd'),
        ]);
        Storage::fake('local');
        $this->certificate = SyntheticCertificate::issue(['commonName' => '20123456789'], 'synthetic-pass');
        config(['electronic_invoicing.openssl_config' => $this->certificate['openssl_config']]);
        Storage::disk('local')->put('electronic-invoices/testing/service-local.p12', $this->certificate['pkcs12']);
        ElectronicInvoiceSetting::query()->create([
            'singleton_key' => 'primary', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'certificate_path' => 'electronic-invoices/testing/service-local.p12',
            'certificate_password_encrypted' => 'synthetic-pass', 'certificate_expires_at' => now()->addDay(),
        ]);
    }

    public function test_services_only_and_mixed_invoice_and_receipt_generate_signed_local_ubl_once_from_snapshots(): void
    {
        $this->assertTrue(app(SunatSchemaBundle::class)->isAvailable());
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        Sanctum::actingAs($actor);

        foreach (['boleta', 'factura'] as $type) {
            $number = 0;
            foreach ([false, true] as $mixed) {
                $number++;
                $document = $this->eligibleDocument($type, $mixed);
                $this->recordGlobalAssessment($document, $actor, 'not_subject');
                $beforeOrderItems = OrderItem::query()->count();
                $this->get("/api/v1/billing/electronic-documents/{$document->id}/readiness")
                    ->assertOk()
                    ->assertJsonPath('data.local_service_generation.ready', true)
                    ->assertJsonPath('data.ready', false)
                    ->assertJsonPath('data.blocking_reasons.0', 'service_line_not_supported');

                $response = $this->postJson("/api/v1/billing/electronic-documents/{$document->id}/generate-local-services", ['version' => 1]);
                $response
                    ->assertAccepted()
                    ->assertJsonPath('data.status', 'locally_generated')
                    ->assertJsonPath('data.series', $type === 'factura' ? 'F001' : 'B001')
                    ->assertJsonPath('data.files.xml', true);

                $issued = $document->fresh();
                $this->assertSame($number, (int) $issued->document_number);
                $this->assertSame(0, $issued->attempts()->count());
                $this->assertSame(0, ElectronicReceiptSummaryItem::query()->where('electronic_document_id', $issued->id)->count());
                $this->assertSame($beforeOrderItems, OrderItem::query()->count());
                $this->assertSame('LOCAL_SERVICE_XML_SIGNED_XSD_VALIDATED', $issued->result_code);
                $this->assertStringContainsString('no es aceptación de SUNAT', $issued->result_message);
                $this->assertSame($issued->seller_snapshot, $response->json('data.seller'));
                $this->assertSame(1, $issued->events()->where('event_type', 'numbered_and_frozen')->count());
                $this->assertSame(1, $issued->events()->where('event_type', 'local_service_ubl_generated')->count());
                $this->assertSame(1, (int) data_get($issued->events()->where('event_type', 'numbered_and_frozen')->first()->changed_fields, 'document_spot_assessment_version'));
                $this->assertTrue(Storage::disk('local')->exists($issued->xml_path));
                $xml = Storage::disk('local')->get($issued->xml_path);
                $this->assertSame(hash('sha256', $xml), $issued->xml_hash);
                $this->assertStringContainsString('<cbc:InvoicedQuantity unitCode="ZZ"', $xml);
                $this->assertStringContainsString('Servicio sintético con acentos: diagnóstico y reparación', $xml);
                if ($mixed) {
                    $this->assertStringContainsString('Aceite histórico promocional', $xml);
                    $this->assertStringContainsString('cbc:PriceAmount currencyID="PEN">100.00000000', $xml);
                    $this->assertStringNotContainsString('109.00000000', $xml);
                }
                $dom = new \DOMDocument;
                $dom->resolveExternals = false;
                $dom->substituteEntities = false;
                $this->assertTrue($dom->loadXML($xml, LIBXML_NONET));
                $this->assertTrue(app(SunatSchemaBundle::class)->validate($dom));
                $xmlDownload = $this->get("/api/v1/billing/electronic-documents/{$issued->id}/files/xml")->assertOk();
                $this->assertStringContainsString('private', $xmlDownload->headers->get('Cache-Control'));
                $this->assertStringContainsString('no-store', $xmlDownload->headers->get('Cache-Control'));
                if ($type === 'boleta') {
                    $xmlDownload->assertHeader('X-Receipt-Simulation', 'local-only');
                }

                $retry = $this->postJson("/api/v1/billing/electronic-documents/{$issued->id}/generate-local-services", ['version' => 1])
                    ->assertAccepted()->assertJsonPath('data.document_number', $number);
                $this->assertSame($response->json('data.xml_hash'), $retry->json('data.xml_hash'));
                $this->assertSame(1, $issued->fresh()->events()->where('event_type', 'numbered_and_frozen')->count());
            }
        }
    }

    public function test_product_only_invoice_has_explicit_local_only_generation_and_no_external_side_effects(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'staging');
        config(['electronic_invoicing.local_only' => true]);
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        Sanctum::actingAs($actor);
        $document = $this->eligibleProductInvoiceDocument();

        $readiness = $this->getJson("/api/v1/billing/electronic-documents/{$document->id}/readiness")
            ->assertOk()->assertJsonPath('data.local_only', true)
            ->assertJsonPath('data.external_transport_enabled', false)
            ->assertJsonPath('data.local_product_invoice_generation.ready', true)
            ->assertJsonPath('data.ready', false);
        $this->assertContains('synthetic_qa_profile_external_transport_blocked', $readiness->json('data.blocking_reasons'));
        $this->postJson("/api/v1/billing/electronic-documents/{$document->id}/issue", ['version' => 1])
            ->assertStatus(409)->assertSee('modo local-only');
        $this->assertDraftUnnumbered($document);

        $response = $this->postJson("/api/v1/billing/electronic-documents/{$document->id}/generate-local-product-invoice", ['version' => 1])
            ->assertAccepted()->assertJsonPath('message', 'Factura de prueba generada, firmada y validada localmente. No fue enviada a SUNAT ni representa aceptación.')
            ->assertJsonPath('data.status', 'locally_generated')
            ->assertJsonPath('data.result_code', 'LOCAL_PRODUCT_INVOICE_XML_SIGNED_XSD_VALIDATED')
            ->assertJsonPath('data.files.xml', true)->assertJsonPath('data.files.archive', true)->assertJsonPath('data.files.pdf', true)
            ->assertJsonPath('data.amounts.tax_profile_snapshot.profile_context', 'synthetic_qa');
        $issued = $document->fresh();
        $xml = Storage::disk('local')->get($issued->xml_path);
        $this->assertSame(hash('sha256', $xml), $issued->xml_hash);
        $this->assertStringContainsString('Producto histórico de prueba', $xml);
        $dom = new \DOMDocument;
        $dom->resolveExternals = false;
        $dom->substituteEntities = false;
        $this->assertTrue($dom->loadXML($xml, LIBXML_NONET));
        $this->assertTrue(app(SunatSchemaBundle::class)->validate($dom));
        $this->assertSame(0, $issued->attempts()->count());
        $this->assertDatabaseCount('electronic_document_outbox', 0);
        $this->assertSame(0, ElectronicReceiptSummaryItem::query()->where('electronic_document_id', $issued->id)->count());
        $this->assertSame(1, $issued->events()->where('event_type', 'numbered_and_frozen')->count());
        $this->assertSame(1, $issued->events()->where('event_type', 'local_product_invoice_ubl_generated')->count());
        $this->assertSame('F001', $issued->series);
        $this->assertSame(1, (int) $issued->document_number);
        $this->assertSame($document->seller_snapshot, $response->json('data.seller'));
        $this->assertSame($document->recipient_snapshot, $response->json('data.recipient'));
        $this->assertSame($document->lines_snapshot, $response->json('data.lines'));
        $this->assertSame($document->amounts_snapshot, $response->json('data.amounts'));

        $xmlDownload = $this->get("/api/v1/billing/electronic-documents/{$issued->id}/files/xml")->assertOk();
        $this->assertStringContainsString('private', $xmlDownload->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $xmlDownload->headers->get('Cache-Control'));
        $archiveDownload = $this->get("/api/v1/billing/electronic-documents/{$issued->id}/files/archive")->assertOk();
        $this->assertStringContainsString('private', $archiveDownload->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $archiveDownload->headers->get('Cache-Control'));
        $this->get("/api/v1/billing/electronic-documents/{$issued->id}/files/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        config([
            'electronic_invoicing.qa_email.enabled' => true,
            'electronic_invoicing.qa_email.recipients' => ['qa-invoice@example.test'],
        ]);
        $this->assertTrue(app(BillingQaEmailPolicy::class)->enabled());
        app(BillingQaEmailPolicy::class)->assertEligible($issued, 'qa-invoice@example.test');

        $retry = $this->postJson("/api/v1/billing/electronic-documents/{$issued->id}/generate-local-product-invoice", ['version' => 1])
            ->assertAccepted()->assertJsonPath('data.document_number', 1);
        $this->assertSame($response->json('data.xml_hash'), $retry->json('data.xml_hash'));
        $this->assertSame(1, $issued->fresh()->events()->where('event_type', 'numbered_and_frozen')->count());
        $this->assertSame(0, ElectronicDocumentAttempt::query()->count());
        Http::assertNothingSent();
    }

    public function test_product_invoice_local_route_rejects_non_staging_non_local_only_and_unauthorized_users(): void
    {
        $document = $this->eligibleProductInvoiceDocument();
        Sanctum::actingAs(User::factory()->create(['role' => 'billing', 'is_active' => true]));
        config(['electronic_invoicing.local_only' => true]);
        $this->postJson("/api/v1/billing/electronic-documents/{$document->id}/generate-local-product-invoice", ['version' => 1])->assertStatus(409);
        $this->assertDraftUnnumbered($document);

        $this->app->detectEnvironment(static fn (): string => 'staging');
        config(['electronic_invoicing.local_only' => false]);
        $this->postJson("/api/v1/billing/electronic-documents/{$document->id}/generate-local-product-invoice", ['version' => 1])->assertStatus(409);
        $this->assertDraftUnnumbered($document);

        config(['electronic_invoicing.local_only' => true]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $this->postJson("/api/v1/billing/electronic-documents/{$document->id}/generate-local-product-invoice", ['version' => 1])->assertForbidden();
        $this->assertDraftUnnumbered($document);
        $this->app->detectEnvironment(static fn (): string => 'testing');
    }

    public function test_product_invoice_local_failures_do_not_consume_number_or_leave_usable_files(): void
    {
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        Sanctum::actingAs($actor);
        $this->app->detectEnvironment(static fn (): string => 'staging');
        config(['electronic_invoicing.local_only' => true]);

        $badSchema = $this->eligibleProductInvoiceDocument();
        config(['electronic_invoicing.sunat.invoice_xsd' => resource_path('missing-product-invoice-xsd.xsd')]);
        $this->postJson("/api/v1/billing/electronic-documents/{$badSchema->id}/generate-local-product-invoice", ['version' => 1])->assertStatus(409);
        $this->assertDraftUnnumbered($badSchema);

        config(['electronic_invoicing.sunat.invoice_xsd' => resource_path('sunat/xsd/Archivos XSD/2.1/maindoc/UBL-Invoice-2.1.xsd')]);
        $badSignature = $this->eligibleProductInvoiceDocument();
        $signer = \Mockery::mock(SunatXmlSignatureService::class);
        $signer->shouldReceive('signAndVerify')->once()->andThrow(new \RuntimeException('synthetic signature failure'));
        $this->app->instance(SunatXmlSignatureService::class, $signer);
        $this->app->forgetInstance(ElectronicReceiptIssuanceService::class);
        try {
            app(ElectronicReceiptIssuanceService::class)->generateProductInvoiceLocally($badSignature, $actor, 1);
            $this->fail('A signing failure must abort local product invoice generation.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('synthetic signature failure', $exception->getMessage());
        }
        $this->assertDraftUnnumbered($badSignature);
        $this->app->forgetInstance(SunatXmlSignatureService::class);
        $this->app->forgetInstance(ElectronicReceiptIssuanceService::class);

        $badStorage = $this->eligibleProductInvoiceDocument();
        $collision = 'electronic-invoices/documents/'.$badStorage->id.'/F001-00000001.xml';
        Storage::disk('local')->makeDirectory($collision);
        $this->postJson("/api/v1/billing/electronic-documents/{$badStorage->id}/generate-local-product-invoice", ['version' => 1])->assertServerError();
        $this->assertDraftUnnumbered($badStorage);
        $this->assertSame([], Storage::disk('local')->files($collision));
        $this->assertSame(0, ElectronicDocumentAttempt::query()->count());
        $this->assertDatabaseCount('electronic_document_outbox', 0);
        $this->assertSame(0, DB::table('electronic_document_series')->count());
        $this->app->detectEnvironment(static fn (): string => 'testing');
    }

    public function test_local_service_generation_does_not_depend_on_or_change_the_transport_switch(): void
    {
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        $document = $this->eligibleDocument('factura');
        $this->recordGlobalAssessment($document, $actor, 'not_subject');
        ElectronicInvoiceSetting::query()->where('singleton_key', 'primary')->update(['connection_type' => 'local_simulation']);

        $this->assertTrue(app(ElectronicServiceUblLocalEligibility::class)->readiness($document->fresh(), $document->order)['ready']);
        $generated = app(ElectronicReceiptIssuanceService::class)->generateServicesLocally($document, $actor, 1);

        $this->assertSame('locally_generated', $generated->status);
        $this->assertSame('local_simulation', ElectronicInvoiceSetting::query()->where('singleton_key', 'primary')->value('connection_type'));
        $this->assertSame(0, $generated->attempts()->count());
        $this->assertDatabaseCount('electronic_document_outbox', 0);
    }

    public function test_staging_local_only_allows_existing_local_service_generation_but_not_production(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'staging');
        config(['electronic_invoicing.local_only' => true]);
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $this->getJson('/api/v1/admin/electronic-invoicing/settings')->assertOk()
            ->assertJsonPath('data.local_only', true)
            ->assertJsonPath('data.external_transport_enabled', false)
            ->assertJsonPath('data.connection_available', false);
        Sanctum::actingAs($actor);
        $document = $this->eligibleDocument('factura');
        $this->recordGlobalAssessment($document, $actor, 'not_subject');

        $this->getJson("/api/v1/billing/electronic-documents/{$document->id}/readiness")
            ->assertOk()->assertJsonPath('data.local_only', true)
            ->assertJsonPath('data.external_transport_enabled', false)
            ->assertJsonPath('data.local_service_generation.ready', true);
        $this->postJson("/api/v1/billing/electronic-documents/{$document->id}/generate-local-services", ['version' => 1])
            ->assertAccepted()->assertJsonPath('data.status', 'locally_generated')
            ->assertJsonPath('data.readiness.local_only', true)
            ->assertJsonPath('data.readiness.external_transport_enabled', false);
        $this->assertSame(0, ElectronicDocumentAttempt::query()->count());
        $this->assertDatabaseCount('electronic_document_outbox', 0);

        $externalCandidate = $this->eligibleDocument('factura');
        $this->recordGlobalAssessment($externalCandidate, $actor, 'not_subject');
        $invoiceSeriesNext = DB::table('electronic_document_series')->where('document_type', 'factura')->value('next_number');
        $this->postJson("/api/v1/billing/electronic-documents/{$externalCandidate->id}/issue", ['version' => 1])
            ->assertStatus(409)->assertSee('modo local-only');
        $this->assertSame('draft', $externalCandidate->fresh()->status);
        $this->assertNull($externalCandidate->fresh()->series);
        $this->assertNull($externalCandidate->fresh()->document_number);
        $this->assertSame($invoiceSeriesNext, DB::table('electronic_document_series')->where('document_type', 'factura')->value('next_number'));
        $this->assertSame(0, ElectronicDocumentAttempt::query()->count());
        $this->assertDatabaseCount('electronic_document_outbox', 0);
        try {
            app(DirectSunatGateway::class)->send($externalCandidate, new ElectronicDocumentAttempt);
            $this->fail('Direct invoice transport must be blocked in staging local-only.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        try {
            app(DirectSunatGateway::class)->query(new ElectronicDocumentAttempt);
            $this->fail('Direct invoice status queries must be blocked in staging local-only.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        Http::assertNothingSent();

        $productionDocument = $this->eligibleDocument('factura');
        $this->recordGlobalAssessment($productionDocument, $actor, 'not_subject');
        $seriesNumberBefore = DB::table('electronic_document_series')->where('document_type', 'factura')->value('next_number');
        $this->app->detectEnvironment(static fn (): string => 'production');
        $this->postJson("/api/v1/billing/electronic-documents/{$productionDocument->id}/generate-local-services", ['version' => 1])
            ->assertStatus(409);
        $this->assertSame('draft', $productionDocument->fresh()->status);
        $this->assertNull($productionDocument->fresh()->series);
        $this->assertNull($productionDocument->fresh()->document_number);
        $this->assertSame($seriesNumberBefore, DB::table('electronic_document_series')->where('document_type', 'factura')->value('next_number'));
        $this->app->detectEnvironment(static fn (): string => 'testing');
    }

    public function test_local_only_stops_previously_queued_invoice_jobs_and_outbox_publication(): void
    {
        Http::preventStrayRequests();
        $this->app->detectEnvironment(static fn (): string => 'staging');
        config(['electronic_invoicing.local_only' => true]);
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        $document = $this->eligibleDocument('factura', false);
        $document->forceFill(['status' => 'queued'])->save();
        $attempt = ElectronicDocumentAttempt::query()->create([
            'electronic_document_id' => $document->id, 'initiated_by' => $actor->id, 'attempt_number' => 1,
            'connection_type' => 'direct_sunat', 'environment' => 'testing', 'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => str_repeat('b', 64), 'request_snapshot' => [], 'status' => 'queued', 'started_at' => now(),
        ]);
        DB::table('electronic_document_outbox')->insert(['electronic_document_attempt_id' => $attempt->id]);
        $gateway = \Mockery::mock(ElectronicInvoiceGateway::class);
        $gateway->shouldNotReceive('send');

        $this->assertSame(0, app(ElectronicDocumentJobOutboxPublisher::class)->publishPending());
        (new ProcessElectronicDocument($document->id, $attempt->id))->handle($gateway);

        $this->assertSame('transmission_blocked', $document->fresh()->status);
        $this->assertSame('failed', $attempt->fresh()->status);
        $this->assertSame('LOCAL_ONLY_EXTERNAL_TRANSPORT_BLOCKED', $document->fresh()->result_code);
        $this->assertDatabaseHas('electronic_document_outbox', ['electronic_document_attempt_id' => $attempt->id, 'published_at' => null]);
        Http::assertNothingSent();
    }

    public function test_global_spot_is_required_current_and_not_subject_before_numbering(): void
    {
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        Sanctum::actingAs($actor);

        $missing = $this->eligibleDocument();
        $this->postJson("/api/v1/billing/electronic-documents/{$missing->id}/generate-local-services", ['version' => 1])
            ->assertStatus(409)->assertSee('document_spot_assessment_required');
        $this->assertNull($missing->fresh()->document_number);
        $this->assertDatabaseCount('electronic_document_series', 0);

        $missingDescription = $this->eligibleDocument();
        $lines = $missingDescription->lines_snapshot;
        $lines['items'][0]['name'] = '';
        $missingDescription->forceFill(['lines_snapshot' => $lines])->save();
        $this->recordGlobalAssessment($missingDescription, $actor, 'not_subject');
        $this->postJson("/api/v1/billing/electronic-documents/{$missingDescription->id}/generate-local-services", ['version' => 1])
            ->assertStatus(409)->assertSee('line_description_missing');
        $this->assertNull($missingDescription->fresh()->document_number);

        foreach (['indeterminate', 'subject'] as $outcome) {
            $document = $this->eligibleDocument();
            $this->recordGlobalAssessment($document, $actor, $outcome);
            $this->postJson("/api/v1/billing/electronic-documents/{$document->id}/generate-local-services", ['version' => 1])
                ->assertStatus(409)->assertSee($outcome === 'subject' ? 'document_spot_subject_not_supported' : 'document_spot_treatment_unresolved');
            $this->assertNull($document->fresh()->document_number);
            $this->assertSame(0, $document->fresh()->attempts()->count());
        }

        $stale = $this->eligibleDocument();
        $this->recordGlobalAssessment($stale, $actor, 'not_subject');
        $stale->forceFill(['recipient_snapshot' => [...$stale->recipient_snapshot, 'name' => 'Receptor modificado']])->save();
        $this->postJson("/api/v1/billing/electronic-documents/{$stale->id}/generate-local-services", ['version' => 1])
            ->assertStatus(409)->assertSee('document_spot_assessment_required');
        $this->assertNull($stale->fresh()->document_number);
    }

    public function test_service_documents_remain_blocked_from_legacy_issue_transport_and_summary_routes(): void
    {
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        Sanctum::actingAs($actor);
        $document = $this->eligibleDocument('boleta', false);
        $this->recordGlobalAssessment($document, $actor, 'not_subject');

        $this->postJson("/api/v1/billing/electronic-documents/{$document->id}/issue", ['version' => 1])
            ->assertStatus(409);
        $this->assertNull($document->fresh()->document_number);
        $this->assertSame(0, ElectronicDocumentAttempt::query()->count());
        $this->assertSame(0, DB::table('electronic_document_outbox')->count());

        $document->forceFill(['status' => 'ready_for_summary', 'series' => 'B001', 'document_number' => 901,
            'confirmed_by' => $actor->id, 'confirmed_at' => now(), 'xml_path' => 'electronic-invoices/documents/'.$document->id.'/service.xml'])->save();
        Storage::disk('local')->put($document->xml_path, '<synthetic/>');
        try {
            app(ElectronicReceiptSummaryService::class)->confirm([['id' => $document->id, 'version' => $document->version]], $actor);
            $this->fail('Service lines must not enter a receipt summary.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame(0, DB::table('electronic_receipt_summaries')->count());
        $this->assertSame(0, ElectronicDocumentAttempt::query()->count());

        $invoice = $this->eligibleDocument('factura', false);
        $this->recordGlobalAssessment($invoice, $actor, 'not_subject');
        $this->postJson("/api/v1/billing/electronic-documents/{$invoice->id}/issue", ['version' => 1])->assertStatus(409);
        $this->assertNull($invoice->fresh()->document_number);
        $this->assertSame(0, ElectronicDocumentAttempt::query()->count());

        try {
            app(DirectSunatGateway::class)->send($invoice, new ElectronicDocumentAttempt);
            $this->fail('Direct transport must reject a service document before HTTP.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('no pueden usar el transporte SUNAT', $exception->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_a_queued_service_document_is_blocked_by_worker_before_gateway_invocation(): void
    {
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        $document = $this->eligibleDocument('factura', false);
        $document->forceFill(['status' => 'queued'])->save();
        $attempt = ElectronicDocumentAttempt::query()->create([
            'electronic_document_id' => $document->id, 'initiated_by' => $actor->id, 'attempt_number' => 1,
            'connection_type' => 'direct_sunat', 'environment' => 'testing', 'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => str_repeat('a', 64), 'request_snapshot' => [], 'status' => 'queued', 'started_at' => now(),
        ]);
        $gateway = \Mockery::mock(ElectronicInvoiceGateway::class);
        $gateway->shouldNotReceive('send');

        (new ProcessElectronicDocument($document->id, $attempt->id))->handle($gateway);

        $this->assertSame('transmission_blocked', $document->fresh()->status);
        $this->assertSame('failed', $attempt->fresh()->status);
        $this->assertSame('SERVICE_LINE_NOT_TRANSMITTABLE', $document->fresh()->result_code);
        $this->assertSame(1, $document->fresh()->events()->where('event_type', 'service_transmission_blocked')->count());
        Http::assertNothingSent();
    }

    public function test_local_service_generation_is_restricted_to_active_billing_users(): void
    {
        $document = $this->eligibleDocument();
        $this->postJson("/api/v1/billing/electronic-documents/{$document->id}/generate-local-services", ['version' => 1])->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $this->postJson("/api/v1/billing/electronic-documents/{$document->id}/generate-local-services", ['version' => 1])->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['role' => 'billing', 'is_active' => false]));
        $this->postJson("/api/v1/billing/electronic-documents/{$document->id}/generate-local-services", ['version' => 1])->assertForbidden();
    }

    public function test_xsd_xml_and_signature_failures_roll_back_numbering_and_document_state(): void
    {
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        Sanctum::actingAs($actor);
        $document = $this->eligibleDocument();
        $this->recordGlobalAssessment($document, $actor, 'not_subject');

        config(['electronic_invoicing.sunat.invoice_xsd' => resource_path('missing-test-schema.xsd')]);
        $this->postJson("/api/v1/billing/electronic-documents/{$document->id}/generate-local-services", ['version' => 1])->assertStatus(409);
        $this->assertDraftUnnumbered($document);

        config(['electronic_invoicing.sunat.invoice_xsd' => resource_path('sunat/xsd/Archivos XSD/2.1/maindoc/UBL-Invoice-2.1.xsd')]);
        $builder = \Mockery::mock(SunatUblInvoiceBuilder::class);
        $builder->shouldReceive('build')->once()->andThrow(new \RuntimeException('synthetic XML failure'));
        $this->app->instance(SunatUblInvoiceBuilder::class, $builder);
        $this->app->forgetInstance(ElectronicReceiptIssuanceService::class);
        try {
            app(ElectronicReceiptIssuanceService::class)->generateServicesLocally($document, $actor, (int) $document->version);
            $this->fail('The builder failure must abort local generation.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('synthetic XML failure', $exception->getMessage());
        }
        $this->assertDraftUnnumbered($document);

        $this->app->forgetInstance(SunatUblInvoiceBuilder::class);
        $signer = \Mockery::mock(SunatXmlSignatureService::class);
        $signer->shouldReceive('signAndVerify')->once()->andThrow(new \RuntimeException('synthetic signature failure'));
        $this->app->instance(SunatXmlSignatureService::class, $signer);
        $this->app->forgetInstance(ElectronicReceiptIssuanceService::class);
        try {
            app(ElectronicReceiptIssuanceService::class)->generateServicesLocally($document, $actor, (int) $document->version);
            $this->fail('The signing failure must abort local generation.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('synthetic signature failure', $exception->getMessage());
        }
        $this->assertDraftUnnumbered($document);
        $this->assertSame(0, $document->events()->where('event_type', 'numbered_and_frozen')->count());
        $this->assertSame(0, $document->attempts()->count());
        $this->assertSame(0, DB::table('electronic_document_outbox')->count());
    }

    public function test_storage_failure_after_number_reservation_rolls_back_and_cleans_partial_path(): void
    {
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        Sanctum::actingAs($actor);
        $document = $this->eligibleDocument();
        $this->recordGlobalAssessment($document, $actor, 'not_subject');
        $collision = 'electronic-invoices/documents/'.$document->id.'/B001-00000001.xml';
        Storage::disk('local')->makeDirectory($collision);

        $this->postJson("/api/v1/billing/electronic-documents/{$document->id}/generate-local-services", ['version' => 1])->assertServerError();
        $this->assertDraftUnnumbered($document);
        $this->assertSame([], Storage::disk('local')->files($collision));
        $this->assertSame(0, $document->attempts()->count());
        $this->assertSame(0, DB::table('electronic_document_series')->count());
    }

    private function eligibleDocument(string $type = 'boleta', bool $mixed = false): ElectronicDocument
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $total = $mixed ? '218.00' : '118.00';
        $order = Order::query()->create([
            'user_id' => $customer->id, 'status' => 'paid', 'total' => $total, 'subtotal' => $total,
            'shipping_amount' => '0.00', 'discount_total' => $mixed ? '9.00' : '0.00', 'shipping_info' => [],
            'payment_method' => 'transferencia', 'payment_status' => 'approved', 'delivery_type' => 'pickup',
            'tracking_status' => 'picked_up', 'requested_receipt_type' => $type,
            'requested_recipient_name' => 'Receptor sintético', 'requested_identity_type' => $type === 'factura' ? 'RUC' : 'DNI',
            'requested_identity_number' => $type === 'factura' ? '20111111111' : '12345678',
        ]);
        $service = CatalogService::query()->create([
            'code' => 'QA-SVC-'.Str::upper(Str::random(8)), 'normalized_code' => 'QA-SVC-'.Str::upper(Str::random(8)),
            'name' => 'Servicio sintético con acentos: diagnóstico y reparación', 'price' => '118.00',
            'currency' => 'PEN', 'unit_code' => 'ZZ', 'quantity_nature' => 'non_quantifiable', 'is_active' => true,
        ]);
        $serviceItem = OrderItem::query()->create([
            'order_id' => $order->id, 'line_type' => 'service', 'service_id' => $service->id,
            'product_name' => $service->name, 'line_name_snapshot' => $service->name, 'line_code_snapshot' => $service->code,
            'service_unit_code_snapshot' => 'ZZ', 'service_quantity_nature_snapshot' => 'non_quantifiable',
            'quantity' => 1, 'regular_price' => '118.00', 'price' => '118.00', 'subtotal' => '118.00',
        ]);
        $lines = [[
            'order_item_id' => $serviceItem->id, 'line_type' => 'service', 'name' => $service->name, 'code' => $service->code,
            'quantity' => 1, 'service_unit_code' => 'ZZ', 'service_quantity_nature' => 'non_quantifiable',
            'regular_price' => '118.00', 'unit_price' => '118.00', 'subtotal' => '118.00',
            'tax' => ['calculation_status' => 'complete', 'tax_affectation' => ['code' => '10'], 'base' => '100.00', 'tax' => '18.00'],
        ]];
        if ($mixed) {
            $productItem = OrderItem::query()->create([
                'order_id' => $order->id, 'line_type' => 'product', 'product_id' => null,
                'product_name' => 'Aceite histórico promocional', 'line_name_snapshot' => 'Aceite histórico promocional',
                'product_sku_snapshot' => 'QA-OLD-001', 'quantity' => 1, 'regular_price' => '109.00', 'price' => '100.00',
                'subtotal' => '100.00',
            ]);
            $lines[] = [
                'order_item_id' => $productItem->id, 'line_type' => 'product', 'name' => 'Aceite histórico promocional',
                'sku' => 'QA-OLD-001', 'quantity' => 1, 'regular_price' => '109.00', 'unit_price' => '100.00',
                'subtotal' => '100.00', 'promotion_id' => 44,
                'tax' => ['calculation_status' => 'complete', 'tax_affectation' => ['code' => '20'], 'base' => '100.00', 'tax' => '0.00'],
            ];
        }
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(), 'preparation_key' => (string) Str::uuid(),
            'document_type' => $type, 'status' => 'draft', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => [
                'commercial_name' => 'LubriStore QA', 'legal_name' => 'LubriStore QA S.A.C.',
                'tax_id_type' => 'RUC', 'tax_id_number' => '20123456789', 'country_code' => 'PE', 'fiscal_address' => 'Av. QA 123, Lima',
            ],
            'recipient_snapshot' => ['document_type' => $type === 'factura' ? 'RUC' : 'DNI', 'document_number' => $type === 'factura' ? '20111111111' : '12345678', 'name' => 'Cliente QA', 'identity_required' => false],
            'lines_snapshot' => ['items' => $lines],
            'amounts_snapshot' => [
                'total' => $total, 'shipping_amount' => '0.00', 'operation_type' => '0101',
                'payment_terms' => ['type' => 'cash', 'amount' => $total, 'source' => 'order_payment_status'],
                'missing_fields' => [], 'tax_profile_blockers' => [],
                'tax_profile_snapshot' => ['declaration_status' => 'declared', 'regime_code' => 'general', 'version' => 1],
                'tax_snapshot' => [
                    'status' => 'complete', 'missing_fields' => [], 'shipping' => ['gross' => '0.00', 'status' => 'complete'],
                    'rate_basis_points' => 1800,
                    'totals' => [
                        'gross_minor' => $total, 'taxable_base_minor' => '100.00',
                        'exempt_base_minor' => $mixed ? '100.00' : '0.00', 'unaffected_base_minor' => '0.00',
                        'tax_minor' => '18.00', 'igv_minor' => '18.00', 'ipm_minor' => '0.00',
                    ],
                ],
            ],
            'currency' => 'PEN', 'tax_calculation_status' => 'complete', 'version' => 1, 'prepared_at' => now(),
        ]);

        return $document;
    }

    private function eligibleProductInvoiceDocument(): ElectronicDocument
    {
        $document = $this->eligibleDocument('factura');
        $item = OrderItem::query()->where('order_id', $document->order_id)->firstOrFail();
        $item->forceFill([
            'line_type' => 'product', 'service_id' => null, 'product_id' => null,
            'product_name' => 'Producto histórico de prueba', 'line_name_snapshot' => 'Producto histórico de prueba',
            'line_code_snapshot' => 'QA-PROD-HIST', 'service_unit_code_snapshot' => null,
            'service_quantity_nature_snapshot' => null,
        ])->save();
        $lines = $document->lines_snapshot;
        $lines['items'][0] = [
            'order_item_id' => $item->id, 'line_type' => 'product', 'name' => 'Producto histórico de prueba',
            'code' => 'QA-PROD-HIST', 'sku' => 'QA-PROD-HIST', 'quantity' => 1,
            'regular_unit_price' => '118.00', 'unit_price' => '118.00', 'subtotal' => '118.00',
            'tax' => ['calculation_status' => 'complete', 'tax_affectation' => ['code' => '10'], 'base' => '100.00', 'tax' => '18.00'],
        ];
        $amounts = $document->amounts_snapshot;
        $amounts['tax_profile_snapshot'] = [
            ...$amounts['tax_profile_snapshot'],
            'profile_context' => 'synthetic_qa',
            'profile_context_label' => 'ESCENARIO SINTÉTICO QA — NO ES DECLARACIÓN TRIBUTARIA REAL',
        ];
        $document->forceFill(['lines_snapshot' => $lines, 'amounts_snapshot' => $amounts])->save();

        return $document->fresh();
    }

    private function recordGlobalAssessment(ElectronicDocument $document, User $actor, string $outcome): void
    {
        app(ElectronicDocumentSpotAssessmentService::class)->assess($document, $actor, [
            'document_version' => (int) $document->version, 'idempotency_key' => (string) Str::uuid(),
            'outcome' => $outcome, 'facts_considered' => 'Evaluación de operación sintética de QA',
            'rationale' => 'Fundamento sintético para las pruebas automáticas de elegibilidad.',
            'evidence_reference' => 'QA-SYNTHETIC',
        ]);
    }

    private function assertDraftUnnumbered(ElectronicDocument $document): void
    {
        $fresh = $document->fresh();
        $this->assertSame('draft', $fresh->status);
        $this->assertNull($fresh->series);
        $this->assertNull($fresh->document_number);
        $this->assertNull($fresh->xml_path);
        $this->assertNull($fresh->zip_path);
        $this->assertSame(0, DB::table('electronic_document_series')->count());
    }
}
