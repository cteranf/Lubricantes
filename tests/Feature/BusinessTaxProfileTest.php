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
use Illuminate\Database\QueryException;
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

    public function test_synthetic_qa_context_is_guarded_versioned_audited_and_part_of_idempotency(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'staging');
        config(['electronic_invoicing.local_only' => true]);
        Sanctum::actingAs($this->admin());
        $payload = $this->payload(['regime_code' => 'rmt', 'profile_context' => 'synthetic_qa']);

        $created = $this->postJson('/api/v1/admin/business-tax-profile/versions', $payload)
            ->assertCreated()
            ->assertJsonPath('data.version.profile_context', 'synthetic_qa')
            ->assertJsonPath('data.version.profile_context_label', 'ESCENARIO SINTÉTICO QA — NO ES DECLARACIÓN TRIBUTARIA REAL')
            ->assertJsonPath('data.effective_profile.profile_context', 'synthetic_qa')
            ->assertJsonPath('data.effective_profile.eligibility_status', 'pending_review');

        $versionId = (int) $created->json('data.version.id');
        $this->assertDatabaseHas('business_tax_profile_versions', [
            'id' => $versionId, 'regime_code' => 'rmt', 'profile_context' => 'synthetic_qa',
            'profile_context_label' => 'ESCENARIO SINTÉTICO QA — NO ES DECLARACIÓN TRIBUTARIA REAL',
        ]);
        $audit = AuditLog::query()->where('auditable_id', (string) $versionId)->firstOrFail();
        $metadata = is_array($audit->metadata) ? $audit->metadata : json_decode((string) $audit->metadata, true);
        $this->assertSame('synthetic_qa', $metadata['context']);
        $this->assertSame('ESCENARIO SINTÉTICO QA — NO ES DECLARACIÓN TRIBUTARIA REAL', $metadata['context_label']);

        $this->postJson('/api/v1/admin/business-tax-profile/versions', $payload)
            ->assertOk()->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.version.profile_context', 'synthetic_qa');
        $this->postJson('/api/v1/admin/business-tax-profile/versions', array_replace($payload, ['profile_context' => null]))
            ->assertStatus(409);
        $this->assertSame(1, DB::table('business_tax_profile_versions')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'business_tax_profile.version_created')->count());
    }

    public function test_synthetic_qa_context_rejects_non_staging_or_disabled_local_only_without_writes(): void
    {
        Sanctum::actingAs($this->admin());
        config(['electronic_invoicing.local_only' => true]);
        $payload = $this->payload(['profile_context' => 'synthetic_qa']);
        $this->postJson('/api/v1/admin/business-tax-profile/versions', $payload)
            ->assertStatus(409);
        $this->assertSame(0, DB::table('business_tax_profile_versions')->count());

        $this->app->detectEnvironment(static fn (): string => 'staging');
        config(['electronic_invoicing.local_only' => false]);
        $this->postJson('/api/v1/admin/business-tax-profile/versions', $payload)
            ->assertStatus(409);
        $this->assertSame(0, DB::table('business_tax_profile_versions')->count());
    }

    public function test_only_active_administrators_can_read_history_or_write_versions(): void
    {
        $payload = $this->payload(['profile_context' => 'synthetic_qa']);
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

    public function test_synthetic_context_migration_rollback_refuses_to_drop_qa_marker(): void
    {
        $this->postJson('/api/v1/admin/business-tax-profile/versions', $this->payload())->assertUnauthorized();
        $migration = require database_path('migrations/2026_12_09_000000_add_context_to_business_tax_profile_versions.php');
        DB::table('business_tax_profile_versions')->insert([
            'version' => 1, 'action' => 'declared', 'regime_code' => 'rmt', 'effective_from' => '2026-12-01',
            'reason_code' => 'initial_declaration', 'profile_context' => 'synthetic_qa',
            'profile_context_label' => 'ESCENARIO SINTÉTICO QA — NO ES DECLARACIÓN TRIBUTARIA REAL',
            'idempotency_key' => '11111111-1111-4111-8111-111111111111', 'request_hash' => str_repeat('a', 64),
            'actor_id' => $this->admin()->id, 'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            $migration->down();
            $this->fail('The rollback must preserve synthetic profile history.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('deben conservarse', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('business_tax_profile_versions', 'profile_context'));
        $this->assertSame('synthetic_qa', DB::table('business_tax_profile_versions')->value('profile_context'));
    }

    public function test_context_migration_can_rollback_empty_schema_and_be_reapplied(): void
    {
        $migration = require database_path('migrations/2026_12_09_000000_add_context_to_business_tax_profile_versions.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('business_tax_profile_versions', 'profile_context'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('business_tax_profile_versions', 'profile_context'));
        $this->assertTrue(Schema::hasColumn('business_tax_profile_versions', 'profile_context_label'));
    }

    public function test_database_rejects_incompatible_profile_context_and_label_on_insert_and_update(): void
    {
        $actor = $this->admin();
        $base = [
            'version' => 1, 'action' => 'declared', 'regime_code' => 'rmt', 'effective_from' => '2026-12-01',
            'reason_code' => 'initial_declaration', 'profile_context' => null, 'profile_context_label' => null,
            'idempotency_key' => '13000000-0000-4000-8000-000000000001', 'request_hash' => str_repeat('a', 64),
            'actor_id' => $actor->id, 'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ];
        $id = DB::table('business_tax_profile_versions')->insertGetId($base);
        $invalidPairs = [
            ['profile_context' => 'other', 'profile_context_label' => 'ESCENARIO SINTÉTICO QA — NO ES DECLARACIÓN TRIBUTARIA REAL'],
            ['profile_context' => 'SYNTHETIC_QA', 'profile_context_label' => 'ESCENARIO SINTÉTICO QA — NO ES DECLARACIÓN TRIBUTARIA REAL'],
            ['profile_context' => 'synthetic_qa', 'profile_context_label' => 'Etiqueta no autorizada'],
            ['profile_context' => 'synthetic_qa', 'profile_context_label' => 'escenario sintético QA — NO ES DECLARACIÓN TRIBUTARIA REAL'],
            ['profile_context' => null, 'profile_context_label' => 'ESCENARIO SINTÉTICO QA — NO ES DECLARACIÓN TRIBUTARIA REAL'],
            ['profile_context' => 'synthetic_qa', 'profile_context_label' => null],
        ];

        foreach ($invalidPairs as $index => $pair) {
            try {
                DB::table('business_tax_profile_versions')->insert(array_merge($base, $pair, [
                    'version' => $index + 2,
                    'idempotency_key' => sprintf('13000000-0000-4000-8000-%012d', $index + 2),
                    'request_hash' => str_repeat(chr(98 + $index), 64),
                ]));
                $this->fail('The database must reject an incompatible context/label pair on insert.');
            } catch (QueryException) {
                $this->assertDatabaseCount('business_tax_profile_versions', 1);
            }

            try {
                DB::table('business_tax_profile_versions')->where('id', $id)->update($pair);
                $this->fail('The database must reject an incompatible context/label pair on update.');
            } catch (QueryException) {
                $this->assertDatabaseHas('business_tax_profile_versions', [
                    'id' => $id, 'profile_context' => null, 'profile_context_label' => null,
                ]);
            }
        }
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
