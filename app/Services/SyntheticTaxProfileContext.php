<?php

namespace App\Services;

use App\Models\ElectronicDocument;
use App\Models\ElectronicReceiptSummary;
use App\Models\Order;

/** Immutable marker and fail-closed policy for synthetic QA tax profile snapshots. */
class SyntheticTaxProfileContext
{
    public const CONTEXT = 'synthetic_qa';

    public const LABEL = 'ESCENARIO SINTÉTICO QA — NO ES DECLARACIÓN TRIBUTARIA REAL';

    public function isSyntheticSnapshot(?array $snapshot): bool
    {
        return ($snapshot['profile_context'] ?? null) === self::CONTEXT;
    }

    public function isSyntheticDocument(ElectronicDocument $document, ?Order $order = null): bool
    {
        return $this->isSyntheticSnapshot(data_get($document->amounts_snapshot, 'tax_profile_snapshot'))
            || $this->isSyntheticSnapshot($order?->tax_profile_snapshot);
    }

    public function assertRegistrationAllowed(): void
    {
        abort_unless($this->stagingLocalOnly(), 409,
            'El contexto synthetic_qa solo se puede registrar en staging con generación local-only activa.');
    }

    public function assertLocalGenerationAllowed(?array $snapshot): void
    {
        abort_unless(! $this->isSyntheticSnapshot($snapshot) || $this->stagingLocalOnly(), 409,
            'Este perfil sintético solo puede generar documentos en staging con modo local-only activo.');
    }

    public function allowsLocalGeneration(?array $snapshot): bool
    {
        return ! $this->isSyntheticSnapshot($snapshot) || $this->stagingLocalOnly();
    }

    public function assertDocumentLocalGenerationAllowed(ElectronicDocument $document, ?Order $order = null): void
    {
        abort_unless(! $this->isSyntheticDocument($document, $order) || $this->stagingLocalOnly(), 409,
            'Este documento usa un perfil sintético y solo puede generarse en staging con modo local-only activo.');
    }

    public function allowsDocumentLocalGeneration(ElectronicDocument $document, ?Order $order = null): bool
    {
        return ! $this->isSyntheticDocument($document, $order) || $this->stagingLocalOnly();
    }

    public function assertExternalUseAllowed(?array $snapshot): void
    {
        abort_unless(! $this->isSyntheticSnapshot($snapshot), 409,
            'Los documentos con perfil synthetic_qa no pueden transportarse, consultarse ni incluirse en resúmenes externos.');
    }

    public function summaryContainsSynthetic(ElectronicReceiptSummary $summary): bool
    {
        foreach (data_get($summary->snapshot, 'documents', []) as $document) {
            if ($this->isSyntheticSnapshot(data_get($document, 'amounts_snapshot.tax_profile_snapshot'))) {
                return true;
            }
        }

        return false;
    }

    public function assertSummaryExternalUseAllowed(ElectronicReceiptSummary $summary): void
    {
        abort_unless(! $this->summaryContainsSynthetic($summary), 409,
            'Un resumen que contiene documentos con perfil synthetic_qa no puede transportarse ni consultarse externamente.');
    }

    public function assertDocumentExternalUseAllowed(ElectronicDocument $document, ?Order $order = null): void
    {
        abort_unless(! $this->isSyntheticDocument($document, $order), 409,
            'Los documentos con perfil synthetic_qa no pueden transportarse, consultarse ni incluirse en resúmenes externos.');
    }

    private function stagingLocalOnly(): bool
    {
        return app()->environment('staging') && (bool) config('electronic_invoicing.local_only', false);
    }
}
