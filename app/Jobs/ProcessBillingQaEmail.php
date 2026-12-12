<?php

namespace App\Jobs;

use App\Mail\BillingQaSimulationMail;
use App\Models\BillingQaEmailDispatch;
use App\Models\BillingQaEmailEvent;
use App\Services\BillingQaEmailPolicy;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProcessBillingQaEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $dispatchId) {}

    public function handle(BillingQaEmailPolicy $policy): void
    {
        $record = BillingQaEmailDispatch::query()->with('document.receiptSummaryItem.summary')->find($this->dispatchId);
        if (! $record || $record->status !== 'pending') {
            return;
        }

        if (! $record->newQuery()->whereKey($record->id)->where('status', 'pending')->update(['status' => 'processing', 'started_at' => now()])) {
            return;
        }
        $record->refresh()->load('document');
        $this->event($record, 'processing', 'Revalidación QA y preparación del correo iniciadas.');

        try {
            $policy->assertEligible($record->document, $record->recipient);
            if ((int) $record->document_version !== (int) $record->document->version) {
                throw new \RuntimeException('La versión del comprobante cambió después de solicitar el envío.');
            }
            $sourceXml = Storage::disk('local')->get($record->document->xml_path);
            $xml = Storage::disk('local')->get($record->xml_path);
            $pdf = Storage::disk('local')->get($record->pdf_path);
            if (! is_string($sourceXml) || ! is_string($xml) || ! is_string($pdf)
                || ! hash_equals((string) $record->document->xml_hash, hash('sha256', $sourceXml))
                || ! hash_equals($record->xml_sha256, hash('sha256', $xml))
                || ! hash_equals((string) $record->document->xml_hash, $record->xml_sha256)
                || ! hash_equals($record->pdf_sha256, hash('sha256', $pdf))) {
                throw new \RuntimeException('Los adjuntos privados no coinciden con la huella registrada.');
            }
            $policy->assertSignedIndividualXml($record->document, $xml);
        } catch (Throwable $exception) {
            $updated = $record->newQuery()->whereKey($record->id)->where('status', 'processing')
                ->update(['status' => 'failed', 'safe_error' => 'La configuración o elegibilidad cambió antes del envío.', 'completed_at' => now()]);
            if ($updated === 1) {
                $this->event($record, 'failed', 'No se envió: falló la revalidación QA.');
            }

            return;
        }
        try {
            Mail::to($record->recipient)->send(new BillingQaSimulationMail($record, $record->document->seller_snapshot ?? [], $pdf, $xml));
            $updated = $record->newQuery()->whereKey($record->id)->where('status', 'processing')
                ->update(['status' => 'accepted_by_transport', 'completed_at' => now(), 'safe_error' => null]);
            if ($updated === 1) {
                $this->event($record, 'accepted_by_transport', 'El transporte de correo aceptó el mensaje; no acredita entrega ni lectura.');
            }
        } catch (Throwable $exception) {
            $message = 'No se pudo confirmar si el transporte aceptó el mensaje. No se reintentará automáticamente.';
            $updated = $record->newQuery()->whereKey($record->id)->where('status', 'processing')
                ->update(['status' => 'uncertain', 'uncertain_at' => now(), 'safe_error' => $message]);
            if ($updated === 1) {
                $this->event($record, 'uncertain', $message);
            }
        }
    }

    private function event(BillingQaEmailDispatch $record, string $status, string $message): void
    {
        BillingQaEmailEvent::query()->create(['billing_qa_email_dispatch_id' => $record->id, 'attempt_number' => 1, 'status' => $status, 'safe_message' => $message, 'created_at' => now()]);
    }

    public function failed(Throwable $exception): void
    {
        $record = BillingQaEmailDispatch::query()->find($this->dispatchId);
        if (! $record || $record->status !== 'processing') {
            return;
        }

        $message = 'El procesamiento terminó inesperadamente. El resultado es incierto y no se reintentará automáticamente.';
        $updated = BillingQaEmailDispatch::query()->whereKey($record->id)->where('status', 'processing')
            ->update(['status' => 'uncertain', 'uncertain_at' => now(), 'safe_error' => $message]);
        if ($updated === 1) {
            $this->event($record, 'uncertain', $message);
        }
    }
}
