<?php

namespace App\Services;

use App\Models\ElectronicDocument;
use App\Models\ElectronicDocumentEvent;
use App\Models\OrderItem;
use App\Models\ServiceSpotAssessment;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

class ServiceSpotAssessmentService
{
    public function currentFingerprint(ElectronicDocument $document, int $lineId): string
    {
        try {
            return $this->fingerprint($this->operationSnapshot($document, $lineId));
        } catch (HttpResponseException) {
            return '';
        }
    }

    public function list(ElectronicDocument $candidate, User $actor): array
    {
        $this->authorizeBilling($actor);
        $document = $candidate->loadMissing('order.items');
        $serviceLines = $document->order->items->where('line_type', 'service')->keyBy('id');

        return ServiceSpotAssessment::query()
            ->where('electronic_document_id', $document->id)
            ->with('actor:id,name')
            ->orderBy('order_item_id')->orderBy('version')
            ->get()
            ->map(fn (ServiceSpotAssessment $assessment): array => $this->present($assessment, $document, $serviceLines->get($assessment->order_item_id)))
            ->all();
    }

    public function assess(ElectronicDocument $candidate, int $lineId, User $actor, array $input): ServiceSpotAssessment
    {
        $this->authorizeBilling($actor);
        $connection = DB::connection($candidate->getConnectionName());
        try {
            return $connection->transaction(function () use ($candidate, $lineId, $actor, $input): ServiceSpotAssessment {
                $document = ElectronicDocument::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
                abort_unless($document->status === 'draft' && $document->series === null && $document->document_number === null
                    && ! $document->attempts()->exists(), 409, 'La evaluación solo puede registrarse para un borrador fiscal sin numeración ni intentos.');

                $line = OrderItem::query()->where('order_id', $document->order_id)->whereKey($lineId)->lockForUpdate()->firstOrFail();
                abort_unless($line->isServiceLine(), 422, 'La evaluación SPOT aplica únicamente a líneas de servicio.');
                abort_unless((int) data_get($document->lines_snapshot, 'items.'.$this->snapshotIndex($document, $lineId).'.order_item_id') === $lineId,
                    409, 'La línea no forma parte del snapshot del documento.');

                $snapshot = $this->operationSnapshot($document, $lineId);
                $fingerprint = $this->fingerprint($snapshot);
                $requestHash = $this->requestFingerprint($input);
                $existing = ServiceSpotAssessment::query()
                    ->where('electronic_document_id', $document->id)
                    ->where('idempotency_key', $input['idempotency_key'])
                    ->first();
                if ($existing) {
                    abort_unless(hash_equals($existing->request_hash, $requestHash), 409, 'La clave de reintento ya se utilizó con otros datos.');

                    return $existing->load('actor:id,name');
                }

                abort_unless((int) $document->version === (int) $input['document_version'], 409, 'El borrador cambió. Carga sus snapshots vigentes antes de evaluar.');
                $version = ((int) ServiceSpotAssessment::query()
                    ->where('electronic_document_id', $document->id)
                    ->where('order_item_id', $lineId)
                    ->max('version')) + 1;
                $assessment = ServiceSpotAssessment::query()->create([
                    'electronic_document_id' => $document->id,
                    'order_item_id' => $lineId,
                    'version' => $version,
                    'idempotency_key' => $input['idempotency_key'],
                    'request_hash' => $requestHash,
                    'operation_fingerprint' => $fingerprint,
                    'operation_snapshot' => $snapshot,
                    'outcome' => $input['outcome'],
                    'rationale' => trim($input['rationale']),
                    'evidence_reference' => isset($input['evidence_reference']) ? trim($input['evidence_reference']) : null,
                    'actor_id' => $actor->id,
                    'created_at' => now(),
                ]);
                ElectronicDocumentEvent::query()->create([
                    'electronic_document_id' => $document->id,
                    'actor_id' => $actor->id,
                    'event_type' => 'service_spot_assessed',
                    'version_from' => $document->version,
                    'version_to' => $document->version,
                    'changed_fields' => ['service_line_id' => $lineId, 'assessment_id' => $assessment->id, 'assessment_version' => $version],
                    'created_at' => now(),
                ]);

                return $assessment->load('actor:id,name');
            }, 3);
        } catch (QueryException $exception) {
            $existing = ServiceSpotAssessment::query()
                ->where('electronic_document_id', $candidate->id)
                ->where('idempotency_key', $input['idempotency_key'])
                ->first();
            if ($existing && hash_equals($existing->request_hash, $this->requestFingerprint($input))) {
                return $existing->load('actor:id,name');
            }
            if ($this->isUniqueViolation($exception)) {
                throw new HttpResponseException(response()->json(['code' => 'spot_assessment_conflict', 'message' => 'La evaluación cambió en otra sesión. Actualiza el historial antes de continuar.'], 409));
            }
            throw $exception;
        }
    }

    public function present(ServiceSpotAssessment $assessment, ElectronicDocument $document, ?OrderItem $line): array
    {
        $currentFingerprint = $line ? $this->fingerprint($this->operationSnapshot($document, (int) $line->id)) : null;

        return [
            'id' => (int) $assessment->id,
            'order_item_id' => (int) $assessment->order_item_id,
            'version' => (int) $assessment->version,
            'outcome' => $assessment->outcome,
            'rationale' => $assessment->rationale,
            'evidence_reference' => $assessment->evidence_reference,
            'operation_fingerprint' => $assessment->operation_fingerprint,
            'applicable_to_current_snapshot' => $currentFingerprint !== null && hash_equals($assessment->operation_fingerprint, $currentFingerprint),
            'actor' => $assessment->actor ? ['id' => (int) $assessment->actor->id, 'name' => $assessment->actor->name] : null,
            'created_at' => $assessment->created_at?->toISOString(),
        ];
    }

    private function operationSnapshot(ElectronicDocument $document, int $lineId): array
    {
        $line = collect(data_get($document->lines_snapshot, 'items', []))->firstWhere('order_item_id', $lineId);
        abort_unless(is_array($line), 409, 'No hay un snapshot de servicio suficiente para evaluar esta línea.');

        return [
            'document_type' => $document->document_type,
            'document_version' => (int) $document->version,
            'seller' => $document->seller_snapshot,
            'recipient' => $document->recipient_snapshot,
            'amounts' => $document->amounts_snapshot,
            'lines' => array_values(data_get($document->lines_snapshot, 'items', [])),
            'evaluated_line_id' => $lineId,
            'service_line' => $line,
        ];
    }

    private function snapshotIndex(ElectronicDocument $document, int $lineId): int
    {
        $index = collect(data_get($document->lines_snapshot, 'items', []))->search(fn ($line) => (int) ($line['order_item_id'] ?? 0) === $lineId);

        return $index === false ? -1 : (int) $index;
    }

    private function fingerprint(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function requestFingerprint(array $input): string
    {
        return $this->fingerprint([
            'outcome' => $input['outcome'],
            'rationale' => trim($input['rationale']),
            'evidence_reference' => filled($input['evidence_reference'] ?? null) ? trim($input['evidence_reference']) : null,
        ]);
    }

    private function authorizeBilling(User $actor): void
    {
        abort_unless($actor->is_active && $actor->isBilling(), 403, 'Solo Facturación activa puede registrar o consultar evaluaciones SPOT.');
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return ($exception->errorInfo[1] ?? null) === 1062
            || str_contains(strtolower($exception->getMessage()), 'unique constraint failed')
            || str_contains(strtolower($exception->getMessage()), 'duplicate entry');
    }
}
