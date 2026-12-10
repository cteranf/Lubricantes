<?php

namespace App\Services;

use App\Models\BusinessTaxProfileControl;
use Carbon\CarbonImmutable;

class OrderTaxProfileSnapshotService
{
    public function __construct(private BusinessTaxProfileService $profiles) {}

    /**
     * Resolve a profile identity for quote fingerprints. The timestamp itself is
     * deliberately omitted: only a change in the effective profile invalidates
     * an accepted quote.
     */
    public function quoteIdentity(?CarbonImmutable $instant = null): array
    {
        return $this->identity($this->resolve($instant, false));
    }

    /**
     * Resolve and optionally serialize against a concurrent profile version
     * write. Call with $lock=true only inside the sale transaction.
     */
    public function resolveForOperation(?CarbonImmutable $instant = null, bool $lock = false): array
    {
        return $this->resolve($instant, $lock);
    }

    public function identity(array $snapshot): array
    {
        return [
            'declaration_status' => $snapshot['declaration_status'],
            'eligibility_status' => $snapshot['eligibility_status'],
            'version_id' => $snapshot['version_id'],
            'version' => $snapshot['version'],
            'action' => $snapshot['action'],
            'regime_code' => $snapshot['regime_code'],
            'effective_from' => $snapshot['effective_from'],
            'profile_context' => $snapshot['profile_context'] ?? null,
            'profile_context_label' => $snapshot['profile_context_label'] ?? null,
        ];
    }

    private function resolve(?CarbonImmutable $instant, bool $lock): array
    {
        $timezone = (string) config('app.timezone', 'UTC');
        if ($lock) {
            BusinessTaxProfileControl::query()
                ->whereKey(BusinessTaxProfileControl::SINGLETON_KEY)
                ->lockForUpdate()
                ->firstOrFail();
        }

        // Capture the operation instant after the serialization lock so a wait
        // across an effective-date boundary resolves the profile actually in force.
        $operationAtUtc = $instant?->setTimezone('UTC') ?? CarbonImmutable::now('UTC');
        $operationAtLocal = $operationAtUtc->setTimezone($timezone);

        $version = $this->profiles->resolve($operationAtLocal);
        $declared = $version?->action === 'declared';
        $withdrawn = $version?->action === 'withdrawn';

        return [
            'schema_version' => 1,
            'declaration_status' => $version === null ? 'unconfigured' : ($withdrawn ? 'withdrawn' : 'declared'),
            'eligibility_status' => $declared ? 'pending_review' : 'not_assessed',
            'version_id' => $version ? (int) $version->id : null,
            'version' => $version ? (int) $version->version : null,
            'action' => $version?->action,
            'regime_code' => $declared ? $version->regime_code : null,
            'effective_from' => $version?->effective_from?->format('Y-m-d'),
            'profile_context' => $version?->profile_context,
            'profile_context_label' => $version?->profile_context_label,
            'operation_at' => $operationAtLocal->format('Y-m-d\TH:i:s.uP'),
            'operation_date' => $operationAtLocal->toDateString(),
            'timezone' => $timezone,
            'resolved_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.uP'),
        ];
    }
}
