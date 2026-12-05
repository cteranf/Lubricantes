<?php

namespace App\Services;

use App\Models\ElectronicDocument;
use App\Models\ElectronicDocumentEvent;
use App\Models\ElectronicDocumentSpotAssessment;
use App\Models\ServiceSpotAssessment;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

class ElectronicDocumentSpotAssessmentService
{
    public function list(ElectronicDocument $candidate, User $actor): array
    {
        $this->authorizeBilling($actor);
        $document = $candidate->loadMissing('order.items');
        $latest = ElectronicDocumentSpotAssessment::query()
            ->where('electronic_document_id', $document->id)
            ->with('actor:id,name')->orderByDesc('version')->get();
        $current = $latest->first();
        $fingerprint = $this->currentFingerprint($document);

        return [
            'status' => ! $current ? 'absent' : (hash_equals($current->operation_fingerprint, $fingerprint) ? 'current' : 'stale'),
            'latest' => $current ? $this->present($current, $fingerprint) : null,
            'history' => $latest->map(fn (ElectronicDocumentSpotAssessment $assessment): array => $this->present($assessment, $fingerprint))->all(),
        ];
    }

    public function assess(ElectronicDocument $candidate, User $actor, array $input): ElectronicDocumentSpotAssessment
    {
        $this->authorizeBilling($actor);
        $connection = DB::connection($candidate->getConnectionName());

        try {
            return $connection->transaction(function () use ($candidate, $actor, $input): ElectronicDocumentSpotAssessment {
                // Lock order: document first, matching draft edits and line-level assessments.
                $document = ElectronicDocument::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
                abort_unless($document->status === 'draft' && $document->series === null && $document->document_number === null
                    && ! $document->attempts()->exists(), 409, 'La evaluación solo puede registrarse para un borrador fiscal sin numeración ni intentos.');

                $requestHash = $this->requestFingerprint($input);
                $existing = ElectronicDocumentSpotAssessment::query()
                    ->where('electronic_document_id', $document->id)->where('idempotency_key', $input['idempotency_key'])->first();
                if ($existing) {
                    abort_unless(hash_equals($existing->request_hash, $requestHash), 409, 'La clave de reintento ya se utilizó con otros datos.');

                    return $existing->load('actor:id,name');
                }

                abort_unless((int) $document->version === (int) $input['document_version'], 409, 'El borrador cambió. Carga sus snapshots vigentes antes de evaluar.');
                $snapshot = $this->snapshot($document);
                $references = $this->lineAssessmentReferences($document);
                $fingerprint = $this->operationFingerprint($snapshot, $references);
                $version = (int) ElectronicDocumentSpotAssessment::query()->where('electronic_document_id', $document->id)->max('version') + 1;
                $assessment = ElectronicDocumentSpotAssessment::query()->create([
                    'electronic_document_id' => $document->id,
                    'version' => $version,
                    'document_version' => (int) $document->version,
                    'idempotency_key' => $input['idempotency_key'],
                    'request_hash' => $requestHash,
                    'operation_fingerprint' => $fingerprint,
                    'operation_snapshot' => $snapshot,
                    'line_assessment_references' => $references,
                    'outcome' => $input['outcome'],
                    'facts_considered' => trim($input['facts_considered']),
                    'rationale' => trim($input['rationale']),
                    'evidence_reference' => filled($input['evidence_reference'] ?? null) ? trim($input['evidence_reference']) : null,
                    'actor_id' => $actor->id,
                    'created_at' => now(),
                ]);
                ElectronicDocumentEvent::query()->create([
                    'electronic_document_id' => $document->id,
                    'actor_id' => $actor->id,
                    'event_type' => 'document_spot_assessed',
                    'version_from' => $document->version,
                    'version_to' => $document->version,
                    'changed_fields' => ['assessment_id' => $assessment->id, 'assessment_version' => $version],
                    'created_at' => now(),
                ]);

                return $assessment->load('actor:id,name');
            }, 3);
        } catch (QueryException $exception) {
            $existing = ElectronicDocumentSpotAssessment::query()
                ->where('electronic_document_id', $candidate->id)->where('idempotency_key', $input['idempotency_key'])->first();
            if ($existing && hash_equals($existing->request_hash, $this->requestFingerprint($input))) {
                return $existing->load('actor:id,name');
            }
            if ($this->isUniqueViolation($exception)) {
                throw new HttpResponseException(response()->json(['code' => 'document_spot_assessment_conflict', 'message' => 'La evaluación cambió en otra sesión. Actualiza el historial antes de continuar.'], 409));
            }
            throw $exception;
        }
    }

