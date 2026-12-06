<?php

namespace Tests\Feature;

use App\Models\CatalogService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PublicServiceCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_catalog_searches_active_services_and_paginates_on_the_server(): void
    {
        foreach ([
            ['SVC-ALIGN-1', 'Alineamiento básico', true],
            ['SVC-ALIGN-2', 'Alineamiento premium', true],
            ['SVC-OIL-1', 'Cambio de aceite', true],
            ['SVC-HIDDEN', 'Alineamiento inactivo', false],
        ] as [$code, $name, $active]) {
            CatalogService::query()->create([
                'code' => $code,
                'normalized_code' => $code,
                'name' => $name,
                'description' => 'Descripción pública de '.$name,
                'price' => '75.50',
                'currency' => 'PEN',
                'estimated_duration_minutes' => 45,
                'is_active' => $active,
            ]);
        }

        $firstPage = $this->getJson('/api/v1/services?search=alineamiento&per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('data.0.description', 'Descripción pública de Alineamiento básico')
            ->assertJsonPath('data.0.price', '75.50')
            ->assertJsonPath('data.0.estimated_duration_minutes', 45);
        $this->assertStringNotContainsString('SVC-HIDDEN', $firstPage->getContent());

        $this->getJson('/api/v1/services?search=SVC-ALIGN-2')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.code', 'SVC-ALIGN-2');

        $this->getJson('/api/v1/services?search=does-not-exist')
            ->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonCount(0, 'data');

    }

    public function test_cart_sync_rejects_a_service_deactivated_after_it_was_listed(): void
    {
        $service = CatalogService::query()->create([
            'code' => 'SVC-TO-DEACTIVATE',
            'normalized_code' => 'SVC-TO-DEACTIVATE',
            'name' => 'Servicio que se desactiva',
            'price' => '50.00',
            'currency' => 'PEN',
            'is_active' => false,
        ]);
        Sanctum::actingAs(User::factory()->create(['is_active' => true]));

        $this->postJson('/api/v1/cart', [
            'items' => [[
                'line_type' => 'service',
                'service_id' => $service->id,
                'quantity' => 1,
            ]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('items');
    }
}
