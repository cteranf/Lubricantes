<?php

namespace Tests\Feature;

use App\Models\CatalogService;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ServiceCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_admin_can_create_read_update_and_change_service_status_without_inventory_effects(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $inventoryBefore = $this->inventoryCounts();

        $created = $this->postJson('/api/v1/admin/services', [
            'code' => '  oil-change-01 ',
            'name' => 'Cambio de aceite',
            'description' => 'Servicio preventivo',
            'price' => '125.90',
            'estimated_duration_minutes' => 45,
            'tax_affectation' => '10',
            'unit_code' => 'ZZ',
            'quantity_nature' => 'quantifiable',
        ])->assertCreated()
            ->assertJsonPath('code', 'OIL-CHANGE-01')
            ->assertJsonPath('price', '125.90')
            ->assertJsonPath('currency', 'PEN')
            ->assertJsonPath('estimated_duration_minutes', 45)
            ->assertJsonPath('tax_affectation', '10')
            ->assertJsonPath('unit_code', 'ZZ')
            ->assertJsonPath('quantity_nature', 'quantifiable')
            ->assertJsonPath('is_active', true);

        $id = $created->json('id');
        $this->getJson('/api/v1/admin/services/'.$id)->assertOk()->assertJsonPath('name', 'Cambio de aceite');

        $this->putJson('/api/v1/admin/services/'.$id, [
            'code' => 'oil-change-01',
            'name' => 'Cambio de aceite y filtro',
            'description' => null,
            'price' => '149.50',
            'estimated_duration_minutes' => null,
            'tax_affectation' => null,
            'is_active' => true,
        ])->assertOk()->assertJsonPath('price', '149.50')->assertJsonPath('tax_affectation', null);

        $this->patchJson('/api/v1/admin/services/'.$id.'/status', ['is_active' => false])
            ->assertOk()->assertJsonPath('is_active', false);
        $this->patchJson('/api/v1/admin/services/'.$id.'/status', ['is_active' => true])
            ->assertOk()->assertJsonPath('is_active', true);

        $this->assertDatabaseHas('services', ['id' => $id, 'normalized_code' => 'OIL-CHANGE-01', 'price' => '149.50']);
        $this->assertSame($inventoryBefore, $this->inventoryCounts());
        $this->deleteJson('/api/v1/admin/services/'.$id)->assertMethodNotAllowed();
        $this->assertDatabaseHas('services', ['id' => $id]);
    }

    public function test_service_code_is_normalized_and_database_unique_index_protects_racing_writes(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $this->postJson('/api/v1/admin/services', ['code' => 'diag-1', 'name' => 'Diagnóstico', 'price' => '25.00', 'unit_code' => 'ZZ', 'quantity_nature' => 'quantifiable'])
            ->assertCreated()->assertJsonPath('code', 'DIAG-1');

        $this->postJson('/api/v1/admin/services', ['code' => ' DIAG-1 ', 'name' => 'Otro nombre', 'price' => '30.00', 'unit_code' => 'ZZ', 'quantity_nature' => 'quantifiable'])
            ->assertUnprocessable()->assertJsonValidationErrors('code');

        try {
            DB::table('services')->insert([
                'code' => 'DIAG-1',
                'normalized_code' => 'DIAG-1',
                'name' => 'Colisión directa',
                'price' => '1.00',
                'currency' => 'PEN',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('La restricción única debe rechazar la colisión aunque la validación previa ya haya pasado.');
        } catch (QueryException) {
            $this->assertDatabaseCount('services', 1);
        }
    }

    public function test_server_validation_requires_positive_decimal_price_and_does_not_assign_classification(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));

        $this->postJson('/api/v1/admin/services', ['code' => 'ZERO', 'name' => 'Precio cero', 'price' => '0'])
            ->assertUnprocessable()->assertJsonValidationErrors('price');
        $this->postJson('/api/v1/admin/services', ['code' => 'NEG', 'name' => 'Precio negativo', 'price' => '-1.00'])
            ->assertUnprocessable()->assertJsonValidationErrors('price');
        $this->postJson('/api/v1/admin/services', ['code' => 'PRECISION', 'name' => 'Precisión inválida', 'price' => '10.999'])
            ->assertUnprocessable()->assertJsonValidationErrors('price');
        $this->postJson('/api/v1/admin/services', ['code' => 'BAD-TAX', 'name' => 'Clasificación inválida', 'price' => '10.00', 'tax_affectation' => '99'])
            ->assertUnprocessable()->assertJsonValidationErrors('tax_affectation');
        $this->postJson('/api/v1/admin/services', ['code' => 'BAD-UNIT', 'name' => 'Unidad inválida', 'price' => '10.00', 'unit_code' => 'NIU', 'quantity_nature' => 'quantifiable'])
            ->assertUnprocessable()->assertJsonValidationErrors('unit_code');
        $this->postJson('/api/v1/admin/services', ['code' => 'NO-NATURE', 'name' => 'Naturaleza faltante', 'price' => '10.00', 'unit_code' => 'ZZ'])
            ->assertUnprocessable()->assertJsonValidationErrors('quantity_nature');

        $this->postJson('/api/v1/admin/services', ['code' => 'UNTAXED', 'name' => 'Sin clasificación', 'price' => '10.50', 'unit_code' => 'ZZ', 'quantity_nature' => 'quantifiable'])
            ->assertCreated()->assertJsonPath('tax_affectation', null)->assertJsonPath('tax_affectation_label', null);
        $this->assertDatabaseCount('services', 1);
    }

    public function test_database_rejects_inconsistent_service_unit_definition_while_legacy_null_remains_valid(): void
    {
        $legacy = CatalogService::query()->create([
            'code' => 'LEGACY-UNIT-PENDING', 'normalized_code' => 'LEGACY-UNIT-PENDING',
            'name' => 'Servicio legado sin unidad', 'price' => '10.00', 'currency' => 'PEN', 'is_active' => true,
        ]);
        $this->assertNull($legacy->unit_code);
        $this->assertNull($legacy->quantity_nature);

        try {
            DB::table('services')->where('id', $legacy->id)->update(['unit_code' => 'ZZ', 'quantity_nature' => null]);
            $this->fail('La base debe requerir unidad y naturaleza como un par coherente.');
        } catch (QueryException) {
            $this->assertDatabaseHas('services', ['id' => $legacy->id, 'unit_code' => null, 'quantity_nature' => null]);
        }
        try {
            DB::table('services')->where('id', $legacy->id)->update(['unit_code' => 'NIU', 'quantity_nature' => 'quantifiable']);
            $this->fail('La base debe rechazar códigos que no pertenezcan al subconjunto verificado para servicios.');
        } catch (QueryException) {
            $this->assertDatabaseHas('services', ['id' => $legacy->id, 'unit_code' => null, 'quantity_nature' => null]);
        }
    }

    public function test_admin_list_search_status_filter_and_server_pagination_are_composed(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        foreach ([
            ['SVC-A1', 'Alineamiento A', true],
            ['SVC-A2', 'Alineamiento B', true],
            ['OIL-C1', 'Cambio de aceite', true],
            ['SVC-I1', 'Alineamiento inactivo', false],
        ] as [$code, $name, $isActive]) {
            CatalogService::query()->create([
                'code' => $code,
                'normalized_code' => $code,
                'name' => $name,
                'price' => '45.00',
                'currency' => 'PEN',
                'is_active' => $isActive,
            ]);
        }

        $response = $this->getJson('/api/v1/admin/services?search=alineamiento&is_active=1&per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(1, 'data');
        $firstId = $response->json('data.0.id');

        $this->getJson('/api/v1/admin/services?search=alineamiento&is_active=1&per_page=1&page=2')
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonCount(1, 'data')
            ->assertJsonMissing(['id' => $firstId]);
        $this->getJson('/api/v1/admin/services?search=oil-c1&is_active=0')
            ->assertOk()->assertJsonPath('meta.total', 0)->assertJsonCount(0, 'data');
    }

    public function test_non_admin_and_inactive_users_cannot_read_or_write_service_catalog(): void
    {
        $this->getJson('/api/v1/admin/services')->assertUnauthorized();

        foreach ([
            User::factory()->create(['role' => 'customer', 'is_active' => true]),
            User::factory()->create(['role' => 'treasury', 'is_active' => true]),
            User::factory()->create(['role' => 'billing', 'is_active' => true]),
            User::factory()->create(['role' => 'admin', 'is_active' => false]),
        ] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/v1/admin/services')->assertForbidden();
            $this->postJson('/api/v1/admin/services', ['code' => 'DENIED', 'name' => 'No permitido', 'price' => '1.00'])->assertForbidden();
        }
        $this->assertDatabaseCount('services', 0);
    }

    private function inventoryCounts(): array
    {
        $tables = ['products', 'warehouse_inventories', 'inventory_reservations', 'inventory_movements'];
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }
}
