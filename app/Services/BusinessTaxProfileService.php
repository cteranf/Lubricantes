<?php

namespace App\Services;

use App\Models\BusinessTaxProfileControl;
use App\Models\BusinessTaxProfileVersion;
use App\Models\User;
use App\Support\AuditEventContract;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BusinessTaxProfileService
{
    public function __construct(private AuditService $audit) {}

    public function present(?CarbonImmutable $date = null): array
    {
        $timezone = (string) config('app.timezone', 'UTC');
        $date ??= CarbonImmutable::today($timezone);
        $effective = $this->resolve($date);
        $upcoming = BusinessTaxProfileVersion::query()
            ->whereDate('effective_from', '>', $date->toDateString())
            ->orderBy('effective_from')
            ->orderByDesc('version')
            ->first();

        return [
            'declaration_status' => $effective === null ? 'unconfigured' : ($effective->action === 'withdrawn' ? 'withdrawn' : 'declared'),
            'eligibility_status' => $effective?->action === 'declared' ? 'pending_review' : 'not_assessed',
            'effective_profile' => $effective?->action === 'declared' ? $this->versionResource($effective) : null,
            'effective_event' => $effective ? $this->versionResource($effective) : null,
            'upcoming_event' => $upcoming ? $this->versionResource($upcoming) : null,
            'current_version' => (int) (BusinessTaxProfileControl::query()->find(BusinessTaxProfileControl::SINGLETON_KEY)?->current_version ?? 0),
            'business_timezone' => $timezone,
            'capabilities' => [
                'regime_eligibility_assessed' => false,
                'regime_changes_tax_calculation' => false,
                'regime_enables_electronic_invoicing' => false,
            ],
        ];
    }

    public function history(int $perPage = 10): LengthAwarePaginator
    {
        return BusinessTaxProfileVersion::query()
            ->select('business_tax_profile_versions.*')
            ->selectSub(function ($query): void {
                $query->from('business_tax_profile_versions as next_profile_version')
                    ->selectRaw('MIN(next_profile_version.effective_from)')
                    ->whereColumn('next_profile_version.effective_from', '>', 'business_tax_profile_versions.effective_from');
            }, 'timeline_next_date')
            ->selectSub(function ($query): void {
                $query->from('business_tax_profile_versions as same_day_profile_version')
                    ->selectRaw('MAX(same_day_profile_version.version)')
                    ->whereColumn('same_day_profile_version.effective_from', 'business_tax_profile_versions.effective_from');
            }, 'timeline_latest_same_day_version')
            ->with('actor:id,name')
            ->orderByDesc('version')
            ->paginate(min(max($perPage, 1), 50));
    }

    public function resolve(CarbonImmutable $date): ?BusinessTaxProfileVersion
    {
        $timezone = (string) config('app.timezone', 'UTC');

        return BusinessTaxProfileVersion::query()
            ->with('actor:id,name')
            ->whereDate('effective_from', '<=', $date->setTimezone($timezone)->toDateString())
            ->orderByDesc('effective_from')
            ->orderByDesc('version')
            ->first();
    }

    public function record(array $input, User $actor): array
    {
        $timezone = (string) config('app.timezone', 'UTC');
        $effectiveDate = CarbonImmutable::createFromFormat('!Y-m-d', $input['effective_from'], $timezone);
        $canonical = [
            'action' => $input['action'],
            'regime_code' => $input['regime_code'] ?? null,
            'effective_from' => $effectiveDate->toDateString(),
            'reason_code' => $input['reason_code'],
            'profile_context' => $input['profile_context'] ?? null,
            'expected_version' => (int) $input['expected_version'],
        ];
        if ($canonical['profile_context'] === SyntheticTaxProfileContext::CONTEXT) {
            app(SyntheticTaxProfileContext::class)->assertRegistrationAllowed();
        }
        $canonical['profile_context_label'] = $canonical['profile_context'] === SyntheticTaxProfileContext::CONTEXT
            ? SyntheticTaxProfileContext::LABEL
            : null;
        $requestHash = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
        $connection = DB::connection((new BusinessTaxProfileControl)->getConnectionName());

        return $connection->transaction(function () use ($actor, $canonical, $effectiveDate, $input, $requestHash): array {
            $control = BusinessTaxProfileControl::query()->lockForUpdate()->findOrFail(BusinessTaxProfileControl::SINGLETON_KEY);
            $existing = BusinessTaxProfileVersion::query()->where('idempotency_key', $input['idempotency_key'])->first();
            if ($existing) {
                abort_unless(hash_equals($existing->request_hash, $requestHash), 409, 'La clave de solicitud ya se utilizó con otros datos.');

                return ['version' => $existing, 'replayed' => true];
            }

            abort_if((int) $control->current_version !== (int) $canonical['expected_version'], 409, 'El perfil tributario cambió. Recarga el historial antes de guardar.');

            $latest = BusinessTaxProfileVersion::query()->orderByDesc('version')->first();
            $today = CarbonImmutable::today((string) config('app.timezone', 'UTC'));
            if ($latest === null) {
                if ($canonical['action'] !== 'declared' || $canonical['reason_code'] !== 'initial_declaration') {
                    throw ValidationException::withMessages(['reason_code' => ['La primera versión debe ser la declaración inicial.']]);
                }
            } else {
                if ($effectiveDate->lessThan($today) || $effectiveDate->lessThan($latest->effective_from->startOfDay())) {
                    throw ValidationException::withMessages(['effective_from' => ['Las nuevas versiones deben ser efectivas desde hoy o una fecha posterior, y no antes del último evento.']]);
                }
                if ($canonical['reason_code'] === 'initial_declaration') {
                    throw ValidationException::withMessages(['reason_code' => ['La declaración inicial ya fue registrada.']]);
                }
            }

            if (($canonical['action'] === 'withdrawn') !== ($canonical['reason_code'] === 'withdrawal')) {
                throw ValidationException::withMessages(['reason_code' => ['El motivo debe corresponder a la acción seleccionada.']]);
            }
            if ($canonical['action'] === 'withdrawn' && $latest?->action === 'withdrawn') {
                throw ValidationException::withMessages(['action' => ['Ya existe un retiro vigente o programado para esa línea temporal.']]);
            }
            if ($canonical['action'] === 'declared' && ! in_array($canonical['regime_code'], BusinessTaxProfileVersion::REGIMES, true)) {
                throw ValidationException::withMessages(['regime_code' => ['Selecciona un régimen válido.']]);
            }

            $version = BusinessTaxProfileVersion::query()->create([
                'version' => (int) $control->current_version + 1,
                'action' => $canonical['action'],
                'regime_code' => $canonical['action'] === 'declared' ? $canonical['regime_code'] : null,
                'effective_from' => $canonical['effective_from'],
                'reason_code' => $canonical['reason_code'],
                'profile_context' => $canonical['profile_context'],
                'profile_context_label' => $canonical['profile_context_label'],
                'idempotency_key' => $input['idempotency_key'],
                'request_hash' => $requestHash,
                'actor_id' => $actor->id,
                'recorded_at' => now('UTC'),
            ]);

            $control->current_version = $version->version;
            $control->save();

            $this->audit->recordUser(
                AuditEventContract::BUSINESS_TAX_PROFILE_VERSION_CREATED,
                $actor,
                AuditEventContract::RESULT_SUCCEEDED,
                auditableType: 'business_tax_profile',
                auditableId: (string) $version->id,
                metadata: [
                    'version' => (int) $version->version,
                    'event_type' => $version->action,
                    'regime_code' => $version->regime_code,
                    'effective_from' => $version->effective_from->format('Y-m-d'),
                    'reason_code' => $version->reason_code,
                    'context' => $version->profile_context,
                    'context_label' => $version->profile_context_label,
                ],
            );

            return ['version' => $version->load('actor:id,name'), 'replayed' => false];
        });
    }

    public function versionResource(BusinessTaxProfileVersion $version): array
    {
        $today = CarbonImmutable::today((string) config('app.timezone', 'UTC'))->toDateString();
        $hasTimelineProjection = array_key_exists('timeline_next_date', $version->getAttributes());
        $nextDate = $hasTimelineProjection
            ? $version->getAttribute('timeline_next_date')
            : BusinessTaxProfileVersion::query()
                ->whereDate('effective_from', '>', $version->effective_from->toDateString())
                ->orderBy('effective_from')
                ->value('effective_from');
        $latestSameDayVersion = array_key_exists('timeline_latest_same_day_version', $version->getAttributes())
            ? (int) $version->getAttribute('timeline_latest_same_day_version')
            : (int) BusinessTaxProfileVersion::query()
                ->whereDate('effective_from', $version->effective_from->toDateString())
                ->max('version');
        $sameDateNewer = $latestSameDayVersion > $version->version;
        $ended = $nextDate !== null && CarbonImmutable::parse($nextDate)->lessThanOrEqualTo(CarbonImmutable::parse($today));

        return [
            'id' => (int) $version->id,
            'version' => (int) $version->version,
            'action' => $version->action,
            'regime_code' => $version->regime_code,
            'effective_from' => $version->effective_from->format('Y-m-d'),
            'effective_until' => $nextDate ? CarbonImmutable::parse($nextDate)->subDay()->toDateString() : null,
            'reason_code' => $version->reason_code,
            'profile_context' => $version->profile_context,
            'profile_context_label' => $version->profile_context_label,
            'recorded_at' => $version->recorded_at?->toISOString(),
            'actor' => $version->relationLoaded('actor') && $version->actor ? ['id' => (int) $version->actor->id, 'name' => $version->actor->name] : null,
            'status' => $sameDateNewer || $ended ? 'superseded' : ($version->effective_from->toDateString() > $today ? 'scheduled' : ($version->action === 'withdrawn' ? 'withdrawn' : 'effective')),
            'eligibility_status' => $version->action === 'declared' ? 'pending_review' : 'not_assessed',
        ];
    }
}
