<?php

namespace App\Services;

/** Central policy for local QA generation and fail-closed external transport. */
class ElectronicInvoicingMode
{
    public function localOnlyEnabled(): bool
    {
        return (bool) config('electronic_invoicing.local_only', false);
    }

    public function stagingLocalOnly(): bool
    {
        return app()->environment('staging') && $this->localOnlyEnabled();
    }

    public function allowsLocalGeneration(): bool
    {
        return app()->environment('local', 'testing') || $this->stagingLocalOnly();
    }

    public function allowsLocalSimulation(): bool
    {
        return app()->environment('local', 'testing') || $this->stagingLocalOnly();
    }

    /** A mistakenly enabled local-only flag always wins over external switches. */
    public function blocksExternalTransport(): bool
    {
        return $this->localOnlyEnabled();
    }
}
