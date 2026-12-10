<?php

namespace App\Services;

use App\Jobs\ProcessElectronicReceiptSummary;
use App\Models\ElectronicReceiptSummary;
use App\Models\ElectronicReceiptSummaryAttempt;
use App\Models\ElectronicReceiptSummaryEvent;
use App\Models\ElectronicReceiptSummaryOutbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

class ElectronicReceiptSummaryOutboxPublisher
{
    public function publishPending(?int $summaryId = null, int $limit = 100): int
    {
        $localOnly = app(ElectronicInvoicingMode::class)->blocksExternalTransport();
        $defaultConnection = (string) config('database.default');
        $queueDatabase = config('queue.connections.database.connection') ?: $defaultConnection;
        if ($queueDatabase !== $defaultConnection) {
            throw new \RuntimeException('The receipt summary queue must share its database transaction.');
        }
        $connection = DB::connection($defaultConnection);
        $ids = ElectronicReceiptSummaryOutbox::query()->whereNull('published_at')
            ->when($summaryId !== null, fn ($query) => $query->whereHas('attempt', fn ($attempt) => $attempt->where('electronic_receipt_summary_id', $summaryId)))
            ->when($localOnly, fn ($query) => $query->whereHas('attempt.summary', fn ($summary) => $summary->where('snapshot->communication_mode', '!=', 'sunat_beta')))
            ->orderBy('id')->limit(max(1, min($limit, 500)))->pluck('id');
        $published = 0;
        foreach ($ids as $id) {
            $published += $connection->transaction(function () use ($id, $localOnly): int {
                $outboxCandidate = ElectronicReceiptSummaryOutbox::query()->find($id);
                if (! $outboxCandidate) {
                    return 0;
                }
                $attemptCandidate = ElectronicReceiptSummaryAttempt::query()->find($outboxCandidate->electronic_receipt_summary_attempt_id);
                if (! $attemptCandidate) {
                    return 0;
                }
                // Lock order: summary, attempt, outbox.
                $summary = ElectronicReceiptSummary::query()->whereKey($attemptCandidate->electronic_receipt_summary_id)->lockForUpdate()->first();
                $attempt = ElectronicReceiptSummaryAttempt::query()->whereKey($attemptCandidate->id)->lockForUpdate()->first();
                $outbox = ElectronicReceiptSummaryOutbox::query()->whereKey($id)->lockForUpdate()->first();
                if (! $summary || ! $attempt || ! $outbox || $outbox->published_at) {
                    return 0;
                }
                $syntheticProfiles = app(SyntheticTaxProfileContext::class);
                if ($syntheticProfiles->summaryContainsSynthetic($summary)
                    && ! $syntheticProfiles->allowsSyntheticLocalSummaryProcessing($summary)) {
                    $message = 'El snapshot synthetic_qa bloqueó la publicación del resumen; no se encoló ni se transmitió.';
                    $summary->status = 'blocked_synthetic_qa';
                    $summary->communication_status = 'not_sent';
                    $summary->result_code = 'SYNTHETIC_QA_SUMMARY_BLOCKED';
                    $summary->result_message = $message;
                    $summary->save();
                    $attempt->status = 'failed';
                    $attempt->communication_status = 'not_sent';
                    $attempt->response_code = 'synthetic_qa_summary_blocked';
                    $attempt->safe_observations = $message;
                    $attempt->completed_at = now();
                    $attempt->save();
                    $outbox->published_at = now();
                    $outbox->save();
                    ElectronicReceiptSummaryEvent::query()->create([
                        'electronic_receipt_summary_id' => $summary->id, 'actor_id' => null,
                        'event_type' => 'synthetic_qa_summary_blocked', 'details' => ['transmitted' => false], 'created_at' => now(),
                    ]);

                    return 0;
                }
                if ($localOnly && data_get($summary->snapshot, 'communication_mode', 'local_simulation') === 'sunat_beta') {
                    return 0;
                }
                if ($summary->status !== 'queued' || $attempt->status !== 'queued') {
                    $outbox->published_at = now();
                    $outbox->save();

                    return 0;
                }
                Queue::connection('database')->pushOn('electronic-invoices', new ProcessElectronicReceiptSummary($summary->id, $attempt->id));
                $outbox->published_at = now();
                $outbox->save();

                return 1;
            });
        }

        return $published;
    }
}
