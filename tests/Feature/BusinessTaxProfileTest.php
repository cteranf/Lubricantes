<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BusinessTaxProfileVersion;
use App\Models\User;
use App\Services\AuditSanitizer;
use App\Services\AuditService;
use App\Services\BusinessTaxProfileService;
use App\Support\AuditEventData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class BusinessTaxProfileTest extends TestCase
{
    private string $connectionName = 'business_tax_profile_feature_test';

    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalConnection = config('database.default');
        config(['database.connections.'.$this->connectionName => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        DB::purge($this->connectionName);
        DB::setDefaultConnection($this->connectionName);
        DB::connection()->statement('PRAGMA foreign_keys = ON');
        config(['app.timezone' => 'America/Lima']);
        CarbonImmutable::setTestNow('2026-12-01 10:00:00 America/Lima');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        DB::disconnect($this->connectionName);
        DB::purge($this->connectionName);
        DB::setDefaultConnection($this->originalConnection);
        parent::tearDown();
    }

    public function test_active_admin_can_register_a_declared_profile_without_enabling_tax_capabilities(): void
    {
        Sanctum::actingAs($this->admin());

        $this->getJson('/api/v1/admin/business-tax-profile')->assertOk()
            ->assertJsonPath('data.declaration_status', 'unconfigured')
            ->assertJsonPath('data.eligibility_status', 'not_assessed')
            ->assertJsonPath('data.effective_profile', null)
            ->assertJsonPath('data.current_version', 0)
            ->assertJsonPath('data.capabilities.regime_eligibility_assessed', false)
            ->assertJsonPath('data.capabilities.regime_enables_electronic_invoicing', false);

        $taxConfigurationBefore = DB::table('business_tax_configurations')->first();
        $response = $this->postJson('/api/v1/admin/business-tax-profile/versions', $this->payload());

        $response->assertCreated()
            ->assertJsonPath('data.declaration_status', 'declared')
            ->assertJsonPath('data.eligibility_status', 'pending_review')
            ->assertJsonPath('data.effective_profile.regime_code', 'rer')
            ->assertJsonPath('data.effective_profile.action', 'declared')
            ->assertJsonPath('data.version.reason_code', 'initial_declaration')
            ->assertJsonPath('data.version.actor.name', 'Admin tributario');

        $this->assertDatabaseHas('business_tax_profile_versions', [
            'version' => 1,
            'action' => 'declared',
            'regime_code' => 'rer',
            'effective_from' => '2026-11-01',
            'reason_code' => 'initial_declaration',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'business_tax_profile.version_created',
            'auditable_type' => 'business_tax_profile',
            'auditable_id' => (string) BusinessTaxProfileVersion::query()->value('id'),
            'actor_id' => $response->json('data.version.actor.id'),
        ]);
        $this->assertEquals($taxConfigurationBefore, DB::table('business_tax_configurations')->first());
        $this->assertSame(1, DB::table('business_tax_profile_versions')->count());
    }

    public function test_only_active_administrators_can_read_history_or_write_versions(): void
    {
        $payload = $this->payload();
        $this->getJson('/api/v1/admin/business-tax-profile')->assertUnauthorized();
        $this->postJson('/api/v1/admin/business-tax-profile/versions', $payload)->assertUnauthorized();

        foreach (['customer', 'treasury', 'billing'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role, 'is_active' => true]));
            $this->getJson('/api/v1/admin/business-tax-profile')->assertForbidden();
            $this->postJson('/api/v1/admin/business-tax-profile/versions', $payload)->assertForbidden();
        }

        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'is_active' => false]));
        $this->getJson('/api/v1/admin/business-tax-profile')->assertForbidden();
        $this->postJson('/api/v1/admin/business-tax-profile/versions', $payload)->assertForbidden();
        $this->assertSame(0, DB::table('business_tax_profile_versions')->count());
    }

    public function test_schedule_same_day_correction_withdrawal_and_effective_resolution_are_versioned(): void
    {
        Sanctum::actingAs($this->admin());
        $initial = $this->postJson('/api/v1/admin/business-tax-profile/versions', $this->payload())->assertCreated();
        $initialId = (int) $initial->json('data.version.id');

        $futureDate = '2026-12-10';
        $scheduled = $this->payload([
            'regime_code' => 'rmt',
            'effective_from' => $futureDate,
            'reason_code' => 'regime_change',
            'expected_version' => 1,
        ], '88888888-8888-4888-8888-888888888888');
        $this->postJson('/api/v1/admin/business-tax-profile/versions', $scheduled)->assertCreated()
            ->assertJsonPath('data.effective_profile.regime_code', 'rer')
            ->assertJsonPath('data.upcoming_event.regime_code', 'rmt');

        $correction = $this->payload([
            'regime_code' => 'general',
            'effective_from' => $futureDate,
            'reason_code' => 'correction',
            'expected_version' => 2,
        ], '77777777-7777-4777-8777-777777777777');
        $this->postJson('/api/v1/admin/business-tax-profile/versions', $correction)->assertCreated()
            ->assertJsonPath('data.upcoming_event.regime_code', 'general');

        $withdrawal = $this->payload([
            'action' => 'withdrawn',
            'regime_code' => null,
            'effective_from' => '2026-12-11',
            'reason_code' => 'withdrawal',
            'expected_version' => 3,
        ], '66666666-6666-4666-8666-666666666666');
        $this->postJson('/api/v1/admin/business-tax-profile/versions', $withdrawal)->assertCreated();

        $service = app(BusinessTaxProfileService::class);
        $this->assertSame($initialId, $service->resolve(CarbonImmutable::parse('2026-12-09', 'America/Lima'))?->id);
        $this->assertSame('general', $service->resolve(CarbonImmutable::parse('2026-12-10', 'America/Lima'))?->regime_code);
        $this->assertSame('withdrawn', $service->resolve(CarbonImmutable::parse('2026-12-11', 'America/Lima'))?->action);

        $this->getJson('/api/v1/admin/business-tax-profile?per_page=2')->assertOk()
            ->assertJsonPath('data.history.total', 4)
            ->assertJsonPath('data.history.per_page', 2)
            ->assertJsonPath('data.history.data.2', null);
        $this->assertDatabaseHas('business_tax_profile_versions', ['version' => 2, 'effective_from' => $futureDate]);
        $this->assertDatabaseHas('business_tax_profile_versions', ['version' => 3, 'effective_from' => $futureDate, 'regime_code' => 'general']);
    }

    public function test_validation_stale_version_and_idempotency_preserve_the_timeline(): void
    {
        Sanctum::actingAs($this->admin());
        $payload = $this->payload();
        $this->postJson('/api/v1/admin/business-tax-profile/versions', $payload)->assertCreated();
        $this->postJson('/api/v1/admin/business-tax-profile/versions', $payload)->assertOk()->assertJsonPath('data.replayed', true);

        $differentPayload = $this->payload(['regime_code' => 'rmt']);
        $this->postJson('/api/v1/admin/business-tax-profile/versions', $differentPayload)->assertStatus(409);

        $stale = $this->payload([
            'regime_code' => 'general',
            'effective_from' => '2026-12-02',
            'reason_code' => 'regime_change',
            'expected_version' => 0,
        ], '55555555-5555-4555-8555-555555555555');
        $this->postJson('/api/v1/admin/business-tax-profile/versions', $stale)->assertStatus(409);

        $past = $this->payload([
            'regime_code' => 'general',
            'effective_from' => '2026-11-30',
            'reason_code' => 'regime_change',
            'expected_version' => 1,
        ], '44444444-4444-4444-8444-444444444444');
        $this->postJson('/api/v1/admin/business-tax-profile/versions', $past)->assertUnprocessable()->assertJsonValidationErrors('effective_from');

        $unknown = $this->payload(['sunat_password' => 'never-accept-this']);
        $this->postJson('/api/v1/admin/business-tax-profile/versions', $unknown)->assertUnprocessable()->assertJsonValidationErrors('request');

        $missingRegime = $this->payload([
            'regime_code' => null,
            'idempotency_key' => '33333333-3333-4333-8333-333333333333',
        ]);
        $this->postJson('/api/v1/admin/business-tax-profile/versions', $missingRegime)
            ->assertUnprocessable()
            ->assertJsonPath('errors.regime_code.0', 'Selecciona un régimen tributario.');

        $this->assertSame(1, DB::table('business_tax_profile_versions')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'business_tax_profile.version_created')->count());
    }

    public function test_audit_failure_rolls_back_profile_version_and_control_version(): void
    {
        Sanctum::actingAs($this->admin());
        $brokenAudit = new class(new AuditSanitizer) extends AuditService
        {
            protected function persist(AuditEventData $event): AuditLog
            {
                throw new RuntimeException('Synthetic audit persistence failure.');
            }
        };
        $this->app->instance(AuditService::class, $brokenAudit);

        $this->withoutExceptionHandling();
        try {
            $this->postJson('/api/v1/admin/business-tax-profile/versions', $this->payload());
            $this->fail('The audit failure should abort the request.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic audit persistence failure.', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('business_tax_profile_versions')->count());
        $this->assertSame(0, DB::table('business_tax_profile_controls')->value('current_version'));
    }

    public function test_profile_migration_refuses_to_drop_history_and_can_rollback_when_empty(): void
    {
        Sanctum::actingAs($this->admin());
        $this->postJson('/api/v1/admin/business-tax-profile/versions', $this->payload())->assertCreated();
        $migration = require database_path('migrations/2026_12_01_000000_create_business_tax_profile_versions_tables.php');

        try {
            $migration->down();
            $this->fail('The migration must protect a nonempty profile history.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('deben conservarse', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('business_tax_profile_versions'));
        $this->assertSame(1, DB::table('business_tax_profile_versions')->count());

        DB::table('business_tax_profile_versions')->delete();
        $migration->down();
        $this->assertFalse(Schema::hasTable('business_tax_profile_versions'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('business_tax_profile_versions'));
        $this->assertSame(0, DB::table('business_tax_profile_controls')->value('current_version'));
    }

    private function admin(): User
    {
        return User::factory()->create(['name' => 'Admin tributario', 'role' => 'admin', 'is_active' => true]);
    }

    private function payload(array $overrides = [], string $key = '99999999-9999-4999-8999-999999999999'): array
    {
        return array_replace([
            'action' => 'declared',
            'regime_code' => 'rer',
            'effective_from' => '2026-11-01',
            'reason_code' => 'initial_declaration',
            'expected_version' => 0,
            'idempotency_key' => $key,
        ], $overrides);
    }
}