    public function present(ElectronicDocumentSpotAssessment $assessment, string $currentFingerprint): array
    {
        return [
            'id' => (int) $assessment->id,
            'version' => (int) $assessment->version,
            'document_version' => (int) $assessment->document_version,
            'outcome' => $assessment->outcome,
            'facts_considered' => $assessment->facts_considered,
            'rationale' => $assessment->rationale,
            'evidence_reference' => $assessment->evidence_reference,
            'operation_fingerprint' => $assessment->operation_fingerprint,
            'line_assessment_references' => $assessment->line_assessment_references,
            'applicable_to_current_snapshot' => hash_equals($assessment->operation_fingerprint, $currentFingerprint),
            'actor' => $assessment->actor ? ['id' => (int) $assessment->actor->id, 'name' => $assessment->actor->name] : null,
            'created_at' => $assessment->created_at?->toISOString(),
        ];
    }

    public function currentFingerprint(ElectronicDocument $document): string
    {
        return $this->operationFingerprint($this->snapshot($document), $this->lineAssessmentReferences($document));
    }

    private function snapshot(ElectronicDocument $document): array
    {
        return $this->canonical([
            'schema_version' => 1,
            'document_type' => $document->document_type,
            'currency' => $document->currency,
            'seller' => $this->withoutMetadata($document->seller_snapshot ?? []),
            'recipient' => $this->withoutMetadata($document->recipient_snapshot ?? []),
            'lines' => array_values(array_map(fn (array $line): array => $this->withoutMetadata($line), data_get($document->lines_snapshot, 'items', []))),
            'amounts' => $this->withoutMetadata($document->amounts_snapshot ?? []),
        ]);
    }

    private function lineAssessmentReferences(ElectronicDocument $document): array
    {
        $serviceLineIds = collect(data_get($document->lines_snapshot, 'items', []))
            ->filter(fn (array $line): bool => ($line['line_type'] ?? 'product') === 'service' && isset($line['order_item_id']))
            ->pluck('order_item_id')->map(fn ($id): int => (int) $id)->unique()->sort()->values();
        if ($serviceLineIds->isEmpty()) {
            return [];
        }

        $latest = ServiceSpotAssessment::query()
            ->where('electronic_document_id', $document->id)->whereIn('order_item_id', $serviceLineIds)
            ->orderBy('order_item_id')->orderByDesc('version')->get()
            ->unique('order_item_id')->keyBy('order_item_id');

        $lineAssessmentService = app(ServiceSpotAssessmentService::class);

        return $serviceLineIds->map(function (int $lineId) use ($latest, $document, $lineAssessmentService): array {
            $assessment = $latest->get($lineId);
            $currentFingerprint = $lineAssessmentService->currentFingerprint($document, $lineId);

            return [
                'order_item_id' => $lineId,
                'assessment_id' => $assessment?->id ? (int) $assessment->id : null,
                'version' => $assessment?->version ? (int) $assessment->version : null,
                'outcome' => $assessment?->outcome,
                'operation_fingerprint' => $assessment?->operation_fingerprint,
                'applicable_to_current_snapshot' => $assessment !== null && $currentFingerprint !== '' && hash_equals($assessment->operation_fingerprint, $currentFingerprint),
            ];
        })->all();
    }

    private function withoutMetadata(array $value): array
    {
        $clean = [];
        foreach ($value as $key => $item) {
            if (in_array($key, ['source', 'missing_fields'], true)) {
                continue;
            }
            $clean[$key] = is_array($item) ? $this->withoutMetadata($item) : $item;
        }

        return $clean;
    }

    private function canonical(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = array_is_list($item) ? array_map(fn ($entry) => is_array($entry) ? $this->canonical($entry) : $entry, $item) : $this->canonical($item);
            }
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    private function fingerprint(array $value): string
    {
        return hash('sha256', json_encode($this->canonical($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function operationFingerprint(array $snapshot, array $references): string
    {
        $stableReferences = array_map(static function (array $reference): array {
            unset($reference['applicable_to_current_snapshot']);

            return $reference;
        }, $references);

        return $this->fingerprint(['operation' => $snapshot, 'line_assessment_references' => $stableReferences]);
    }

    private function requestFingerprint(array $input): string
    {
        return $this->fingerprint([
            'outcome' => $input['outcome'],
            'facts_considered' => trim($input['facts_considered']),
            'rationale' => trim($input['rationale']),
            'evidence_reference' => filled($input['evidence_reference'] ?? null) ? trim($input['evidence_reference']) : null,
        ]);
    }

    private function authorizeBilling(User $actor): void
    {
        abort_unless($actor->is_active && $actor->isBilling(), 403, 'Solo Facturación activa puede consultar o registrar evaluaciones SPOT de operación.');
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return ($exception->errorInfo[1] ?? null) === 1062
            || str_contains(strtolower($exception->getMessage()), 'unique constraint failed')
            || str_contains(strtolower($exception->getMessage()), 'duplicate entry');
    }
}
