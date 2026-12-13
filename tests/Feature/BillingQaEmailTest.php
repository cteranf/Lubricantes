<?php

namespace Tests\Feature;

use App\Jobs\ProcessBillingQaEmail;
use App\Mail\BillingQaSimulationMail;
use App\Models\BillingQaEmailDispatch;
use App\Models\BillingQaEmailEvent;
use App\Models\BusinessProfile;
use App\Models\ElectronicDocument;
use App\Models\ElectronicReceiptSummary;
use App\Models\ElectronicReceiptSummaryItem;
use App\Models\Order;
use App\Models\User;
use App\Services\BillingQaEmailPolicy;
use App\Services\BillingQaEmailService;
use App\Services\ElectronicDocumentPdfRenderer;
use App\Services\SunatXmlSignatureService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SyntheticCertificate;
use Tests\TestCase;

class BillingQaEmailTest extends TestCase
{
    use RefreshDatabase;

    private User $billing;

    private array $certificate;

    private string $signedXml;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['env'] = 'staging';
        config([
            'electronic_invoicing.local_only' => true,
            'electronic_invoicing.qa_email.enabled' => true,
            'electronic_invoicing.qa_email.recipients' => ['qa-recipient@example.test'],
            'electronic_invoicing.qa_email.queue_connection' => 'database',
            'electronic_invoicing.qa_email.queue' => 'billing-qa-email',
            'queue.default' => 'database',
            'queue.connections.database.driver' => 'database',
            'queue.connections.database.connection' => config('database.default'),
            'queue.connections.database.table' => 'jobs',
            'mail.default' => 'array',
        ]);
        Storage::fake('local');
        Mail::fake();
        $this->billing = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        Sanctum::actingAs($this->billing);
        $this->certificate = SyntheticCertificate::issue(['commonName' => 'QA 20123456789'], 'synthetic-pass');
        $xml = new \DOMDocument('1.0', 'UTF-8');
        $xml->preserveWhiteSpace = true;
        $xml->loadXML('<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2" xmlns:ext="urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"><ext:UBLExtensions><ext:UBLExtension><ext:ExtensionContent/></ext:UBLExtension></ext:UBLExtensions><cbc:ID>B001-00000001</cbc:ID></Invoice>');
        $this->signedXml = app(SunatXmlSignatureService::class)->signAndVerify(
            $xml, $this->certificate['pkcs12'], 'synthetic-pass', '20123456789', $this->certificate['openssl_config'],
        );
    }

    public function test_qa_email_is_disabled_by_default_and_requires_the_full_staging_allowlist_policy(): void
    {
        $document = $this->eligibleReceipt();
        $this->postJson($this->endpoint($document), [...$this->payload(), 'confirmed' => false])->assertStatus(422);
        config(['electronic_invoicing.qa_email.enabled' => false]);
        $this->postJson($this->endpoint($document), $this->payload())->assertStatus(409);
        config(['electronic_invoicing.qa_email.enabled' => true, 'electronic_invoicing.local_only' => false]);
        $this->postJson($this->endpoint($document), $this->payload())->assertStatus(409);
        config(['electronic_invoicing.local_only' => true, 'electronic_invoicing.qa_email.recipients' => []]);
        $this->assertSame('staging', app()->environment());
        $this->assertTrue(app(BillingQaEmailPolicy::class)->enabled());
        $this->postJson($this->endpoint($document), $this->payload())->assertStatus(422);
        config(['electronic_invoicing.qa_email.recipients' => ['qa-recipient@example.test']]);
        config(['queue.connections.database.after_commit' => true]);
        $this->postJson($this->endpoint($document), $this->payload())->assertStatus(409);
        config(['queue.connections.database.after_commit' => false]);
        $this->getJson('/api/v1/billing/electronic-invoicing/status')->assertOk()
            ->assertJsonPath('data.qa_email_enabled', true)
            ->assertJsonPath('data.qa_email_recipients.0', 'qa-recipient@example.test');
        $this->app['env'] = 'production';
        $this->postJson($this->endpoint($document), $this->payload())->assertStatus(409);
        $this->assertDatabaseCount('billing_qa_email_dispatches', 0);
        $this->assertDatabaseCount('jobs', 0);
        Mail::assertNothingSent();
    }

    public function test_boleta_without_a_persisted_simulated_acceptance_is_rejected(): void
    {
        $document = $this->eligibleReceipt();
        $document->receiptSummaryItem->summary->update(['communication_status' => 'pending', 'status' => 'simulated_processing_pending']);

        $this->postJson($this->endpoint($document), $this->payload())->assertStatus(409);
        $this->assertDatabaseCount('billing_qa_email_dispatches', 0);
        $this->assertDatabaseCount('jobs', 0);
        Mail::assertNothingSent();
    }

    public function test_missing_individual_xml_is_rejected_before_creating_the_durable_dispatch(): void
    {
        $document = $this->eligibleReceipt();
        Storage::disk('local')->delete($document->xml_path);

        $this->postJson($this->endpoint($document), $this->payload())->assertStatus(409);
        $this->assertDatabaseCount('billing_qa_email_dispatches', 0);
        $this->assertDatabaseCount('jobs', 0);
        Mail::assertNothingSent();
    }

    public function test_unsigned_or_mismatched_individual_xml_cannot_be_queued(): void
    {
        $document = $this->eligibleReceipt();
        $unsigned = '<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"><cbc:ID xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">B001-00000001</cbc:ID></Invoice>';
        Storage::disk('local')->put($document->xml_path, $unsigned);
        $document->forceFill(['xml_hash' => hash('sha256', $unsigned)])->save();

        $this->postJson($this->endpoint($document), $this->payload())->assertStatus(409);
        $this->assertDatabaseCount('billing_qa_email_dispatches', 0);
        $this->assertDatabaseCount('jobs', 0);
        Mail::assertNothingSent();
    }

    public function test_simulated_receipt_send_is_idempotent_durable_and_handler_attaches_only_individual_pdf_and_xml(): void
    {
        $document = $this->eligibleReceipt();
        $payload = $this->payload();

        $first = $this->postJson($this->endpoint($document), $payload)->assertAccepted()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonMissingPath('data.xml_path')
            ->assertJsonMissingPath('data.pdf_path')
            ->assertJsonMissingPath('data.xml_sha256')
            ->assertJsonMissingPath('data.pdf_sha256');
        $this->assertStringNotContainsString('billing-qa-email/', $first->getContent());
        $this->postJson($this->endpoint($document), $payload)->assertAccepted()
            ->assertJsonPath('data.id', $first->json('data.id'));
        config(['electronic_invoicing.qa_email.recipients' => ['qa-recipient@example.test', 'different@example.test']]);
        $this->postJson($this->endpoint($document), [
            ...$payload, 'recipient' => 'different@example.test',
        ])->assertStatus(409);
        config(['electronic_invoicing.qa_email.recipients' => ['qa-recipient@example.test']]);

        $this->assertDatabaseCount('billing_qa_email_dispatches', 1);
        $this->assertDatabaseCount('billing_qa_email_events', 1);
        $this->assertDatabaseCount('jobs', 1);
        $job = BillingQaEmailDispatch::query()->findOrFail($first->json('data.id'));
        $this->assertSame('billing-qa-email', DB::table('jobs')->value('queue'));
        $this->assertSame($document->xml_hash, $job->xml_sha256);
        $this->assertTrue(Storage::disk('local')->exists($job->xml_path));
        $this->assertTrue(Storage::disk('local')->exists($job->pdf_path));
        $this->assertStringContainsString('SIMULACION', basename($job->pdf_path));

        app(ProcessBillingQaEmail::class, ['dispatchId' => $job->id])->handle(app(BillingQaEmailPolicy::class));
        Mail::assertSent(BillingQaSimulationMail::class, function (BillingQaSimulationMail $mail) use ($document, $job): bool {
            $mail->build();
            $this->assertCount(2, $mail->rawAttachments);
            $names = array_column($mail->rawAttachments, 'name');
            sort($names);
            $this->assertSame(['SIMULACION-B001-00000001-PRUEBA.pdf', 'SIMULACION-B001-00000001.xml'], $names);
            $attachments = collect($mail->rawAttachments)->keyBy('name');
            $pdfBytes = $attachments->get('SIMULACION-B001-00000001-PRUEBA.pdf')['data'];
            $xmlBytes = $attachments->get('SIMULACION-B001-00000001.xml')['data'];
            $this->assertStringStartsWith('%PDF-', $pdfBytes);
            $this->assertSame(Storage::disk('local')->get($job->pdf_path), $pdfBytes);
            $this->assertSame($job->pdf_sha256, hash('sha256', $pdfBytes));
            $this->assertSame(Storage::disk('local')->get($document->xml_path), $xmlBytes);
            $signed = new \DOMDocument;
            $this->assertTrue($signed->loadXML($xmlBytes, LIBXML_NONET));
            $this->assertTrue(app(SunatXmlSignatureService::class)->verifySerializedDocument($signed, $this->certificate['certificate_pem']));
            $this->assertStringNotContainsString('CDR', implode('', $names));

            return $mail->hasTo('qa-recipient@example.test');
        });
        $this->assertSame('accepted_by_transport', $job->fresh()->status);
        $this->assertSame(3, $job->events()->count());
        $this->assertDatabaseCount('jobs', 1); // Direct handler execution does not consume/retransmit the durable queued row.

        app(ProcessBillingQaEmail::class, ['dispatchId' => $job->id])->handle(app(BillingQaEmailPolicy::class));
        Mail::assertSent(BillingQaSimulationMail::class, 1);
        $this->assertSame(3, $job->fresh()->events()->count());
    }

    public function test_pdf_rendering_separates_document_and_communication_state_for_current_summary_result(): void
    {
        $document = $this->eligibleReceipt();
        config(['app.timezone' => 'America/Lima']);
        Carbon::setTestNow(Carbon::parse('2026-12-13 15:00:00', 'UTC'));
        $rendered = [];
        View::composer('electronic-invoices.testing-invoice', function ($view) use (&$rendered): void {
            $rendered = $view->getData();
        });

        try {
            $render = function () use ($document): string {
                return app(ElectronicDocumentPdfRenderer::class)->renderTestingInvoice($document->fresh());
            };

            $pdf = $render();
            $this->assertStringStartsWith('%PDF-', $pdf);
            $this->assertSame('Incluido en un resumen; resultado de comunicación indicado por separado', $rendered['statusLabel']);
            $this->assertSame('Aceptación simulada LOCAL-SIM; no es aceptación SUNAT', $rendered['communicationLabel']);
            $this->assertSame('2026-12-13 10:00:00 -05:00 (America/Lima)', $rendered['renderedAtLabel']);
            $this->assertNotSame($rendered['renderedAtLabel'], $rendered['documentIssuedAtLabel']);
            $this->assertSame('118.00', $rendered['amounts']['total']);

            $dispatch = $this->requestDispatch($document);
            $this->assertSame('Aceptación simulada LOCAL-SIM; no es aceptación SUNAT', $rendered['communicationLabel']);
            $preparedPdf = Storage::disk('local')->get($dispatch->pdf_path);
            $this->assertSame($dispatch->pdf_sha256, hash('sha256', $preparedPdf));

            // The authorized download calls the same renderer and therefore uses the same status criterion.
            $download = $this->get('/api/v1/billing/electronic-documents/'.$document->id.'/files/pdf')->assertOk();
            $this->assertStringStartsWith('%PDF-', $download->getContent());
            $this->assertSame('Aceptación simulada LOCAL-SIM; no es aceptación SUNAT', $rendered['communicationLabel']);

            $summary = $document->receiptSummaryItem->summary;
            $item = $document->receiptSummaryItem;
            $cases = [
                ['reported', 'simulated_accepted_observed', 'accepted_observed', 'simulated_accepted_observed', 'Aceptación simulada LOCAL-SIM con observaciones; no es aceptación SUNAT'],
                ['summary_pending', 'simulated_processing_pending', 'ticket_pending', 'simulated_pending', 'Procesamiento simulado pendiente (LOCAL-SIM)'],
                ['summary_failed', 'simulated_soap_fault', 'soap_fault', 'simulated_soap_fault', 'Resultado incierto o fallido en LOCAL-SIM; requiere revisión'],
                ['summary_rejected', 'simulated_rejected', 'rejected', 'simulated_rejected', 'Resultado rechazado en LOCAL-SIM; no es un rechazo de SUNAT'],
                ['summary_uncertain', 'simulated_timeout_uncertain', 'uncertain', 'simulated_timeout', 'Resultado incierto o fallido en LOCAL-SIM; requiere revisión'],
            ];
            foreach ($cases as [$documentStatus, $summaryStatus, $communicationStatus, $itemStatus, $expectedCommunication]) {
                $document->forceFill(['status' => $documentStatus])->save();
                $summary->update(['status' => $summaryStatus, 'communication_status' => $communicationStatus]);
                $item->update(['result_status' => $itemStatus]);
                $render();
                $this->assertSame($expectedCommunication, $rendered['communicationLabel']);
                if (in_array($communicationStatus, ['rejected', 'uncertain'], true)) {
                    $this->assertStringNotContainsString('Aceptación simulada', $rendered['communicationLabel']);
                }
            }

            // A reported document without a matching persisted summary result must not be labelled accepted or pending.
            $document->forceFill(['status' => 'reported'])->save();
            $summary->update(['status' => 'simulated_accepted', 'communication_status' => 'accepted']);
            $item->update(['result_status' => 'simulated_rejected']);
            $render();
            $this->assertSame('Resultado de comunicación no disponible', $rendered['communicationLabel']);

            // A generated-only receipt remains distinct even if inconsistent legacy linkage exists.
            $document->forceFill(['status' => 'locally_generated'])->save();
            $render();
            $this->assertSame('Generado y validado localmente; no transmitido ni aceptado por SUNAT', $rendered['statusLabel']);
            $this->assertSame('Resultado de comunicación no disponible', $rendered['communicationLabel']);

            // Persisted Beta metadata is rendered separately; no CDR means no acceptance claim.
            $document->forceFill(['status' => 'summary_pending', 'cdr_path' => null])->save();
            $summary->update([
                'snapshot' => ['communication_mode' => 'sunat_beta'], 'status' => 'beta_processing_pending',
                'communication_status' => 'ticket_pending', 'local_simulation_id' => null, 'external_ticket' => 'SYNTHETIC-TICKET-ONLY',
            ]);
            $item->update(['result_status' => 'beta_ticket_pending']);
            $render();
            $this->assertSame('Ticket SUNAT Beta; procesamiento pendiente', $rendered['communicationLabel']);

            $document->forceFill(['status' => 'reported'])->save();
            $summary->update(['status' => 'beta_accepted', 'communication_status' => 'accepted']);
            $item->update(['result_status' => 'beta_accepted']);
            $render();
            $this->assertSame('Resultado de comunicación no disponible', $rendered['communicationLabel']);

            $summary->update(['snapshot' => ['communication_mode' => 'unknown-mode']]);
            $render();
            $this->assertSame('Resultado de comunicación no disponible', $rendered['communicationLabel']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_worker_revalidates_policy_configuration_document_and_attachment_hashes_before_mail(): void
    {
        $document = $this->eligibleReceipt();
        $first = $this->requestDispatch($document);
        config(['electronic_invoicing.local_only' => false]);
        app(ProcessBillingQaEmail::class, ['dispatchId' => $first->id])->handle(app(BillingQaEmailPolicy::class));
        $this->assertSame('failed', $first->fresh()->status);

        config(['electronic_invoicing.local_only' => true, 'electronic_invoicing.qa_email.recipients' => []]);
        config(['electronic_invoicing.qa_email.recipients' => ['qa-recipient@example.test']]);
        $second = $this->requestDispatch($document, (string) Str::uuid(), $first->id);
        $summary = $document->receiptSummaryItem()->firstOrFail()->summary()->firstOrFail();
        $summary->update(['communication_status' => 'uncertain']);
        app(ProcessBillingQaEmail::class, ['dispatchId' => $second->id])->handle(app(BillingQaEmailPolicy::class));
        $this->assertSame('failed', $second->fresh()->status);

        $summary->update(['communication_status' => 'accepted']);
        $third = $this->requestDispatch($document, (string) Str::uuid(), $second->id);
        config(['electronic_invoicing.qa_email.recipients' => []]);
        app(ProcessBillingQaEmail::class, ['dispatchId' => $third->id])->handle(app(BillingQaEmailPolicy::class));
        $this->assertSame('failed', $third->fresh()->status);

        config(['electronic_invoicing.qa_email.recipients' => ['qa-recipient@example.test']]);
        $fourth = $this->requestDispatch($document, (string) Str::uuid(), $third->id);
        Storage::disk('local')->put($fourth->xml_path, '<tampered/>');
        app(ProcessBillingQaEmail::class, ['dispatchId' => $fourth->id])->handle(app(BillingQaEmailPolicy::class));
        $this->assertSame('failed', $fourth->fresh()->status);

        $fifth = $this->requestDispatch($document, (string) Str::uuid(), $fourth->id);
        Storage::disk('local')->delete($fifth->pdf_path);
        app(ProcessBillingQaEmail::class, ['dispatchId' => $fifth->id])->handle(app(BillingQaEmailPolicy::class));
        $this->assertSame('failed', $fifth->fresh()->status);

        $sixth = $this->requestDispatch($document, (string) Str::uuid(), $fifth->id);
        Storage::disk('local')->put($document->xml_path, '<changed-source/>');
        app(ProcessBillingQaEmail::class, ['dispatchId' => $sixth->id])->handle(app(BillingQaEmailPolicy::class));
        $this->assertSame('failed', $sixth->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_uncertain_transport_result_is_never_retried_automatically_and_manual_resend_is_linked(): void
    {
        $document = $this->eligibleReceipt();
        $first = $this->requestDispatch($document);
        $transport = new class
        {
            public bool $possiblyAccepted = false;

            public function send(): never
            {
                $this->possiblyAccepted = true;
                throw new \RuntimeException('sensitive SMTP detail');
            }
        };
        Mail::shouldReceive('to')->once()->andReturn($transport);

        app(ProcessBillingQaEmail::class, ['dispatchId' => $first->id])->handle(app(BillingQaEmailPolicy::class));
        $this->assertTrue($transport->possiblyAccepted, 'The fake transport records possible acceptance before returning an ambiguous failure.');
        $this->assertSame('uncertain', $first->fresh()->status);
        $this->assertStringNotContainsString('SMTP', (string) $first->fresh()->safe_error);
        $this->assertSame(3, $first->fresh()->events()->count());

        app(ProcessBillingQaEmail::class, ['dispatchId' => $first->id])->handle(app(BillingQaEmailPolicy::class));
        $this->assertSame(3, $first->fresh()->events()->count());

        $this->postJson($this->endpoint($document), [
            ...$this->payload((string) Str::uuid()), 'resend_of_id' => $first->id,
        ])->assertAccepted()->assertJsonPath('data.resend_of_id', $first->id);
        $resend = BillingQaEmailDispatch::query()->latest('id')->firstOrFail();
        $this->assertSame($first->id, $resend->resend_of_id);
        $resend->update(['status' => 'processing']);
        (new ProcessBillingQaEmail($resend->id))->failed(new \RuntimeException('sensitive worker crash detail'));
        $this->assertSame('uncertain', $resend->fresh()->status);
        $this->assertStringNotContainsString('worker crash', (string) $resend->fresh()->safe_error);
        $this->assertDatabaseCount('billing_qa_email_dispatches', 2);
        $this->assertDatabaseCount('jobs', 2);
    }

    public function test_duplicate_handler_invoked_while_processing_cannot_start_a_second_transport_send(): void
    {
        $document = $this->eligibleReceipt();
        $dispatch = $this->requestDispatch($document);
        $job = new ProcessBillingQaEmail($dispatch->id);
        Mail::shouldReceive('to')->once()->with('qa-recipient@example.test')->andReturn(new class($job)
        {
            public function __construct(private ProcessBillingQaEmail $job) {}

            public function send(BillingQaSimulationMail $mail): void
            {
                $this->job->handle(app(BillingQaEmailPolicy::class));
            }
        });

        $job->handle(app(BillingQaEmailPolicy::class));

        $this->assertSame('accepted_by_transport', $dispatch->fresh()->status);
        $this->assertSame(3, $dispatch->events()->count());
    }

    public function test_scheduler_recovery_marks_abandoned_processing_uncertain_without_republishing(): void
    {
        $document = $this->eligibleReceipt();
        $dispatch = $this->requestDispatch($document);
        $dispatch->update(['status' => 'processing', 'started_at' => now()->subMinutes(4)]);

        Artisan::call('electronic-invoices:recover-processing');
        $this->assertStringContainsString('marked 1 stale QA email(s) uncertain', Artisan::output());
        Artisan::call('electronic-invoices:recover-processing');
        $this->assertStringContainsString('marked 0 stale QA email(s) uncertain', Artisan::output());
        $this->assertSame('uncertain', $dispatch->fresh()->status);
        $this->assertSame(2, $dispatch->events()->count());
        $this->assertSame(1, DB::table('jobs')->count());

        app(ProcessBillingQaEmail::class, ['dispatchId' => $dispatch->id])->handle(app(BillingQaEmailPolicy::class));
        $this->assertSame('uncertain', $dispatch->fresh()->status);
        $this->assertSame(2, $dispatch->events()->count());
        Mail::assertNothingSent();
    }

    public function test_pending_send_blocks_another_request_and_history_is_paginated_without_side_effects(): void
    {
        $document = $this->eligibleReceipt();
        $first = $this->requestDispatch($document);
        $this->postJson($this->endpoint($document), [
            ...$this->payload((string) Str::uuid()), 'resend_of_id' => $first->id,
        ])->assertStatus(409);
        for ($index = 0; $index < 10; $index++) {
            BillingQaEmailDispatch::query()->create([
                'electronic_document_id' => $document->id, 'document_version' => $document->version,
                'recipient' => 'qa-recipient@example.test', 'actor_id' => $this->billing->id,
                'request_key' => (string) Str::uuid(), 'status' => 'failed', 'subject' => 'SIMULACIÓN QA',
                'xml_sha256' => str_repeat('a', 64), 'pdf_sha256' => str_repeat('b', 64),
                'xml_path' => 'billing-qa-email/'.$index.'.xml', 'pdf_path' => 'billing-qa-email/'.$index.'.pdf',
            ]);
        }
        $beforeJobs = DB::table('jobs')->count();
        $this->getJson($this->endpoint($document).'?per_page=10')->assertOk()
            ->assertJsonPath('meta.total', 11)->assertJsonPath('meta.last_page', 2);
        $this->getJson($this->endpoint($document).'?per_page=10&page=2')->assertOk()
            ->assertJsonPath('meta.current_page', 2)->assertJsonCount(1, 'data');
        $this->assertSame($beforeJobs, DB::table('jobs')->count());
        $this->assertSame(1, BillingQaEmailEvent::query()->count());
    }

    public function test_non_billing_and_inactive_users_cannot_send_or_read_history(): void
    {
        $document = $this->eligibleReceipt();
        Sanctum::actingAs(User::factory()->create(['role' => 'customer', 'is_active' => true]));
        $this->getJson($this->endpoint($document))->assertForbidden();
        $this->postJson($this->endpoint($document), $this->payload())->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'treasury', 'is_active' => true]));
        $this->getJson($this->endpoint($document))->assertForbidden();
        $inactiveBilling = User::factory()->create(['role' => 'billing', 'is_active' => false]);
        Sanctum::actingAs($inactiveBilling);
        $this->getJson($this->endpoint($document))->assertForbidden();
        $this->postJson($this->endpoint($document), $this->payload())->assertForbidden();
        Mail::assertNothingSent();
    }

    public function test_migration_rolls_back_and_reapplies_empty_tables_but_refuses_to_drop_history(): void
    {
        $document = $this->eligibleReceipt();
        $migration = require database_path('migrations/2026_12_11_100000_create_billing_qa_email_tables.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('billing_qa_email_dispatches'));
        $this->assertFalse(Schema::hasTable('billing_qa_email_events'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('billing_qa_email_dispatches'));
        $this->assertTrue(Schema::hasTable('billing_qa_email_events'));

        $dispatch = BillingQaEmailDispatch::query()->create([
            'electronic_document_id' => $document->id, 'document_version' => $document->version,
            'recipient' => 'qa-recipient@example.test', 'actor_id' => $this->billing->id,
            'request_key' => (string) Str::uuid(), 'status' => 'failed', 'subject' => 'SIMULACIÓN QA',
            'xml_sha256' => str_repeat('a', 64), 'pdf_sha256' => str_repeat('b', 64),
            'xml_path' => 'billing-qa-email/a.xml', 'pdf_path' => 'billing-qa-email/a.pdf',
        ]);
        BillingQaEmailEvent::query()->create([
            'billing_qa_email_dispatch_id' => $dispatch->id, 'attempt_number' => 1,
            'status' => 'failed', 'safe_message' => 'No se envió.', 'created_at' => now(),
        ]);

        try {
            $migration->down();
            $this->fail('El rollback debe preservar el historial de envíos.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('No se pueden revertir', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('billing_qa_email_dispatches'));
        $this->assertSame(1, DB::table('billing_qa_email_dispatches')->count());
        $this->assertSame(1, DB::table('billing_qa_email_events')->count());
    }

    private function eligibleReceipt(): ElectronicDocument
    {
        $profile = BusinessProfile::query()->firstOrCreate(['singleton_key' => 'primary'], [
            'commercial_name' => 'LubriStore QA', 'legal_name' => 'LubriStore QA SAC', 'tax_id_type' => 'RUC',
            'tax_id_number' => '20123456789', 'country_code' => 'PE', 'fiscal_address' => 'Dirección sintética',
            'boleta_enabled' => true,
        ]);
        $customer = User::factory()->create(['role' => 'customer']);
        $order = Order::query()->create([
            'user_id' => $customer->id, 'status' => 'paid', 'total' => '118.00', 'subtotal' => '118.00',
            'shipping_amount' => '0.00', 'discount_total' => '0.00', 'shipping_info' => [],
            'payment_method' => 'transferencia', 'payment_status' => 'approved', 'delivery_type' => 'pickup',
            'tracking_status' => 'picked_up', 'requested_receipt_type' => 'boleta',
            'requested_recipient_name' => 'Receptor sintético', 'requested_identity_type' => 'DNI',
            'requested_identity_number' => '12345678', 'requested_receipt_email' => 'qa-recipient@example.test',
        ]);
        $xml = $this->signedXml;
        $document = ElectronicDocument::query()->create([
            'order_id' => $order->id, 'draft_reference' => (string) Str::uuid(), 'preparation_key' => (string) Str::uuid(),
            'document_type' => 'boleta', 'status' => 'reported', 'environment' => 'testing', 'connection_type' => 'direct_sunat',
            'seller_snapshot' => ['commercial_name' => $profile->commercial_name, 'legal_name' => $profile->legal_name, 'tax_id_number' => $profile->tax_id_number],
            'recipient_snapshot' => ['name' => 'Receptor sintético', 'document_type' => 'DNI'],
            'lines_snapshot' => ['items' => [['name' => 'Producto QA', 'quantity' => 1, 'unit_price' => '118.00', 'subtotal' => '118.00']]],
            'amounts_snapshot' => ['total' => '118.00'], 'currency' => 'PEN', 'tax_calculation_status' => 'complete',
            'version' => 2, 'prepared_at' => now(), 'series' => 'B001', 'document_number' => 1,
        ]);
        $xmlPath = 'electronic-invoices/documents/'.$document->id.'/B001-00000001.xml';
        Storage::disk('local')->put($xmlPath, $xml);
        $document->forceFill(['xml_path' => $xmlPath, 'xml_hash' => hash('sha256', $xml)])->save();
        $summary = ElectronicReceiptSummary::query()->create([
            'issuer_tax_id' => '20123456789', 'environment' => 'testing', 'issue_date' => now()->toDateString(),
            'sequence' => 1, 'document_id' => 'RC-20261211-1', 'status' => 'simulated_accepted', 'document_count' => 1,
            'snapshot' => ['communication_mode' => 'local_simulation'], 'confirmed_at' => now(),
            'communication_status' => 'accepted', 'local_simulation_id' => 'LOCAL-SIM-QA-1',
        ]);
        ElectronicReceiptSummaryItem::query()->create([
            'electronic_receipt_summary_id' => $summary->id, 'electronic_document_id' => $document->id,
            'line_number' => 1, 'result_status' => 'simulated_accepted',
        ]);

        return $document->fresh();
    }

    private function endpoint(ElectronicDocument $document): string
    {
        return '/api/v1/billing/electronic-documents/'.$document->id.'/qa-email';
    }

    private function payload(?string $key = null): array
    {
        return ['recipient' => 'qa-recipient@example.test', 'request_key' => $key ?? (string) Str::uuid(), 'confirmed' => true];
    }

    private function requestDispatch(ElectronicDocument $document, ?string $key = null, ?int $resendOfId = null): BillingQaEmailDispatch
    {
        return app(BillingQaEmailService::class)->request($document, $this->billing, 'qa-recipient@example.test', $key ?? (string) Str::uuid(), $resendOfId);
    }
}
