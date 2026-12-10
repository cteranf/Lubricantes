<?php

namespace Tests\Feature;

use App\Contracts\ElectronicInvoiceGateway;
use App\Http\Resources\ElectronicDocumentResource;
use App\Jobs\ProcessElectronicDocument;
use App\Jobs\ProcessElectronicReceiptSummary;
use App\Models\BusinessProfile;
use App\Models\BusinessTaxProfileControl;
use App\Models\BusinessTaxProfileVersion;
use App\Models\CatalogService;
use App\Models\ElectronicDocument;
use App\Models\ElectronicDocumentAttempt;
use App\Models\ElectronicDocumentOutbox;
use App\Models\ElectronicInvoiceSetting;
use App\Models\ElectronicReceiptSummary;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\DirectSunatGateway;
use App\Services\ElectronicDocumentEmissionService;
use App\Services\ElectronicDocumentJobOutboxPublisher;
use App\Services\ElectronicDocumentRecoveryService;
use App\Services\ElectronicInvoiceEligibility;
use App\Services\ElectronicReceiptSummaryService;
use App\Services\MoneyService;
use App\Services\SunatSchemaBundle;
use App\Services\SunatUblInvoiceBuilder;
use App\Services\SunatXmlSignatureService;
use App\Services\SyntheticTaxProfileContext;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\SyntheticCertificate;
use Tests\TestCase;

class ElectronicInvoicingFoundationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['electronic_invoicing.enabled' => true]);
    }

    public function test_billing_navigation_lists_every_document_and_only_unprepared_or_editable_requests_without_side_effects(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'name' => 'Cliente Navegación QA']);
        $order = $this->order($customer, '118.00');
        $unprepared = $this->order($customer, '50.00');
        $other = $this->order($customer, '30.00');
        $make = function (Order $target, string $status, ?string $series, ?int $number): ElectronicDocument {
            return ElectronicDocument::query()->create([
                'order_id' => $target->id, 'draft_reference' => (string) Str::uuid(),
                'preparation_key' => (string) Str::uuid(), 'document_type' => 'boleta', 'status' => $status,
                'environment' => 'testing', 'connection_type' => 'direct_sunat',
                'seller_snapshot' => [], 'recipient_snapshot' => ['name' => 'Receptor histórico QA'],
                'lines_snapshot' => [], 'amounts_snapshot' => ['total' => $target->total],
                'currency' => 'PEN', 'version' => 1, 'prepared_at' => now(),
                'series' => $series, 'document_number' => $number,
            ]);
        };
        $draft = $make($order, 'draft', null, null);
        $numbered = $make($order, 'ready_for_summary', 'B001', 1);
        $numbered->forceFill(['confirmed_at' => now()->addDays(2)])->save();
        $make($other, 'ready_for_summary', 'B001', 2);
        $billing = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/billing/electronic-documents')->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'treasury', 'is_active' => true]));
        $this->getJson('/api/v1/billing/electronic-documents')->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'billing', 'is_active' => false]));
        $this->getJson('/api/v1/billing/electronic-documents')->assertForbidden();
        Sanctum::actingAs($billing);
        config(['electronic_invoicing.enabled' => false]);
        $listed = $this->getJson('/api/v1/billing/electronic-documents?per_page=2')->assertOk()
            ->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 2);
        $this->assertCount(2, $listed->json('data'));
        $this->getJson('/api/v1/billing/electronic-documents?search=B001-00000001')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $numbered->id)
            ->assertJsonPath('data.0.total', '118.00');
        $this->getJson('/api/v1/billing/electronic-documents?status=draft')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $draft->id);
        $this->getJson('/api/v1/billing/electronic-documents?search=Cliente%20Navegaci%C3%B3n&document_type=boleta&environment=testing&context=unspecified')->assertOk()
            ->assertJsonPath('meta.total', 3);
        $this->getJson('/api/v1/billing/electronic-documents?date_from=2099-01-01')->assertOk()
            ->assertJsonPath('meta.total', 0);
        $generatedDate = now()->addDays(2)->toDateString();
        $this->getJson('/api/v1/billing/electronic-documents?date_from='.$generatedDate.'&date_to='.$generatedDate)->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $numbered->id);
        $pending = $this->getJson('/api/v1/billing/orders')->assertOk()->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing([$order->id, $unprepared->id], array_column($pending->json('data'), 'id'));
        $this->assertDatabaseCount('electronic_documents', 3);
        $this->assertDatabaseCount('electronic_document_attempts', 0);
        $this->assertDatabaseCount('electronic_receipt_summaries', 0);
    }

    public function test_billing_user_prepares_idempotent_historical_draft_and_can_correct_it_with_version_control(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        Sanctum::actingAs($admin);
        BusinessProfile::create([
            'singleton_key' => 'primary', 'commercial_name' => 'LubriStore QA', 'legal_name' => 'LubriStore QA SAC',
            'tax_id_type' => 'RUC', 'tax_id_number' => '20123456789', 'country_code' => 'PE',
            'fiscal_address' => 'Dirección fiscal sintética', 'boleta_enabled' => true,
        ]);
        $customer = User::factory()->create(['role' => 'customer']);
        $order = $this->order($customer, '600.00');
        OrderItem::create(['order_id' => $order->id, 'product_id' => null, 'product_name' => 'Aceite histórico', 'quantity' => 2, 'regular_price' => '310.00', 'price' => '300.00', 'subtotal' => '600.00']);

        $billing = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        Sanctum::actingAs($billing);
        $key = (string) Str::uuid();
        $response = $this->postJson('/api/v1/billing/orders/'.$order->id.'/electronic-documents', ['preparation_key' => $key])
            ->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.status_label', 'Borrador; no emitido')
            ->assertJsonPath('data.lines.items.0.name', 'Aceite histórico')->assertJsonPath('data.lines.items.0.unit_price', '300.00')
            ->assertJsonPath('data.amounts.total', '600.00')->assertJsonPath('data.tax_calculation_status', 'pending_configuration')
            ->assertJsonPath('data.readiness.status', 'draft')->assertJsonPath('data.readiness.version', 1)
            ->assertJsonPath('data.readiness.ready', false);
        $id = $response->json('data.id');
        $this->assertContains('signing_certificate_missing_or_expired', $response->json('data.readiness.blocking_reasons'));
        $this->assertContains('tax_profile_snapshot_missing_legacy', $response->json('data.readiness.blocking_reasons'));
        $this->assertSame('0101', $response->json('data.amounts.operation_type'));
        $this->assertSame('unsupported', $response->json('data.amounts.payment_terms.type'));
        $this->assertContains('payment_form_unsupported', app(ElectronicInvoiceEligibility::class)->reasons(ElectronicDocument::query()->findOrFail($id), $order));
        $this->postJson('/api/v1/billing/electronic-documents/'.$id.'/issue', ['version' => 1])->assertStatus(409)
            ->assertJsonPath('code', 'tax_profile_document_blocked')
            ->assertJsonPath('blocking_reasons.0', 'tax_profile_snapshot_missing_legacy');
        $this->assertDatabaseCount('electronic_document_attempts', 0);
        $this->postJson('/api/v1/billing/orders/'.$order->id.'/electronic-documents', ['preparation_key' => $key])
            ->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertSame(1, ElectronicDocument::where('order_id', $order->id)->count());
        $this->postJson('/api/v1/billing/orders/'.$order->id.'/electronic-documents', ['preparation_key' => (string) Str::uuid()])->assertCreated();
        $this->assertSame(2, ElectronicDocument::where('order_id', $order->id)->count());
        $this->assertSame('600.00', $order->fresh()->total);

        $corrected = $this->putJson('/api/v1/billing/electronic-documents/'.$id, [
            'version' => 1,
            'recipient' => ['name' => 'Corrección de prueba'],
        ])->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.recipient.name', 'Corrección de prueba')
            ->assertJsonPath('data.readiness.status', 'draft')->assertJsonPath('data.readiness.version', 2)
            ->assertJsonPath('data.readiness.ready', false)
            ->assertJsonPath('data.history.1.event_type', 'updated')->assertJsonPath('data.history.1.actor_name', $billing->name);
        $this->assertContains('signing_certificate_missing_or_expired', $corrected->json('data.readiness.blocking_reasons'));
        $consulted = $this->getJson('/api/v1/billing/electronic-documents/'.$id)->assertOk();
        $this->assertSame($corrected->json('data.readiness'), $consulted->json('data.readiness'));
        $this->putJson('/api/v1/billing/electronic-documents/'.$id, ['version' => 1, 'recipient' => ['name' => 'Obsoleto']])->assertStatus(409);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'total' => '600.00']);
        $this->assertDatabaseHas('order_items', ['order_id' => $order->id, 'price' => '300.00']);
    }

    public function test_preparing_and_correcting_named_boleta_without_identity_does_not_mark_tax_or_identity_incomplete(): void
    {
        BusinessProfile::create([
            'singleton_key' => 'primary', 'commercial_name' => 'LubriStore QA', 'legal_name' => 'LubriStore QA SAC',
            'tax_id_type' => 'RUC', 'tax_id_number' => '20123456789', 'country_code' => 'PE',
            'fiscal_address' => 'Dirección fiscal sintética', 'boleta_enabled' => true,
        ]);
        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $lineTax = [
            'calculation_status' => 'complete', 'tax_affectation' => ['code' => '10'],
            'base' => '100.00', 'tax' => '18.00', 'missing_fields' => [],
        ];
        $order->forceFill([
            'status' => 'paid', 'payment_status' => 'approved', 'requested_receipt_type' => 'boleta',
            'requested_identity_type' => null, 'requested_identity_number' => null,
            'requested_identity_required' => false, 'requested_recipient_name' => 'Comprador sin identificación',
            'tax_calculation_status' => 'complete', 'tax_calculation_version' => 'peruvian-inclusive-tax-v1',
            'tax_snapshot' => [
                'status' => 'complete', 'missing_fields' => [], 'lines' => [$lineTax],
                'shipping' => ['status' => 'complete', 'gross' => '0.00'],
                'totals' => ['gross_minor' => '118.00', 'taxable_base_minor' => '100.00', 'exempt_base_minor' => '0.00', 'unaffected_base_minor' => '0.00', 'tax_minor' => '18.00'],
            ],
        ])->save();
        OrderItem::create([
            'order_id' => $order->id, 'product_id' => null, 'product_name' => 'Producto histórico QA',
            'quantity' => 1, 'regular_price' => '118.00', 'price' => '118.00', 'subtotal' => '118.00',
            'tax_snapshot' => $lineTax,
        ]);
        Sanctum::actingAs(User::factory()->create(['role' => 'billing', 'is_active' => true]));

        $prepared = $this->postJson('/api/v1/billing/orders/'.$order->id.'/electronic-documents', [
            'preparation_key' => (string) Str::uuid(),
        ])->assertCreated()
            ->assertJsonPath('data.recipient.name', 'Comprador sin identificación')
            ->assertJsonPath('data.recipient.document_type', null)
            ->assertJsonPath('data.recipient.document_number', null)
            ->assertJsonPath('data.amounts.missing_fields', []);
        $id = $prepared->json('data.id');
        $this->assertContains('tax_profile_snapshot_missing_legacy', $prepared->json('data.readiness.blocking_reasons'));
        $this->assertNotContains('tax_snapshot_incomplete', $prepared->json('data.readiness.blocking_reasons'));
        $this->assertNotContains('receipt_recipient_identity_required', $prepared->json('data.readiness.blocking_reasons'));

        $corrected = $this->putJson('/api/v1/billing/electronic-documents/'.$id, [
            'version' => 1, 'recipient' => ['name' => 'Nombre conservado al corregir'],
        ])->assertOk()
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.recipient.name', 'Nombre conservado al corregir')
            ->assertJsonPath('data.amounts.missing_fields', []);
        $this->assertContains('tax_profile_snapshot_missing_legacy', $corrected->json('data.readiness.blocking_reasons'));
        $this->assertNotContains('tax_snapshot_incomplete', $corrected->json('data.readiness.blocking_reasons'));
        $this->assertSame('118.00', $order->fresh()->total);
        $this->assertDatabaseCount('electronic_document_attempts', 0);
    }

    public function test_a_second_draft_for_the_same_order_cannot_be_confirmed_after_an_attempt_exists(): void
    {
        $billing = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $issuedDocument = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(),
            'preparation_key' => (string) Str::uuid(), 'document_type' => 'boleta', 'status' => 'queued',
            'environment' => 'testing', 'connection_type' => 'direct_sunat', 'seller_snapshot' => [],
            'recipient_snapshot' => [], 'lines_snapshot' => [], 'amounts_snapshot' => ['total' => '118.00'],
            'currency' => 'PEN', 'tax_calculation_status' => 'complete', 'version' => 2, 'prepared_at' => now(),
        ]);
        ElectronicDocumentAttempt::query()->create([
            'electronic_document_id' => $issuedDocument->id, 'initiated_by' => $billing->id, 'attempt_number' => 1,
            'connection_type' => 'direct_sunat', 'environment' => 'testing', 'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => str_repeat('b', 64), 'request_snapshot' => ['type' => 'boleta'],
            'status' => 'queued', 'started_at' => now(),
        ]);
        $secondDraft = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(),
            'preparation_key' => (string) Str::uuid(), 'document_type' => 'factura', 'status' => 'draft',
            'environment' => 'testing', 'connection_type' => 'direct_sunat', 'seller_snapshot' => [],
            'recipient_snapshot' => [], 'lines_snapshot' => [], 'amounts_snapshot' => ['total' => '118.00'],
            'currency' => 'PEN', 'tax_calculation_status' => 'complete', 'version' => 1, 'prepared_at' => now(),
        ]);
        Sanctum::actingAs($billing);

        $this->postJson('/api/v1/billing/electronic-documents/'.$secondDraft->id.'/issue', ['version' => 1])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Ya existe otro documento electrónico con un intento para esta venta. No se puede emitir un segundo comprobante.');

        $this->assertDatabaseHas('electronic_documents', ['id' => $secondDraft->id, 'status' => 'draft', 'series' => null, 'document_number' => null]);
        $this->assertDatabaseCount('electronic_document_attempts', 1);
        $this->assertDatabaseCount('electronic_document_outbox', 0);
        $this->assertDatabaseCount('electronic_document_series', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_commercial_enablement_is_read_only_on_business_profile_and_disabled_module_blocks_preparation(): void
    {
        config(['electronic_invoicing.enabled' => false]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/business-profile')->assertOk()->assertJsonPath('data.electronic_invoicing.enabled', false)->assertJsonPath('data.electronic_invoicing.editable_here', false);
        $this->putJson('/api/v1/admin/business-profile', ['electronic_invoicing_enabled' => true])->assertUnprocessable()->assertJsonValidationErrors('request');
        $order = $this->order(User::factory()->create(['role' => 'customer']), '25.00');
        config(['electronic_invoicing.enabled' => true]);
        Sanctum::actingAs(User::factory()->create(['role' => 'billing', 'is_active' => true]));
        $id = $this->postJson('/api/v1/billing/orders/'.$order->id.'/electronic-documents', ['preparation_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
        config(['electronic_invoicing.enabled' => false]);
        $this->getJson('/api/v1/billing/electronic-documents/'.$id)->assertOk()->assertJsonPath('data.id', $id);
        $this->putJson('/api/v1/billing/electronic-documents/'.$id, ['version' => 1, 'recipient' => ['name' => 'No debe guardarse']])->assertStatus(409);
        $this->postJson('/api/v1/billing/orders/'.$order->id.'/electronic-documents', ['preparation_key' => (string) Str::uuid()])->assertStatus(409);
        $this->postJson('/api/v1/billing/electronic-documents/'.$id.'/issue')->assertStatus(409);
        $this->postJson('/api/v1/billing/electronic-documents/'.$id.'/query', [])->assertStatus(409)
            ->assertJsonPath('message', 'La facturación electrónica no está habilitada comercialmente.');
        $this->assertDatabaseHas('electronic_documents', ['id' => $id, 'status' => 'draft', 'version' => 1]);
        $this->assertDatabaseCount('electronic_document_events', 1);
        $this->assertDatabaseCount('electronic_documents', 1);
    }

    public function test_missing_sunat_xsd_blocks_confirmation_before_series_or_attempt_creation(): void
    {
        config([
            'electronic_invoicing.enabled' => true,
            'electronic_invoicing.sunat.xsd_directory' => base_path('tests/Fixtures/OasisUBL21'),
            'electronic_invoicing.sunat.invoice_xsd' => null,
        ]);
        Storage::fake('local');
        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $order->update([
            'requested_receipt_type' => 'factura', 'requested_identity_type' => 'RUC',
            'requested_identity_number' => '20987654321', 'payment_status' => 'approved',
            // Synthetic eligible-profile fixture keeps this regression focused on the missing XSD gate.
            'tax_profile_snapshot' => [
                'declaration_status' => 'declared', 'eligibility_status' => 'reviewed_eligible',
                'version' => 1, 'regime_code' => 'general', 'timezone' => config('app.timezone'),
            ],
        ]);
        $path = 'electronic-invoices/testing/synthetic-cert.p12';
        Storage::disk('local')->put($path, 'synthetic');
        ElectronicInvoiceSetting::query()->create([
            'singleton_key' => 'primary', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'certificate_path' => $path, 'certificate_expires_at' => now()->addDay(),
        ]);
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(), 'preparation_key' => (string) Str::uuid(),
            'document_type' => 'factura', 'status' => 'draft', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => ['commercial_name' => 'LubriStore QA', 'tax_id_number' => '20123456789', 'legal_name' => 'Emisor QA', 'country_code' => 'PE', 'fiscal_address' => 'Dirección QA'],
            'recipient_snapshot' => ['document_type' => 'RUC', 'document_number' => '20987654321', 'name' => 'Receptor QA'],
            'lines_snapshot' => ['items' => [[
                'name' => 'Producto QA', 'quantity' => 1, 'unit_price' => '118.00', 'subtotal' => '118.00',
                'tax' => ['calculation_status' => 'complete', 'tax_affectation' => ['code' => '10'], 'base' => '100.00', 'tax' => '18.00'],
            ]]],
            'amounts_snapshot' => ['total' => '118.00', 'operation_type' => '0101', 'payment_terms' => ['type' => 'cash', 'amount' => '118.00', 'source' => 'order_payment_status'], 'missing_fields' => [],
                'tax_profile_snapshot' => $order->tax_profile_snapshot, 'tax_profile_blockers' => [], 'tax_snapshot' => [
                    'status' => 'complete', 'missing_fields' => [], 'totals' => ['taxable_base_minor' => '100.00', 'exempt_base_minor' => '0.00', 'unaffected_base_minor' => '0.00', 'tax_minor' => '18.00'],
                ]],
            'currency' => 'PEN', 'tax_calculation_status' => 'complete', 'version' => 1, 'prepared_at' => now(),
        ]);
        Sanctum::actingAs(User::factory()->create(['role' => 'billing', 'is_active' => true]));

        $this->postJson('/api/v1/billing/electronic-documents/'.$document->id.'/issue', ['version' => 1])
            ->assertStatus(409)->assertJsonPath('message', 'Falta el esquema oficial UBL 2.1 completo o una dependencia local válida. No se asignó numeración.');
        $this->assertDatabaseHas('electronic_documents', ['id' => $document->id, 'status' => 'draft', 'series' => null, 'document_number' => null]);
        $this->assertDatabaseCount('electronic_document_attempts', 0);
        $this->assertDatabaseCount('electronic_document_series', 0);
        $this->assertDatabaseCount('electronic_document_outbox', 0);
    }

    public function test_signed_invoice_and_zip_pass_through_real_gateway_with_mocked_sunat_transport(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('The PHP ZIP extension is required for the synthetic gateway test.');
        }

        config([
            'electronic_invoicing.sunat.xsd_directory' => resource_path('sunat/xsd'),
            'electronic_invoicing.sunat.invoice_xsd' => resource_path('sunat/xsd/Archivos XSD/2.1/maindoc/UBL-Invoice-2.1.xsd'),
            'electronic_invoicing.sunat.testing_endpoint' => 'https://e-beta.sunat.gob.pe/ol-ti-itcpfegem-beta/billService',
        ]);
        Storage::fake('local');

        $syntheticCertificate = SyntheticCertificate::issue(['commonName' => '20123456789'], 'synthetic-pass');
        config(['electronic_invoicing.openssl_config' => $syntheticCertificate['openssl_config']]);
        $pkcs12 = $syntheticCertificate['pkcs12'];
        $certificatePem = $syntheticCertificate['certificate_pem'];
        Storage::disk('local')->put('electronic-invoices/testing/gateway-synthetic.p12', $pkcs12);
        ElectronicInvoiceSetting::query()->create([
            'singleton_key' => 'primary', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'certificate_path' => 'electronic-invoices/testing/gateway-synthetic.p12',
            'certificate_password_encrypted' => 'synthetic-pass', 'certificate_expires_at' => now()->addDay(),
        ]);

        $document = new ElectronicDocument([
            'document_type' => 'factura', 'status' => 'queued', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'series' => 'F009', 'document_number' => 17, 'confirmed_at' => now(), 'currency' => 'PEN',
            'seller_snapshot' => ['commercial_name' => 'LubriStore QA', 'tax_id_number' => '20123456789', 'legal_name' => 'LubriStore QA SAC', 'fiscal_address' => 'Dirección fiscal sintética', 'country_code' => 'PE'],
            'recipient_snapshot' => ['document_type' => 'RUC', 'document_number' => '20987654321', 'name' => 'Receptor QA'],
            'lines_snapshot' => ['items' => [[
                'name' => 'Aceite sintético QA', 'quantity' => 1, 'unit_price' => '118.00', 'subtotal' => '118.00',
                'tax' => ['tax_affectation' => ['code' => '10'], 'base' => '100.00', 'tax' => '18.00'],
            ]]],
            'amounts_snapshot' => [
                'total' => '118.00', 'operation_type' => '0101',
                'payment_terms' => ['type' => 'cash', 'amount' => '118.00', 'source' => 'order_payment_status'],
                'tax_snapshot' => ['totals' => [
                    'taxable_base_minor' => '100.00', 'exempt_base_minor' => '0.00',
                    'unaffected_base_minor' => '0.00', 'tax_minor' => '18.00', 'rate_basis_points' => 1800,
                ]],
            ],
        ]);
        $document->id = 789;
        $attempt = new ElectronicDocumentAttempt(['environment' => 'testing', 'connection_type' => 'direct_sunat']);

        $cdrPath = tempnam(sys_get_temp_dir(), 'synthetic-cdr-');
        $this->assertNotFalse($cdrPath);
        $cdrZip = new \ZipArchive;
        $this->assertTrue($cdrZip->open($cdrPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $this->assertTrue($cdrZip->addFromString('R-20123456789-F009-00000017.xml', '<ApplicationResponse><ResponseCode>0</ResponseCode><Description>CDR sintética aceptada</Description></ApplicationResponse>'));
        $this->assertTrue($cdrZip->close());
        $cdrBytes = file_get_contents($cdrPath);
        $this->assertIsString($cdrBytes);
        $soap = '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><sendBillResponse xmlns="urn:test"><document>'.base64_encode($cdrBytes).'</document></sendBillResponse></soap:Body></soap:Envelope>';
        $history = [];
        $faultResponse = file_get_contents(base_path('tests/Fixtures/Sunat/beta-client-0160-fault.xml'));
        $this->assertIsString($faultResponse);
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'text/xml'], $soap),
            new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $faultResponse),
            new Response(200, ['Content-Type' => 'text/xml'], str_repeat('x', 10 * 1024 * 1024 + 4096)),
        ]));
        $stack->push(Middleware::history($history));
        $gateway = new DirectSunatGateway(new SunatUblInvoiceBuilder(new MoneyService), new SunatXmlSignatureService, new SunatSchemaBundle, new Client(['handler' => $stack]));
        $tmpZipPath = null;

        try {
            $result = $gateway->send($document, $attempt);

            $this->assertSame('accepted', $result['status']);
            $this->assertSame('0', $result['response_code']);
            $this->assertSame('electronic-invoices/documents/789/20123456789-01-F009-00000017.xml', $result['xml_path']);
            $this->assertSame('electronic-invoices/documents/789/20123456789-01-F009-00000017.zip', $result['zip_path']);
            $this->assertSame('electronic-invoices/documents/789/20123456789-01-F009-00000017-response.xml', $result['response_path']);
            $this->assertCount(1, $history);
            $this->assertSame('https://e-beta.sunat.gob.pe/ol-ti-itcpfegem-beta/billService', (string) $history[0]['request']->getUri());
            $this->assertSame('text/xml; charset=utf-8', $history[0]['request']->getHeaderLine('Content-Type'));
            $this->assertSame('urn:sendBill', $history[0]['request']->getHeaderLine('SOAPAction'));
            $soapRequest = new \DOMDocument;
            $this->assertTrue($soapRequest->loadXML((string) $history[0]['request']->getBody(), LIBXML_NONET));
            $requestXPath = new \DOMXPath($soapRequest);
            $requestXPath->registerNamespace('soap', 'http://schemas.xmlsoap.org/soap/envelope/');
            $this->assertSame('20123456789MODDATOS', $requestXPath->evaluate('string(//*[local-name()="Username"])'));
            $this->assertSame('MODDATOS', $requestXPath->evaluate('string(//*[local-name()="Password"])'));
            $this->assertSame('20123456789-01-F009-00000017.ZIP', $requestXPath->evaluate('string(//*[local-name()="fileName"])'));
            $sentZipBytes = base64_decode($requestXPath->evaluate('string(//*[local-name()="contentFile"])'), true);
            $this->assertIsString($sentZipBytes);
            $this->assertSame(hash('sha256', $sentZipBytes), hash_file('sha256', Storage::disk('local')->path($result['zip_path'])));
            $this->assertSame(hash('sha256', $sentZipBytes), hash('sha256', Storage::disk('local')->get($result['zip_path'])));
            $manifestPath = 'electronic-invoices/documents/789/20123456789-01-F009-00000017-transmission-evidence.json';
            $requestEvidencePath = 'electronic-invoices/documents/789/20123456789-01-F009-00000017-request-sanitized.xml';
            $manifest = json_decode(Storage::disk('local')->get($manifestPath), true, flags: JSON_THROW_ON_ERROR);
            $sanitizedSoap = Storage::disk('local')->get($requestEvidencePath);
            $this->assertSame('sendBill', $manifest['operation']);
            $this->assertSame('https://e-beta.sunat.gob.pe/ol-ti-itcpfegem-beta/billService', $manifest['endpoint']);
            $this->assertSame('urn:sendBill', $manifest['headers']['SOAPAction']);
            $this->assertSame('POST', $manifest['transmitted_request']['method']);
            $this->assertSame('https://e-beta.sunat.gob.pe/ol-ti-itcpfegem-beta/billService', $manifest['transmitted_request']['endpoint']);
            $this->assertSame('text/xml; charset=utf-8', $manifest['transmitted_request']['headers']['Content-Type']);
            $this->assertSame('urn:sendBill', $manifest['transmitted_request']['headers']['SOAPAction']);
            $this->assertSame(strlen((string) $history[0]['request']->getBody()), $manifest['transmitted_request']['body_bytes']);
            $this->assertSame(hash('sha256', $sentZipBytes), $manifest['request']['content_file_decoded_sha256']);
            $this->assertSame(hash('sha256', $sentZipBytes), $manifest['request']['zip_sha256']);
            $this->assertSame(hash('sha256', Storage::disk('local')->get($result['xml_path'])), $manifest['request']['xml_sha256']);
            $this->assertTrue($manifest['response_received']);
            $this->assertSame(200, $manifest['response']['http_status']);
            $this->assertSame(hash('sha256', Storage::disk('local')->get($result['response_path'])), $manifest['response']['sha256']);
            $this->assertStringContainsString('[REDACTED]', $sanitizedSoap);
            $this->assertStringNotContainsString('20123456789MODDATOS', $sanitizedSoap);
            $this->assertStringNotContainsString('MODDATOS</wsse:Password>', $sanitizedSoap);

            $tmpZipPath = tempnam(sys_get_temp_dir(), 'sent-invoice-');
            $this->assertNotFalse($tmpZipPath);
            $this->assertNotFalse(file_put_contents($tmpZipPath, $sentZipBytes));
            $archive = new \ZipArchive;
            $this->assertTrue($archive->open($tmpZipPath));
            $this->assertSame(2, $archive->numFiles);
            $this->assertNotFalse($archive->locateName('dummy/'));
            $xmlName = '20123456789-01-F009-00000017.xml';
            $this->assertNotFalse($archive->locateName($xmlName));
            $zippedXml = $archive->getFromName($xmlName);
            $archive->close();
            $this->assertIsString($zippedXml);
            $this->assertSame($zippedXml, Storage::disk('local')->get($result['xml_path']));
            $this->assertSame(hash('sha256', $zippedXml), hash_file('sha256', Storage::disk('local')->path($result['xml_path'])));
            $this->assertStringContainsString('F009-00000017', $zippedXml);

            $finalXml = new \DOMDocument;
            $finalXml->resolveExternals = false;
            $finalXml->substituteEntities = false;
            $this->assertTrue($finalXml->loadXML($zippedXml, LIBXML_NONET));
            $this->assertTrue((new SunatXmlSignatureService)->verifySerializedDocument($finalXml, $certificatePem));
            $this->assertTrue((new SunatSchemaBundle)->validate($finalXml));
            $xpath = new \DOMXPath($finalXml);
            $xpath->registerNamespace('inv', 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2');
            $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
            $this->assertSame('LubriStore QA', $xpath->evaluate('string(/inv:Invoice/cac:AccountingSupplierParty/cac:Party/cac:PartyName/cbc:Name)'));
            $this->assertSame('20123456789', $xpath->evaluate('string(/inv:Invoice/cac:AccountingSupplierParty/cac:Party/cac:PartyIdentification/cbc:ID)'));
            $this->assertSame('20987654321', $xpath->evaluate('string(/inv:Invoice/cac:AccountingCustomerParty/cac:Party/cac:PartyIdentification/cbc:ID)'));
            $this->assertSame('118.00', $xpath->evaluate('string(/inv:Invoice/cac:LegalMonetaryTotal/cbc:PayableAmount)'));
            Storage::disk('local')->assertExists($result['cdr_path']);

            $faultDocument = clone $document;
            $faultDocument->id = 790;
            $faultAttempt = new ElectronicDocumentAttempt(['environment' => 'testing', 'connection_type' => 'direct_sunat']);
            $faultResult = $gateway->send($faultDocument, $faultAttempt);
            $this->assertSame('sunat_exception', $faultResult['status']);
            $this->assertSame('0160', $faultResult['response_code']);
            $this->assertStringContainsString('Client.0160', $faultResult['message']);
            $this->assertStringNotContainsString('details sanitized for tests', $faultResult['message']);
            $this->assertSame('electronic-invoices/documents/790/20123456789-01-F009-00000017-response.xml', $faultResult['response_path']);
            Storage::disk('local')->assertExists($faultResult['response_path']);
            $faultManifest = json_decode(Storage::disk('local')->get('electronic-invoices/documents/790/20123456789-01-F009-00000017-transmission-evidence.json'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('soap_fault', $faultManifest['result']['classification']);
            $this->assertSame('0160', $faultManifest['result']['response_code']);

            $largeResponseDocument = clone $document;
            $largeResponseDocument->id = 791;
            $largeResponseResult = $gateway->send($largeResponseDocument, new ElectronicDocumentAttempt(['environment' => 'testing', 'connection_type' => 'direct_sunat']));
            $this->assertSame('uncertain', $largeResponseResult['status']);
            $this->assertSame('response_too_large', $largeResponseResult['response_code']);
            $this->assertSame('electronic-invoices/documents/791/20123456789-01-F009-00000017-response.truncated.bin', $largeResponseResult['response_path']);
            $this->assertLessThanOrEqual(10 * 1024 * 1024, Storage::disk('local')->size($largeResponseResult['response_path']));
            $largeManifest = json_decode(Storage::disk('local')->get('electronic-invoices/documents/791/20123456789-01-F009-00000017-transmission-evidence.json'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertTrue($largeManifest['response']['truncated']);
            $this->assertSame(10 * 1024 * 1024, $largeManifest['response']['captured_bytes']);
            $this->assertSame(10 * 1024 * 1024 + 4096, $largeManifest['response']['total_bytes']);
            $this->assertSame('response_too_large', $largeManifest['result']['classification']);
            $this->assertCount(3, $history);
        } finally {
            if (is_file($cdrPath)) {
                unlink($cdrPath);
            }
            if (is_string($tmpZipPath) && is_file($tmpZipPath)) {
                unlink($tmpZipPath);
            }
        }
    }

    public function test_beta_cdr_query_is_controlled_without_calling_the_unsupported_operation(): void
    {
        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(), 'preparation_key' => (string) Str::uuid(),
            'document_type' => 'factura', 'status' => 'uncertain', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => ['tax_id_number' => 'synthetic'], 'recipient_snapshot' => [], 'lines_snapshot' => [], 'amounts_snapshot' => ['total' => '118.00'],
            'currency' => 'PEN', 'tax_calculation_status' => 'complete', 'version' => 1, 'prepared_at' => now(),
            'series' => 'F001', 'document_number' => 1,
        ]);
        $attempt = ElectronicDocumentAttempt::query()->create([
            'electronic_document_id' => $document->id, 'attempt_number' => 1, 'connection_type' => 'direct_sunat',
            'environment' => 'testing', 'idempotency_key' => (string) Str::uuid(), 'payload_hash' => str_repeat('a', 64),
            'request_snapshot' => [], 'status' => 'uncertain', 'started_at' => now(),
        ]);
        $history = [];
        $stack = HandlerStack::create(new MockHandler([]));
        $stack->push(Middleware::history($history));
        $gateway = new DirectSunatGateway(new SunatUblInvoiceBuilder(new MoneyService), new SunatXmlSignatureService, new SunatSchemaBundle, new Client(['handler' => $stack]));

        $result = $gateway->query($attempt);

        $this->assertSame('uncertain', $result['status']);
        $this->assertSame('beta_query_not_supported', $result['response_code']);
        $this->assertCount(0, $history);
        $this->assertSame('F001', $document->fresh()->series);
        $this->assertSame(1, (int) $document->fresh()->document_number);
    }

    public function test_beta_query_endpoint_does_not_record_a_fake_status_query(): void
    {
        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(), 'preparation_key' => (string) Str::uuid(),
            'document_type' => 'factura', 'status' => 'uncertain', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => [], 'recipient_snapshot' => [], 'lines_snapshot' => [], 'amounts_snapshot' => ['total' => '118.00'],
            'currency' => 'PEN', 'tax_calculation_status' => 'pending_definition', 'version' => 2, 'prepared_at' => now(),
            'series' => 'F001', 'document_number' => 95,
        ]);
        ElectronicDocumentAttempt::query()->create([
            'electronic_document_id' => $document->id, 'attempt_number' => 1, 'connection_type' => 'direct_sunat',
            'environment' => 'testing', 'idempotency_key' => (string) Str::uuid(), 'payload_hash' => str_repeat('c', 64),
            'request_snapshot' => [], 'status' => 'uncertain', 'started_at' => now(),
        ]);
        Sanctum::actingAs(User::factory()->create(['role' => 'billing', 'is_active' => true]));

        $this->postJson('/api/v1/billing/electronic-documents/'.$document->id.'/query', [])
            ->assertStatus(409)
            ->assertJsonPath('message', 'SUNAT Beta no ofrece consulta de estado para este envío síncrono. No se registró una consulta.');

        $this->assertDatabaseCount('electronic_document_events', 0);
        $this->assertDatabaseHas('electronic_documents', ['id' => $document->id, 'status' => 'uncertain', 'document_number' => 95]);
        $this->assertDatabaseHas('electronic_document_attempts', ['electronic_document_id' => $document->id, 'status' => 'uncertain']);
    }

    public function test_sunat_soap_exception_is_persisted_without_releasing_the_confirmed_number(): void
    {
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(), 'preparation_key' => (string) Str::uuid(),
            'document_type' => 'factura', 'status' => 'queued', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => [], 'recipient_snapshot' => [], 'lines_snapshot' => [], 'amounts_snapshot' => ['total' => '118.00'],
            'currency' => 'PEN', 'tax_calculation_status' => 'complete', 'version' => 1, 'prepared_at' => now(),
            'series' => 'F001', 'document_number' => 94, 'confirmed_by' => $actor->id, 'confirmed_at' => now(),
        ]);
        $attempt = ElectronicDocumentAttempt::query()->create([
            'electronic_document_id' => $document->id, 'initiated_by' => $actor->id, 'attempt_number' => 1,
            'connection_type' => 'direct_sunat', 'environment' => 'testing', 'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => str_repeat('b', 64), 'request_snapshot' => [], 'status' => 'queued', 'started_at' => now(),
        ]);
        $gateway = \Mockery::mock(ElectronicInvoiceGateway::class);
        $gateway->shouldReceive('send')->once()->andReturn([
            'status' => 'sunat_exception', 'response_code' => '0160',
            'message' => 'SUNAT respondió con Client.0160 (XML vacío o error de tamaño). Se conserva la numeración; revise el ZIP y el XML antes de cualquier reintento.',
        ]);

        (new ProcessElectronicDocument($document->id, $attempt->id))->handle($gateway);

        $this->assertDatabaseHas('electronic_documents', ['id' => $document->id, 'status' => 'sunat_exception', 'result_code' => '0160', 'series' => 'F001', 'document_number' => 94]);
        $this->assertDatabaseHas('electronic_document_attempts', ['id' => $attempt->id, 'status' => 'sunat_exception', 'response_code' => '0160']);
        $this->assertDatabaseCount('electronic_document_attempts', 1);
        $resource = (new ElectronicDocumentResource($document->fresh()))->resolve();
        $this->assertSame('sunat_exception', $resource['status']);
        $this->assertSame('Excepción SOAP de SUNAT; numeración conservada', $resource['status_label']);
    }

    public function test_synthetic_profile_is_copied_to_document_and_blocks_external_issue_query_and_queued_job(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'staging');
        config(['electronic_invoicing.enabled' => true, 'electronic_invoicing.local_only' => false]);
        Storage::fake('local');
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $order = $this->order($customer, '118.00');
        $snapshot = [
            'schema_version' => 1, 'declaration_status' => 'declared', 'eligibility_status' => 'pending_review',
            'version_id' => 88, 'version' => 1, 'action' => 'declared', 'regime_code' => 'rmt',
            'profile_context' => 'synthetic_qa',
            'profile_context_label' => 'ESCENARIO SINTÉTICO QA — NO ES DECLARACIÓN TRIBUTARIA REAL',
            'effective_from' => '2026-12-09', 'operation_date' => '2026-12-09', 'timezone' => 'America/Lima',
        ];
        $order->update(['tax_profile_snapshot' => $snapshot, 'requested_receipt_type' => 'factura']);
        $billing = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        Sanctum::actingAs($billing);

        $prepared = $this->postJson('/api/v1/billing/orders/'.$order->id.'/electronic-documents', ['preparation_key' => (string) Str::uuid()])
            ->assertCreated()
            ->assertJsonPath('data.amounts.tax_profile_snapshot.profile_context', 'synthetic_qa')
            ->assertJsonPath('data.amounts.tax_profile_snapshot.profile_context_label', $snapshot['profile_context_label']);
        $documentId = (int) $prepared->json('data.id');
        $document = ElectronicDocument::query()->findOrFail($documentId);
        $this->assertSame($snapshot, $document->amounts_snapshot['tax_profile_snapshot']);

        $this->postJson('/api/v1/billing/electronic-documents/'.$documentId.'/issue', ['version' => 1])
            ->assertStatus(409)->assertJsonPath('message', 'Los documentos con perfil synthetic_qa no pueden transportarse, consultarse ni incluirse en resúmenes externos.');
        $this->assertDatabaseHas('electronic_documents', ['id' => $documentId, 'status' => 'draft', 'series' => null, 'document_number' => null]);
        $this->assertDatabaseCount('electronic_document_attempts', 0);
        $this->assertDatabaseCount('electronic_document_outbox', 0);
        $this->assertDatabaseCount('electronic_document_series', 0);

        $queryDocument = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(), 'preparation_key' => (string) Str::uuid(),
            'document_type' => 'factura', 'status' => 'uncertain', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => ['tax_id_number' => '20123456789'], 'recipient_snapshot' => [], 'lines_snapshot' => [],
            'amounts_snapshot' => ['tax_profile_snapshot' => $snapshot], 'currency' => 'PEN', 'version' => 1, 'prepared_at' => now(),
        ]);
        ElectronicDocumentAttempt::query()->create([
            'electronic_document_id' => $queryDocument->id, 'initiated_by' => $billing->id, 'attempt_number' => 1,
            'connection_type' => 'direct_sunat', 'environment' => 'testing', 'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => str_repeat('a', 64), 'request_snapshot' => [], 'status' => 'uncertain', 'started_at' => now(),
        ]);
        $gateway = \Mockery::mock(ElectronicInvoiceGateway::class);
        $gateway->shouldNotReceive('query');
        $this->app->instance(ElectronicInvoiceGateway::class, $gateway);
        $this->postJson('/api/v1/billing/electronic-documents/'.$queryDocument->id.'/query', [])->assertStatus(409);

        $queued = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(), 'preparation_key' => (string) Str::uuid(),
            'document_type' => 'factura', 'status' => 'queued', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => ['tax_id_number' => '20123456789'], 'recipient_snapshot' => [], 'lines_snapshot' => [],
            'amounts_snapshot' => ['tax_profile_snapshot' => $snapshot], 'currency' => 'PEN', 'version' => 1, 'prepared_at' => now(),
        ]);
        $queuedAttempt = ElectronicDocumentAttempt::query()->create([
            'electronic_document_id' => $queued->id, 'initiated_by' => $billing->id, 'attempt_number' => 1,
            'connection_type' => 'direct_sunat', 'environment' => 'testing', 'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => str_repeat('b', 64), 'request_snapshot' => [], 'status' => 'queued', 'started_at' => now(),
        ]);
        ElectronicDocumentOutbox::query()->create(['electronic_document_attempt_id' => $queuedAttempt->id]);
        Queue::fake();
        $this->assertSame(0, app(ElectronicDocumentJobOutboxPublisher::class)->publishPendingForDocument($queued->id));
        $this->assertDatabaseHas('electronic_documents', ['id' => $queued->id, 'status' => 'transmission_blocked', 'result_code' => 'SYNTHETIC_QA_EXTERNAL_TRANSPORT_BLOCKED']);
        $this->assertDatabaseHas('electronic_document_attempts', ['id' => $queuedAttempt->id, 'status' => 'failed']);
        Queue::assertNothingPushed();

        $summary = new ElectronicReceiptSummary(['snapshot' => ['documents' => [[
            'amounts_snapshot' => ['tax_profile_snapshot' => $snapshot],
        ]]]]);
        $this->assertTrue(app(SyntheticTaxProfileContext::class)->summaryContainsSynthetic($summary));
        $this->expectException(HttpException::class);
        app(SyntheticTaxProfileContext::class)->assertSummaryExternalUseAllowed($summary);
    }

    public function test_synthetic_receipt_generation_requires_staging_and_local_only_even_if_local_testing_is_allowed(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'testing');
        config(['electronic_invoicing.local_only' => true]);
        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $snapshot = ['profile_context' => 'synthetic_qa'];
        $order->update(['tax_profile_snapshot' => $snapshot]);
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(), 'preparation_key' => (string) Str::uuid(),
            'document_type' => 'boleta', 'status' => 'draft', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => [], 'recipient_snapshot' => [], 'lines_snapshot' => [],
            'amounts_snapshot' => ['tax_profile_snapshot' => $snapshot], 'currency' => 'PEN', 'version' => 1, 'prepared_at' => now(),
        ]);
        try {
            app(SyntheticTaxProfileContext::class)->assertDocumentLocalGenerationAllowed($document, $order);
            $this->fail('Local-only in APP_ENV=testing must not authorize a synthetic profile.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->app->detectEnvironment(static fn (): string => 'staging');
        config(['electronic_invoicing.local_only' => false]);
        try {
            app(SyntheticTaxProfileContext::class)->assertDocumentLocalGenerationAllowed($document, $order);
            $this->fail('Staging without local-only must reject synthetic generation.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        config(['electronic_invoicing.local_only' => true]);
        app(SyntheticTaxProfileContext::class)->assertDocumentLocalGenerationAllowed($document, $order);
    }

    public function test_synthetic_document_prepares_only_a_local_simulation_summary_without_external_transport(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'staging');
        config(['electronic_invoicing.enabled' => true, 'electronic_invoicing.local_only' => true]);
        Storage::fake('local');
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $snapshot = [
            'declaration_status' => 'declared', 'eligibility_status' => 'pending_review', 'regime_code' => 'rmt',
            'profile_context' => 'synthetic_qa',
            'profile_context_label' => 'ESCENARIO SINTÉTICO QA — NO ES DECLARACIÓN TRIBUTARIA REAL',
        ];
        $order->update(['tax_profile_snapshot' => $snapshot, 'payment_status' => 'approved', 'paid_at' => now()]);
        $xmlPath = 'electronic-invoices/documents/synthetic-summary.xml';
        Storage::disk('local')->put($xmlPath, '<xml/>');
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(), 'preparation_key' => (string) Str::uuid(),
            'document_type' => 'boleta', 'status' => 'ready_for_summary', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => ['tax_id_number' => '20123456789'],
            'recipient_snapshot' => ['document_type' => 'DNI', 'document_number' => '12345678', 'name' => 'Cliente QA'],
            'lines_snapshot' => ['items' => []], 'amounts_snapshot' => [
                'total' => '118.00', 'tax_profile_snapshot' => $snapshot, 'tax_snapshot' => ['status' => 'complete', 'missing_fields' => []],
                'tax_calculation_status' => 'complete', 'missing_fields' => [],
            ],
            'currency' => 'PEN', 'version' => 2, 'series' => 'B001', 'document_number' => 1, 'xml_path' => $xmlPath, 'prepared_at' => now(),
        ]);
        ElectronicInvoiceSetting::query()->create([
            'singleton_key' => 'primary', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'certificate_path' => 'synthetic/cert.p12', 'certificate_expires_at' => now()->addDay(),
        ]);
        Storage::disk('local')->put('synthetic/cert.p12', 'synthetic-certificate-placeholder');
        $this->app->instance(SunatSchemaBundle::class, \Mockery::mock(SunatSchemaBundle::class)->shouldReceive('inspect')->andReturn(['available' => true])->getMock());
        $this->app->instance(ElectronicInvoiceEligibility::class, \Mockery::mock(ElectronicInvoiceEligibility::class)->shouldReceive('reasons')->andReturn([])->getMock());
        config(['electronic_invoicing.sunat.summary_xsd' => 'synthetic-summary.xsd']);

        Queue::fake();
        $summary = app(ElectronicReceiptSummaryService::class)->confirm([['id' => $document->id, 'version' => 2]], $actor);

        $this->assertSame('local_simulation', data_get($summary->snapshot, 'communication_mode'));
        $this->assertSame('synthetic_qa', data_get($summary->snapshot, 'synthetic_tax_profile_context'));
        $this->assertSame('synthetic_qa', data_get($summary->snapshot, 'documents.0.amounts_snapshot.tax_profile_snapshot.profile_context'));
        $this->assertNull($summary->external_ticket);
        $this->assertSame(1, DB::table('electronic_receipt_summaries')->count());
        $this->assertSame(1, DB::table('electronic_receipt_summary_attempts')->count());
        $this->assertSame(1, DB::table('electronic_receipt_summary_outbox')->count());
        $this->assertSame(1, DB::table('electronic_document_series')->where('document_type', 'daily_summary')->count());
        $this->assertSame(0, DB::table('electronic_document_series')->where('document_type', '!=', 'daily_summary')->count());
        Queue::assertPushedOn('electronic-invoices', ProcessElectronicReceiptSummary::class);
    }

    public function test_admin_configures_operational_mode_but_unsupported_issue_is_controlled_and_does_not_fake_acceptance(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/electronic-invoicing/settings')->assertOk()
            ->assertJsonPath('data.environment', 'testing')->assertJsonPath('data.connection_available', false)
            ->assertJsonPath('data.readiness.tax_rules', false)
            ->assertJsonPath('data.readiness.commercial_enabled', true)
            ->assertJsonPath('data.readiness.zip_runtime', class_exists(\ZipArchive::class))
            ->assertJsonPath('data.readiness.durable_queue', Schema::hasTable('jobs'))
            ->assertJsonPath('data.ready', false);
        $this->putJson('/api/v1/admin/electronic-invoicing/settings', [
            'connection_type' => 'provider_api', 'provider_name' => 'provider-test', 'environment' => 'testing', 'version' => 1,
        ])->assertOk()->assertJsonPath('data.connection_available', false)->assertJsonPath('data.environment', 'testing');

        $order = $this->order(User::factory()->create(['role' => 'customer']), '75.00');
        $order->update([
            'requested_receipt_type' => 'factura', 'requested_identity_type' => 'RUC',
            'requested_identity_number' => '20987654321', 'requested_recipient_name' => 'Receptor QA',
            'tax_calculation_status' => 'complete',
            'tax_calculation_version' => 'peruvian-inclusive-tax-v1',
            'tax_snapshot' => ['status' => 'complete', 'missing_fields' => [], 'totals' => ['gross_minor' => '75.00']],
        ]);
        Sanctum::actingAs(User::factory()->create(['role' => 'billing', 'is_active' => true]));
        $id = $this->postJson('/api/v1/billing/orders/'.$order->id.'/electronic-documents', ['preparation_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/billing/electronic-documents/'.$id.'/issue', ['version' => 1])->assertStatus(503)->assertJsonPath('code', 'connection_not_implemented');
        $this->assertDatabaseHas('electronic_documents', ['id' => $id, 'status' => 'draft']);
        $this->assertDatabaseCount('electronic_document_attempts', 0);
    }

    public function test_billing_draft_reads_the_order_tax_snapshot_without_recalculating_it(): void
    {
        config(['electronic_invoicing.enabled' => true]);
        BusinessProfile::create([
            'singleton_key' => 'primary', 'commercial_name' => 'LubriStore QA', 'legal_name' => 'LubriStore QA SAC',
            'tax_id_type' => 'RUC', 'tax_id_number' => '20123456789', 'country_code' => 'PE',
            'fiscal_address' => 'Dirección fiscal sintética', 'boleta_enabled' => true,
        ]);
        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $lineTax = [
            'calculation_status' => 'complete',
            'tax_affectation' => ['code' => '10', 'label' => 'Gravado: operación onerosa'],
            'quantity' => 1, 'regular_unit_gross' => '118.00', 'applied_unit_gross' => '118.00',
            'promotion_discount_gross' => '0.00', 'gross' => '118.00', 'base' => '100.00',
            'tax' => '18.00', 'igv' => '15.50', 'ipm' => '2.50', 'missing_fields' => [],
        ];
        $taxSnapshot = [
            'status' => 'complete', 'calculation_version' => 'peruvian-inclusive-tax-v1',
            'configuration_version' => 2, 'currency' => 'PEN', 'prices_include_tax' => true,
            'lines' => [$lineTax], 'shipping' => ['status' => 'complete', 'gross' => '0.00', 'base' => '0.00', 'tax' => '0.00'],
            'totals' => ['gross_minor' => '118.00', 'taxable_base_minor' => '100.00', 'igv_minor' => '15.50', 'ipm_minor' => '2.50', 'tax_minor' => '18.00'],
            'missing_fields' => [],
        ];
        $order->update(['tax_calculation_status' => 'complete', 'tax_calculation_version' => 'peruvian-inclusive-tax-v1', 'tax_snapshot' => $taxSnapshot]);
        OrderItem::create([
            'order_id' => $order->id, 'product_id' => null, 'product_name' => 'Aceite snapshot', 'quantity' => 1,
            'regular_price' => '118.00', 'price' => '118.00', 'subtotal' => '118.00', 'tax_snapshot' => $lineTax,
        ]);

        Sanctum::actingAs(User::factory()->create(['role' => 'billing', 'is_active' => true]));
        $response = $this->postJson('/api/v1/billing/orders/'.$order->id.'/electronic-documents', ['preparation_key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('data.tax_calculation_status', 'complete')
            ->assertJsonPath('data.lines.items.0.tax.base', '100.00')
            ->assertJsonPath('data.lines.items.0.tax.tax', '18.00')
            ->assertJsonPath('data.amounts.tax_snapshot.totals.igv_minor', '15.50')
            ->assertJsonPath('data.amounts.missing_fields', []);
        $this->assertSame('complete', $order->fresh()->tax_calculation_status);
        $this->assertSame('118.00', $order->fresh()->total);
        $this->assertDatabaseCount('electronic_document_attempts', 0);
        $this->assertNotEmpty($response->json('data.lines.items.0.tax'));
    }

    public function test_new_document_copies_order_profile_snapshot_and_blocks_nrus_invoice_before_numbering(): void
    {
        config(['electronic_invoicing.enabled' => true]);
        BusinessProfile::create([
            'singleton_key' => 'primary', 'commercial_name' => 'LubriStore QA', 'legal_name' => 'LubriStore QA SAC',
            'tax_id_type' => 'RUC', 'tax_id_number' => '20123456789', 'country_code' => 'PE',
            'fiscal_address' => 'Dirección fiscal sintética', 'boleta_enabled' => true,
        ]);
        $actor = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $version = BusinessTaxProfileVersion::query()->create([
            'version' => 1, 'action' => 'declared', 'regime_code' => 'nrus',
            'effective_from' => now(config('app.timezone'))->toDateString(), 'reason_code' => 'initial_declaration',
            'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('d', 64),
            'actor_id' => $actor->id, 'recorded_at' => now('UTC'),
        ]);
        BusinessTaxProfileControl::query()->whereKey(BusinessTaxProfileControl::SINGLETON_KEY)->update(['current_version' => 1]);
        $snapshot = [
            'schema_version' => 1, 'declaration_status' => 'declared', 'eligibility_status' => 'pending_review',
            'version_id' => (int) $version->id, 'version' => 1, 'action' => 'declared', 'regime_code' => 'nrus',
            'effective_from' => now(config('app.timezone'))->toDateString(), 'operation_at' => now(config('app.timezone'))->format('Y-m-d\\TH:i:s.uP'),
            'operation_date' => now(config('app.timezone'))->toDateString(), 'timezone' => config('app.timezone'),
            'resolved_at' => now('UTC')->format('Y-m-d\\TH:i:s.uP'),
        ];
        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $order->update([
            'requested_receipt_type' => 'factura', 'requested_identity_type' => 'RUC',
            'requested_identity_number' => '20987654321', 'requested_recipient_name' => 'Receptor QA',
            'business_tax_profile_version_id' => $version->id, 'tax_profile_snapshot' => $snapshot,
            'tax_profile_resolved_at' => $snapshot['resolved_at'],
        ]);
        Sanctum::actingAs(User::factory()->create(['role' => 'billing', 'is_active' => true]));

        $prepared = $this->postJson('/api/v1/billing/orders/'.$order->id.'/electronic-documents', ['preparation_key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('data.amounts.tax_profile_snapshot.regime_code', 'nrus')
            ->assertJsonPath('data.amounts.tax_profile_blockers', ['nrus_factura_not_permitted']);
        $documentId = $prepared->json('data.id');
        $this->assertSame($snapshot, ElectronicDocument::query()->findOrFail($documentId)->amounts_snapshot['tax_profile_snapshot']);
        $this->assertSame($version->id, ElectronicDocument::query()->findOrFail($documentId)->amounts_snapshot['tax_profile_version_id']);

        $order->update(['tax_profile_snapshot' => ['declaration_status' => 'unconfigured', 'eligibility_status' => 'not_assessed']]);
        $this->getJson('/api/v1/billing/electronic-documents/'.$documentId)->assertOk()
            ->assertJsonPath('data.amounts.tax_profile_snapshot.regime_code', 'nrus');
        $this->postJson('/api/v1/billing/electronic-documents/'.$documentId.'/issue', ['version' => 1])
            ->assertStatus(409)->assertJsonPath('code', 'tax_profile_document_blocked')
            ->assertJsonPath('blocking_reasons', ['nrus_factura_not_permitted']);
        $this->assertDatabaseHas('electronic_documents', ['id' => $documentId, 'status' => 'draft', 'series' => null, 'document_number' => null]);
        $this->assertSame($snapshot, ElectronicDocument::query()->findOrFail($documentId)->amounts_snapshot['tax_profile_snapshot']);
        $this->assertSame(['nrus_factura_not_permitted'], ElectronicDocument::query()->findOrFail($documentId)->amounts_snapshot['tax_profile_blockers']);
        $this->assertDatabaseCount('electronic_document_attempts', 0);
        $this->assertDatabaseCount('electronic_document_outbox', 0);
        $this->assertDatabaseCount('electronic_document_series', 0);
    }

    public function test_pending_review_is_informational_and_legacy_cached_blocker_is_ignored(): void
    {
        $eligibility = app(ElectronicInvoiceEligibility::class);
        $pendingSnapshot = [
            'declaration_status' => 'declared',
            'eligibility_status' => 'pending_review',
            'regime_code' => 'general',
            'version' => 1,
        ];

        $this->assertSame([], $eligibility->taxProfileReasons($pendingSnapshot, 'boleta'));
        $this->assertSame([], $eligibility->taxProfileReasons($pendingSnapshot, 'factura'));
        $this->assertSame(['tax_profile_snapshot_missing_legacy'], $eligibility->taxProfileReasons(null, 'boleta'));
        $this->assertSame(['business_tax_profile_unconfigured'], $eligibility->taxProfileReasons([
            'declaration_status' => 'unconfigured', 'eligibility_status' => 'not_assessed',
        ], 'boleta'));
        $this->assertSame(['business_tax_profile_withdrawn'], $eligibility->taxProfileReasons([
            'declaration_status' => 'withdrawn', 'eligibility_status' => 'not_assessed',
        ], 'boleta'));

        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $document = new ElectronicDocument([
            'order_id' => $order->id,
            'document_type' => 'boleta',
            'status' => 'draft',
            'amounts_snapshot' => [
                'tax_profile_snapshot' => $pendingSnapshot,
                'tax_profile_blockers' => ['business_tax_profile_pending_review'],
            ],
            'lines_snapshot' => ['items' => []],
        ]);
        $document->series = null;
        $document->document_number = null;

        $this->assertNotContains('business_tax_profile_pending_review', $eligibility->reasons($document, $order));
        $this->assertNotContains('tax_profile_snapshot_missing_legacy', $eligibility->reasons($document, $order));
    }

    public function test_electronic_preparation_keeps_service_snapshots_but_blocks_fiscal_generation_before_numbering(): void
    {
        config(['electronic_invoicing.enabled' => true]);
        $service = CatalogService::query()->create([
            'code' => 'EINV-SERVICE-QA', 'normalized_code' => 'EINV-SERVICE-QA', 'name' => 'Servicio sintético',
            'price' => '25.00', 'currency' => 'PEN', 'unit_code' => 'ZZ', 'quantity_nature' => 'non_quantifiable', 'is_active' => true,
        ]);
        $order = $this->order(User::factory()->create(['role' => 'customer']), '25.00');
        OrderItem::query()->create([
            'order_id' => $order->id, 'line_type' => 'service', 'service_id' => $service->id,
            'product_id' => null, 'product_name' => 'Servicio sintético', 'line_name_snapshot' => 'Servicio sintético',
            'service_unit_code_snapshot' => 'ZZ', 'service_quantity_nature_snapshot' => 'non_quantifiable',
            'quantity' => 1, 'regular_price' => '25.00', 'price' => '25.00', 'subtotal' => '25.00',
        ]);
        $order->forceFill(['requested_receipt_type' => 'boleta'])->save();
        Sanctum::actingAs(User::factory()->create(['role' => 'billing', 'is_active' => true]));
        $prepared = $this->postJson('/api/v1/billing/orders/'.$order->id.'/electronic-documents', ['preparation_key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('data.lines.items.0.service_unit_code', 'ZZ')
            ->assertJsonPath('data.lines.items.0.service_quantity_nature', 'non_quantifiable')
            ->assertJsonPath('data.readiness.ready', false);
        $this->assertContains('service_line_not_supported', $prepared->json('data.readiness.blocking_reasons'));
        $document = ElectronicDocument::query()->firstOrFail();
        Sanctum::actingAs(User::factory()->create(['role' => 'billing', 'is_active' => true]));
        $this->postJson('/api/v1/billing/electronic-documents/'.$document->id.'/issue', ['version' => 1])
            ->assertStatus(409);
        $this->assertNull($document->fresh()->series);
        $this->assertNull($document->fresh()->document_number);
        $this->assertDatabaseCount('electronic_document_attempts', 0);
        $this->assertDatabaseCount('electronic_document_outbox', 0);
        $this->assertSame('25.00', $order->fresh()->total);
    }

    public function test_document_routes_remain_separate_from_treasury_and_customers(): void
    {
        $order = $this->order(User::factory()->create(['role' => 'customer']), '10.00');
        foreach (['customer', 'treasury'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role, 'is_active' => true]));
            $this->getJson('/api/v1/billing/orders/'.$order->id)->assertForbidden();
            $this->getJson('/api/v1/admin/electronic-invoicing/settings')->assertForbidden();
        }
        Sanctum::actingAs(User::factory()->create(['role' => 'billing', 'is_active' => true]));
        $this->getJson('/api/v1/admin/electronic-invoicing/settings')->assertForbidden();
    }

    public function test_private_test_artifacts_are_downloadable_only_inside_billing_scope(): void
    {
        Storage::fake('local');
        $order = $this->order(User::factory()->create(['role' => 'customer']), '40.00');
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(),
            'preparation_key' => (string) Str::uuid(), 'document_type' => 'factura', 'status' => 'accepted',
            'environment' => 'testing', 'connection_type' => 'direct_sunat', 'seller_snapshot' => [],
            'recipient_snapshot' => [], 'lines_snapshot' => [], 'amounts_snapshot' => [], 'currency' => 'PEN',
            'tax_calculation_status' => 'complete', 'version' => 2, 'prepared_at' => now(),
            'series' => 'F009', 'document_number' => 17,
        ]);
        $path = 'electronic-invoices/documents/'.$document->id.'/signed.xml';
        Storage::disk('local')->put($path, '<Invoice>synthetic</Invoice>');
        $document->update(['xml_path' => $path]);

        Sanctum::actingAs(User::factory()->create(['role' => 'billing', 'is_active' => true]));
        $detail = $this->getJson('/api/v1/billing/electronic-documents/'.$document->id)
            ->assertOk()->assertJsonPath('data.files.xml', true);
        $this->assertArrayNotHasKey('xml_path', $detail->json('data'));
        $this->get('/api/v1/billing/electronic-documents/'.$document->id.'/files/xml')
            ->assertOk()->assertStreamedContent('<Invoice>synthetic</Invoice>');
        $this->get('/api/v1/billing/electronic-documents/'.$document->id.'/files/archive')->assertNotFound();

        Sanctum::actingAs(User::factory()->create(['role' => 'customer', 'is_active' => true]));
        $this->getJson('/api/v1/billing/electronic-documents/'.$document->id)->assertForbidden();
        $this->get('/api/v1/billing/electronic-documents/'.$document->id.'/files/xml')->assertForbidden();
    }

    public function test_testing_invoice_pdf_is_rendered_from_snapshots_and_download_is_authorized(): void
    {
        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(),
            'preparation_key' => (string) Str::uuid(), 'document_type' => 'factura', 'status' => 'accepted_observed',
            'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => ['tax_id_number' => '20123456789', 'legal_name' => 'Emisor QA SAC', 'fiscal_address' => 'Dirección QA'],
            'recipient_snapshot' => ['document_type' => 'RUC', 'document_number' => '20987654321', 'name' => 'Receptor QA'],
            'lines_snapshot' => ['items' => [['name' => 'Aceite QA', 'quantity' => 1, 'unit_price' => '118.00', 'subtotal' => '118.00', 'tax' => ['base' => '100.00', 'tax' => '18.00']]]],
            'amounts_snapshot' => ['total' => '118.00', 'tax_snapshot' => ['totals' => ['taxable_base_minor' => '100.00', 'tax_minor' => '18.00']]],
            'currency' => 'PEN', 'tax_calculation_status' => 'complete', 'version' => 2, 'prepared_at' => now(),
            'series' => 'F009', 'document_number' => 17,
        ]);

        Sanctum::actingAs(User::factory()->create(['role' => 'billing', 'is_active' => true]));
        $this->getJson('/api/v1/billing/electronic-documents/'.$document->id)->assertOk()->assertJsonPath('data.files.pdf', true);
        $response = $this->get('/api/v1/billing/electronic-documents/'.$document->id.'/files/pdf')
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('F009-00000017-PRUEBA.pdf', $response->headers->get('Content-Disposition'));
        $html = view('electronic-invoices.testing-invoice', [
            'document' => $document, 'seller' => $document->seller_snapshot, 'recipient' => $document->recipient_snapshot,
            'items' => data_get($document->lines_snapshot, 'items', []), 'tax' => data_get($document->amounts_snapshot, 'tax_snapshot', []),
            'amounts' => $document->amounts_snapshot, 'statusLabel' => 'Aceptada con observaciones en ambiente de pruebas',
        ])->render();
        $this->assertStringContainsString('COPIA DE PRUEBA', $html);
        $this->assertStringContainsString('Receptor QA', $html);
        $this->assertStringContainsString('Aceite QA', $html);
        $this->assertStringContainsString('118.00', $html);

        Sanctum::actingAs(User::factory()->create(['role' => 'customer', 'is_active' => true]));
        $this->get('/api/v1/billing/electronic-documents/'.$document->id.'/files/pdf')->assertForbidden();
    }

    public function test_outbox_publisher_is_durable_and_duplicate_jobs_send_only_once(): void
    {
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(),
            'preparation_key' => (string) Str::uuid(), 'document_type' => 'factura', 'status' => 'queued',
            'environment' => 'testing', 'connection_type' => 'direct_sunat', 'seller_snapshot' => [], 'recipient_snapshot' => [],
            'lines_snapshot' => [], 'amounts_snapshot' => ['total' => '118.00'], 'currency' => 'PEN',
            'tax_calculation_status' => 'complete', 'version' => 2, 'prepared_at' => now(),
            'series' => 'F001', 'document_number' => 91, 'confirmed_by' => $actor->id, 'confirmed_at' => now(),
        ]);
        $attempt = ElectronicDocumentAttempt::query()->create([
            'electronic_document_id' => $document->id, 'initiated_by' => $actor->id, 'attempt_number' => 1,
            'connection_type' => 'direct_sunat', 'environment' => 'testing', 'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => str_repeat('b', 64), 'request_snapshot' => ['series' => 'F001', 'number' => 91],
            'status' => 'queued', 'started_at' => now(),
        ]);
        $outbox = ElectronicDocumentOutbox::query()->create(['electronic_document_attempt_id' => $attempt->id]);

        $publisher = app(ElectronicDocumentJobOutboxPublisher::class);
        $this->assertSame(1, $publisher->publishPendingForDocument($document->id));
        $this->assertSame(0, $publisher->publishPendingForDocument($document->id));
        $this->assertNotNull($outbox->fresh()->published_at);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'electronic-invoices')->count());

        $gateway = \Mockery::mock(ElectronicInvoiceGateway::class);
        $gateway->shouldReceive('send')->once()->andReturn([
            'status' => 'accepted', 'response_code' => '0', 'message' => 'Aceptada sintética',
            'response_path' => 'electronic-invoices/documents/91/response.xml',
        ]);
        $gateway->shouldNotReceive('query');
        app()->instance(ElectronicInvoiceGateway::class, $gateway);
        $job = new ProcessElectronicDocument($document->id, $attempt->id);
        $job->handle($gateway);
        $job->handle($gateway);

        $this->assertDatabaseHas('electronic_documents', ['id' => $document->id, 'status' => 'accepted', 'series' => 'F001', 'document_number' => 91]);
        $this->assertDatabaseHas('electronic_document_attempts', [
            'id' => $attempt->id, 'status' => 'accepted', 'response_path' => 'electronic-invoices/documents/91/response.xml',
        ]);
        $this->assertSame(1, DB::table('electronic_document_events')->where('electronic_document_id', $document->id)->where('event_type', 'processing_result')->count());
    }

    public function test_no_identity_boleta_cannot_reach_normal_worker_retry_or_external_query(): void
    {
        config(['electronic_invoicing.local_only' => false]);
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $recipientSnapshot = [
            'document_type' => null, 'document_number' => null,
            'name' => 'Comprador QA sin identificación', 'identity_required' => false,
        ];
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(), 'preparation_key' => (string) Str::uuid(),
            'document_type' => 'boleta', 'status' => 'queued', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => [], 'recipient_snapshot' => $recipientSnapshot, 'lines_snapshot' => ['items' => []],
            'amounts_snapshot' => ['total' => '118.00'], 'currency' => 'PEN', 'tax_calculation_status' => 'complete',
            'version' => 2, 'prepared_at' => now(), 'series' => 'B001', 'document_number' => 1,
            'confirmed_by' => $actor->id, 'confirmed_at' => now(),
        ]);
        $attempt = ElectronicDocumentAttempt::query()->create([
            'electronic_document_id' => $document->id, 'initiated_by' => $actor->id, 'attempt_number' => 1,
            'connection_type' => 'direct_sunat', 'environment' => 'testing', 'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => str_repeat('c', 64), 'request_snapshot' => ['series' => 'B001', 'number' => 1],
            'status' => 'queued', 'started_at' => now(),
        ]);
        $gateway = \Mockery::mock(ElectronicInvoiceGateway::class);
        $gateway->shouldNotReceive('send');
        $gateway->shouldNotReceive('query');
        app()->instance(ElectronicInvoiceGateway::class, $gateway);

        (new ProcessElectronicDocument($document->id, $attempt->id))->handle($gateway);
        $this->assertDatabaseHas('electronic_documents', [
            'id' => $document->id, 'status' => 'transmission_blocked',
            'result_code' => 'NO_IDENTITY_RECEIPT_LOCAL_ONLY', 'series' => 'B001', 'document_number' => 1,
        ]);
        $this->assertDatabaseHas('electronic_document_attempts', [
            'id' => $attempt->id, 'status' => 'failed', 'response_code' => 'receipt_without_identity_local_only',
        ]);
        $this->assertSame($recipientSnapshot, $document->fresh()->recipient_snapshot);

        // Even a legacy uncertain state cannot use the ordinary external status-query gateway.
        $document->forceFill(['status' => 'uncertain'])->save();
        $attempt->forceFill(['status' => 'uncertain'])->save();
        try {
            app(ElectronicDocumentEmissionService::class)->query($document->fresh(), $actor);
            $this->fail('A no-identity receipt must not use the ordinary external query route.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame('uncertain', $document->fresh()->status);
        $this->assertSame(1, $document->fresh()->document_number);
        $this->assertSame($recipientSnapshot, $document->fresh()->recipient_snapshot);
    }

    public function test_commit_before_publication_leaves_recoverable_outbox_row(): void
    {
        config([
            'electronic_invoicing.enabled' => true,
            'electronic_invoicing.sunat.xsd_directory' => base_path('tests/Fixtures/OasisUBL21'),
            'electronic_invoicing.sunat.invoice_xsd' => base_path('tests/Fixtures/OasisUBL21/xsd/maindoc/UBL-Invoice-2.1.xsd'),
        ]);
        Storage::fake('local');
        $billing = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $eligibleProfileSnapshot = [
            'declaration_status' => 'declared', 'eligibility_status' => 'reviewed_eligible',
            'version' => 1, 'regime_code' => 'general', 'timezone' => config('app.timezone'),
        ];
        $order->update([
            'requested_receipt_type' => 'factura', 'requested_identity_type' => 'RUC',
            'requested_identity_number' => '20987654321', 'payment_status' => 'approved',
            'tax_profile_snapshot' => $eligibleProfileSnapshot,
        ]);
        $certificatePath = 'electronic-invoices/testing/outbox-synthetic.p12';
        Storage::disk('local')->put($certificatePath, 'synthetic-test-only');
        ElectronicInvoiceSetting::query()->create([
            'singleton_key' => 'primary', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'certificate_path' => $certificatePath, 'certificate_expires_at' => now()->addDay(),
        ]);
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(), 'preparation_key' => (string) Str::uuid(),
            'document_type' => 'factura', 'status' => 'draft', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => ['commercial_name' => 'LubriStore QA', 'tax_id_number' => '20123456789', 'legal_name' => 'Emisor QA', 'country_code' => 'PE', 'fiscal_address' => 'Dirección QA'],
            'recipient_snapshot' => ['document_type' => 'RUC', 'document_number' => '20987654321', 'name' => 'Receptor QA'],
            'lines_snapshot' => ['items' => [[
                'name' => 'Producto QA', 'quantity' => 1, 'unit_price' => '118.00', 'subtotal' => '118.00',
                'tax' => ['calculation_status' => 'complete', 'tax_affectation' => ['code' => '10'], 'base' => '100.00', 'tax' => '18.00'],
            ]]],
            'amounts_snapshot' => ['total' => '118.00', 'operation_type' => '0101', 'payment_terms' => ['type' => 'cash', 'amount' => '118.00', 'source' => 'order_payment_status'], 'missing_fields' => [],
                'tax_profile_snapshot' => $eligibleProfileSnapshot, 'tax_profile_blockers' => [], 'tax_snapshot' => [
                    'status' => 'complete', 'missing_fields' => [], 'totals' => ['taxable_base_minor' => '100.00', 'exempt_base_minor' => '0.00', 'unaffected_base_minor' => '0.00', 'tax_minor' => '18.00'],
                ]],
            'currency' => 'PEN', 'tax_calculation_status' => 'complete', 'version' => 1, 'prepared_at' => now(),
        ]);
        $publisher = \Mockery::mock(ElectronicDocumentJobOutboxPublisher::class);
        $publisher->shouldReceive('publishPendingForDocument')->once()->with($document->id)->andThrow(new \RuntimeException('simulated crash after commit'));
        app()->instance(ElectronicDocumentJobOutboxPublisher::class, $publisher);

        $confirmed = app(ElectronicDocumentEmissionService::class)->confirm($document, $billing, 1);
        $this->assertSame('queued', $confirmed->status);
        $this->assertSame(1, $confirmed->attempts()->count());
        $this->assertDatabaseHas('electronic_documents', ['id' => $document->id, 'status' => 'queued', 'series' => 'F001']);
        $this->assertDatabaseHas('electronic_document_outbox', ['electronic_document_attempt_id' => $confirmed->attempts->first()->id, 'published_at' => null]);
        $this->assertDatabaseCount('jobs', 0);

        app()->instance(ElectronicDocumentJobOutboxPublisher::class, new ElectronicDocumentJobOutboxPublisher);
        $this->assertSame(1, app(ElectronicDocumentJobOutboxPublisher::class)->publishPending(100));
        $this->assertDatabaseHas('electronic_document_outbox', ['electronic_document_attempt_id' => $confirmed->attempts->first()->id]);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'electronic-invoices')->count());
        $this->assertSame(1, DB::table('electronic_document_attempts')->where('electronic_document_id', $document->id)->count());
    }

    public function test_timeout_query_recovers_late_cdr_without_changing_the_confirmed_number(): void
    {
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(), 'preparation_key' => (string) Str::uuid(),
            'document_type' => 'factura', 'status' => 'queued', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => [], 'recipient_snapshot' => [], 'lines_snapshot' => [], 'amounts_snapshot' => ['total' => '118.00'],
            'currency' => 'PEN', 'tax_calculation_status' => 'complete', 'version' => 2, 'prepared_at' => now(),
            'series' => 'F001', 'document_number' => 93, 'confirmed_by' => $actor->id, 'confirmed_at' => now(),
        ]);
        $attempt = ElectronicDocumentAttempt::query()->create([
            'electronic_document_id' => $document->id, 'initiated_by' => $actor->id, 'attempt_number' => 1,
            'connection_type' => 'direct_sunat', 'environment' => 'testing', 'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => str_repeat('d', 64), 'request_snapshot' => ['series' => 'F001', 'number' => 93],
            'status' => 'queued', 'started_at' => now(),
        ]);
        $gateway = \Mockery::mock(ElectronicInvoiceGateway::class);
        $gateway->shouldReceive('send')->once()->andReturn([
            'status' => 'uncertain', 'response_code' => 'transport_timeout',
            'message' => 'Respuesta externa no recibida; consulta requerida.',
        ]);
        $gateway->shouldNotReceive('query');
        $job = new ProcessElectronicDocument($document->id, $attempt->id);
        $job->handle($gateway);
        $this->assertDatabaseHas('electronic_documents', ['id' => $document->id, 'status' => 'uncertain', 'document_number' => 93]);

        $queryGateway = \Mockery::mock(ElectronicInvoiceGateway::class);
        $queryGateway->shouldReceive('query')->once()->with(\Mockery::on(fn ($value) => (int) $value->id === (int) $attempt->id))->andReturn([
            'status' => 'accepted_observed', 'response_code' => '0', 'message' => 'CDR tardía localizada.',
            'observations' => 'Observación sintética',
        ]);
        $queryGateway->shouldNotReceive('send');
        app()->instance(ElectronicInvoiceGateway::class, $queryGateway);
        $recovered = app(ElectronicDocumentEmissionService::class)->query($document->fresh(), $actor);
        $this->assertSame('accepted_observed', $recovered->status);
        $this->assertSame('F001', $recovered->series);
        $this->assertSame(93, (int) $recovered->document_number);
        $this->assertDatabaseHas('electronic_document_attempts', ['id' => $attempt->id, 'status' => 'accepted_observed', 'response_code' => '0']);
        $this->assertDatabaseCount('electronic_document_attempts', 1);
        $this->assertSame(1, DB::table('electronic_document_events')->where('electronic_document_id', $document->id)->where('event_type', 'processing_result')->count());
        $this->assertSame(1, DB::table('electronic_document_events')->where('electronic_document_id', $document->id)->where('event_type', 'status_queried')->count());
        $job->handle($queryGateway);
        $this->assertDatabaseHas('electronic_documents', ['id' => $document->id, 'status' => 'accepted_observed', 'document_number' => 93]);
    }

    public function test_stale_worker_is_marked_uncertain_and_late_duplicate_does_not_overwrite_terminal_result(): void
    {
        $actor = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(), 'preparation_key' => (string) Str::uuid(),
            'document_type' => 'factura', 'status' => 'processing', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => [], 'recipient_snapshot' => [], 'lines_snapshot' => [], 'amounts_snapshot' => ['total' => '118.00'],
            'currency' => 'PEN', 'tax_calculation_status' => 'complete', 'version' => 2, 'prepared_at' => now(),
            'series' => 'F001', 'document_number' => 92, 'confirmed_by' => $actor->id, 'confirmed_at' => now(),
        ]);
        $attempt = ElectronicDocumentAttempt::query()->create([
            'electronic_document_id' => $document->id, 'initiated_by' => $actor->id, 'attempt_number' => 1,
            'connection_type' => 'direct_sunat', 'environment' => 'testing', 'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => str_repeat('c', 64), 'request_snapshot' => ['series' => 'F001', 'number' => 92],
            'status' => 'processing', 'started_at' => now()->subMinutes(10),
        ]);
        ElectronicDocument::query()->whereKey($document->id)->update(['updated_at' => now()->subMinutes(10)]);
        ElectronicDocumentAttempt::query()->whereKey($attempt->id)->update(['updated_at' => now()->subMinutes(10)]);

        $this->assertSame(1, app(ElectronicDocumentRecoveryService::class)->recoverStaleProcessing(5));
        $this->assertSame(0, app(ElectronicDocumentRecoveryService::class)->recoverStaleProcessing(5));
        $this->assertDatabaseHas('electronic_documents', ['id' => $document->id, 'status' => 'uncertain', 'series' => 'F001', 'document_number' => 92]);
        $this->assertDatabaseHas('electronic_document_attempts', ['id' => $attempt->id, 'status' => 'uncertain']);
        $this->assertDatabaseCount('electronic_document_events', 1);

        $gateway = \Mockery::mock(ElectronicInvoiceGateway::class);
        $gateway->shouldNotReceive('send');
        $job = new ProcessElectronicDocument($document->id, $attempt->id);
        $job->handle($gateway);
        $this->assertDatabaseHas('electronic_documents', ['id' => $document->id, 'status' => 'uncertain']);
    }

    public function test_repeated_issue_request_returns_the_existing_confirmation_without_another_attempt_or_job(): void
    {
        config(['electronic_invoicing.enabled' => true]);
        $billing = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        $order = $this->order(User::factory()->create(['role' => 'customer']), '118.00');
        $confirmedAt = now()->subMinute();
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(),
            'preparation_key' => (string) Str::uuid(), 'document_type' => 'factura', 'status' => 'queued',
            'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => ['tax_id_number' => '20123456789'], 'recipient_snapshot' => [],
            'lines_snapshot' => [], 'amounts_snapshot' => ['total' => '118.00'], 'currency' => 'PEN',
            'tax_calculation_status' => 'complete', 'version' => 2, 'prepared_at' => $confirmedAt,
            'series' => 'F001', 'document_number' => 1, 'confirmed_by' => $billing->id, 'confirmed_at' => $confirmedAt,
        ]);
        ElectronicDocumentAttempt::query()->create([
            'electronic_document_id' => $document->id, 'initiated_by' => $billing->id, 'attempt_number' => 1,
            'connection_type' => 'direct_sunat', 'environment' => 'testing', 'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => str_repeat('a', 64), 'request_snapshot' => ['series' => 'F001', 'number' => 1],
            'status' => 'queued', 'started_at' => $confirmedAt,
        ]);
        Sanctum::actingAs($billing);

        $this->assertNotContains('tax_profile_snapshot_missing_legacy', app(ElectronicInvoiceEligibility::class)->reasons($document, $order));

        $first = $this->postJson('/api/v1/billing/electronic-documents/'.$document->id.'/issue', ['version' => 2])
            ->assertAccepted()->assertJsonPath('data.id', $document->id)->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.series', 'F001')->assertJsonPath('data.document_number', 1);
        $second = $this->postJson('/api/v1/billing/electronic-documents/'.$document->id.'/issue', ['version' => 2])
            ->assertAccepted()->assertJsonPath('data.id', $document->id)->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.series', 'F001')->assertJsonPath('data.document_number', 1);

        $this->assertSame($first->json('data.confirmed_at'), $second->json('data.confirmed_at'));
        $this->assertSame($billing->id, $document->fresh()->confirmed_by);
        $this->assertSame(1, $document->attempts()->count());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame('118.00', $order->fresh()->total);
    }

    private function order(User $customer, string $total): Order
    {
        return Order::create([
            'user_id' => $customer->id, 'status' => 'pending', 'total' => $total, 'subtotal' => $total,
            'shipping_amount' => '0.00', 'discount_total' => '0.00', 'shipping_info' => [],
            'payment_method' => 'transferencia', 'payment_status' => 'pending', 'delivery_type' => 'pickup', 'tracking_status' => 'pending',
            'requested_receipt_type' => 'boleta', 'requested_recipient_name' => 'Receptor histórico',
            'requested_identity_type' => 'DNI', 'requested_identity_number' => '12345678',
            'requested_receipt_email' => 'receptor@example.test',
        ]);
    }
}
