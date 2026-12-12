<?php

namespace App\Services;

use App\Jobs\ProcessBillingQaEmail;
use App\Models\BillingQaEmailDispatch;
use App\Models\BillingQaEmailEvent;
use App\Models\ElectronicDocument;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class BillingQaEmailService
{
    public function __construct(private BillingQaEmailPolicy $policy, private ElectronicDocumentPdfRenderer $pdf) {}

    public function request(ElectronicDocument $document, User $actor, string $recipient, string $requestKey, ?int $resendOfId = null): BillingQaEmailDispatch
    {
        $recipient = mb_strtolower(trim($recipient));
        $this->policy->assertEligible($document->loadMissing('receiptSummaryItem.summary'), $recipient);
        $existing = BillingQaEmailDispatch::query()->where('electronic_document_id', $document->id)->where('request_key', $requestKey)->first();
        if ($existing) {
            abort_unless($existing->recipient === $recipient && $existing->document_version === $document->version
                && $existing->resend_of_id === $resendOfId, 409, 'La clave ya fue utilizada con otros datos.');

            return $existing->load('events');
        }

        $latest = BillingQaEmailDispatch::query()->where('electronic_document_id', $document->id)->latest('id')->first();
        if ($latest?->request_key === $requestKey) {
            abort_unless($latest->recipient === $recipient && $latest->document_version === $document->version
                && $latest->resend_of_id === $resendOfId, 409, 'La clave ya fue utilizada con otros datos.');

            return $latest->load('events');
        }
        abort_if($latest && in_array($latest->status, ['pending', 'processing'], true), 409,
            'Ya hay un envío en curso. Actualiza el historial antes de solicitar otro.');
        abort_if(($latest?->id ?? null) !== $resendOfId, 409,
            'El historial cambió. Actualízalo antes de confirmar un reenvío intencional.');

        $xmlPath = $document->xml_path;
        abort_unless(Storage::disk('local')->exists($xmlPath), 409, 'No está disponible el XML privado del comprobante.');
        $xml = Storage::disk('local')->get($xmlPath);
        abort_unless(is_string($xml) && hash_equals((string) $document->xml_hash, hash('sha256', $xml)), 409, 'El XML privado no coincide con el documento.');
        $this->policy->assertSignedIndividualXml($document, $xml);
        $pdf = $this->pdf->renderTestingInvoice($document);
        $requestId = (string) Str::uuid();
        $base = 'billing-qa-email/'.$requestId;
        $xmlPrivatePath = $base.'/SIMULACION.xml';
        $pdfPrivatePath = $base.'/SIMULACION-PRUEBA.pdf';
        try {
            $xmlStored = Storage::disk('local')->put($xmlPrivatePath, $xml);
            $pdfStored = Storage::disk('local')->put($pdfPrivatePath, $pdf);
            $storedXml = Storage::disk('local')->get($xmlPrivatePath);
            $storedPdf = Storage::disk('local')->get($pdfPrivatePath);
            if (! $xmlStored || ! $pdfStored || ! is_string($storedXml) || ! is_string($storedPdf)
                || ! hash_equals(hash('sha256', $xml), hash('sha256', $storedXml))
                || ! hash_equals(hash('sha256', $pdf), hash('sha256', $storedPdf))) {
                throw new \RuntimeException('QA artifact write verification failed.');
            }
        } catch (\Throwable) {
            Storage::disk('local')->delete([$xmlPrivatePath, $pdfPrivatePath]);
            abort(503, 'No se pudieron preparar los adjuntos privados de prueba. No se creó la solicitud de envío.');
        }
        $number = $document->series.'-'.str_pad((string) $document->document_number, 8, '0', STR_PAD_LEFT);

        try {
            $dispatch = DB::transaction(function () use ($document, $actor, $recipient, $requestKey, $resendOfId, $xml, $pdf, $xmlPrivatePath, $pdfPrivatePath, $number): BillingQaEmailDispatch {
                $locked = ElectronicDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail()->load('receiptSummaryItem.summary');
                $this->policy->assertEligible($locked, $recipient);
                $lockedLatest = BillingQaEmailDispatch::query()->where('electronic_document_id', $locked->id)->latest('id')->lockForUpdate()->first();
                if ($lockedLatest?->request_key === $requestKey) {
                    abort_unless($lockedLatest->recipient === $recipient && $lockedLatest->document_version === $locked->version
                        && $lockedLatest->resend_of_id === $resendOfId, 409, 'La clave ya fue utilizada con otros datos.');

                    return $lockedLatest->load('events');
                }
                abort_if(($lockedLatest?->id ?? null) !== $resendOfId
                    || ($lockedLatest && in_array($lockedLatest->status, ['pending', 'processing'], true)), 409,
                    'El historial de envío cambió. Actualízalo antes de confirmar.');
                $dispatch = BillingQaEmailDispatch::query()->create([
                    'electronic_document_id' => $locked->id, 'document_version' => $locked->version,
                    'recipient' => $recipient, 'actor_id' => $actor->id, 'resend_of_id' => $resendOfId, 'request_key' => $requestKey,
                    'status' => 'pending', 'subject' => 'SIMULACIÓN — SIN VALIDEZ TRIBUTARIA · '.$number,
                    'xml_sha256' => hash('sha256', $xml), 'pdf_sha256' => hash('sha256', $pdf),
                    'xml_path' => $xmlPrivatePath, 'pdf_path' => $pdfPrivatePath, 'queued_at' => now(),
                ]);
                BillingQaEmailEvent::query()->create(['billing_qa_email_dispatch_id' => $dispatch->id, 'attempt_number' => 1, 'status' => 'pending', 'actor_id' => $actor->id, 'safe_message' => 'Solicitud QA confirmada y encolada.', 'created_at' => now()]);
                ProcessBillingQaEmail::dispatch($dispatch->id)
                    ->onConnection((string) config('electronic_invoicing.qa_email.queue_connection'))
                    ->onQueue((string) config('electronic_invoicing.qa_email.queue'));

                return $dispatch;
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete([$xmlPrivatePath, $pdfPrivatePath]);
            if ($exception instanceof QueryException) {
                $concurrent = BillingQaEmailDispatch::query()->where('electronic_document_id', $document->id)->where('request_key', $requestKey)->with('events')->first();
                if ($concurrent) {
                    abort_unless($concurrent->recipient === $recipient && $concurrent->document_version === $document->version
                        && $concurrent->resend_of_id === $resendOfId, 409, 'La clave ya fue utilizada con otros datos.');

                    return $concurrent;
                }
            }
            throw $exception;
        }
        if ($dispatch->xml_path !== $xmlPrivatePath) {
            Storage::disk('local')->delete([$xmlPrivatePath, $pdfPrivatePath]);
        }

        return $dispatch->load('events');
    }

    public function history(ElectronicDocument $document)
    {
        return BillingQaEmailDispatch::query()->where('electronic_document_id', $document->id)->with('events')->latest('id')->paginate(10);
    }

    public function present(BillingQaEmailDispatch $dispatch): array
    {
        return ['id' => $dispatch->id, 'resend_of_id' => $dispatch->resend_of_id, 'recipient' => $dispatch->recipient, 'status' => $dispatch->status, 'safe_error' => $dispatch->safe_error,
            'document_version' => $dispatch->document_version, 'created_at' => $dispatch->created_at?->toISOString(), 'queued_at' => $dispatch->queued_at?->toISOString(),
            'started_at' => $dispatch->started_at?->toISOString(), 'completed_at' => $dispatch->completed_at?->toISOString(), 'uncertain_at' => $dispatch->uncertain_at?->toISOString(),
            'events' => $dispatch->events->map(fn ($event) => ['status' => $event->status, 'message' => $event->safe_message, 'created_at' => $event->created_at?->toISOString()])->values()];
    }
}
