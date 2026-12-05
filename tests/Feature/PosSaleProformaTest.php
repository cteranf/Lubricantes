<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CatalogService;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\PosCashMovement;
use App\Models\PosCashSession;
use App\Models\PosRegister;
use App\Models\PosSaleDraft;
use App\Models\Product;
use App\Models\ProductPromotion;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseInventory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PosSaleProformaTest extends TestCase
{
    use RefreshDatabase;

    public function test_mixed_proforma_snapshots_service_and_promotional_product_without_sale_effects(): void
    {
        [$cashier, $session, $product, $balance] = $this->cashierSession();
        $service = CatalogService::query()->create(['code' => 'PROFORMA-SVC-QA', 'normalized_code' => 'PROFORMA-SVC-QA', 'name' => 'Cambio de filtro ágil', 'price' => '25.00', 'currency' => 'PEN', 'unit_code' => 'ZZ', 'quantity_nature' => 'quantifiable', 'is_active' => true]);
        ProductPromotion::query()->create(['product_id' => $product->id, 'promotion_price' => '8.00', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addHour(), 'is_active' => true]);
        Sanctum::actingAs($cashier);
        $created = $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", [
            'idempotency_key' => (string) Str::uuid(),
            'items' => [
                ['line_type' => 'product', 'product_id' => $product->id, 'quantity' => 2],
                ['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1],
            ],
            'buyer' => ['type' => 'occasional'],
        ])->assertCreated()->assertJsonPath('data.quote.total', '41.00');
        $draftId = (int) $created->json('data.id');
        $before = ['stock' => $product->fresh()->stock, 'physical' => $balance->fresh()->quantity,
            'reserved' => $balance->fresh()->reserved_quantity, 'orders' => Order::query()->count(),
            'payments' => PaymentTransaction::query()->count(), 'movements' => InventoryMovement::query()->count(),
            'cash_sales' => PosCashMovement::query()->where('kind', 'sale')->count()];
        $proforma = $this->postJson("/api/v1/pos/sales/{$draftId}/proformas", [
            'version' => 1, 'quote_hash' => $created->json('data.quote_hash'), 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.snapshot.quote.lines.0.line_type', 'product')
            ->assertJsonPath('data.snapshot.quote.lines.0.price', '8.00')
            ->assertJsonPath('data.snapshot.quote.lines.1.line_type', 'service')
            ->assertJsonPath('data.snapshot.quote.lines.1.unit_code', 'ZZ')
            ->assertJsonPath('data.snapshot.quote.lines.1.quantity_nature', 'quantifiable')
            ->assertJsonPath('data.snapshot.quote.total', '41.00');
        $proformaId = (int) $proforma->json('data.id');
        $product->update(['price' => '15.00']);
        $service->update(['name' => 'Servicio renombrado', 'price' => '40.00', 'is_active' => false]);

        foreach (['a4', '80mm', '58mm'] as $format) {
            $preview = $this->get("/api/v1/pos/proformas/{$proformaId}/preview?format={$format}")->assertOk()
                ->assertSeeText('Producto: '.$product->name)->assertSeeText('Servicio: Cambio de filtro ágil')
                ->assertSee('Promoción aplicada')->assertSee('ZZ')->assertSee('S/ 41.00')->assertDontSee('Servicio renombrado');
            $pdf = $this->get("/api/v1/pos/proformas/{$proformaId}/pdf?format={$format}")->assertOk()->getContent();
            $this->assertStringStartsWith('%PDF', $pdf);
            $this->assertStringContainsString('Proforma', $preview->getContent());
        }
        $this->assertSame($before['stock'], $product->fresh()->stock);
        $this->assertSame($before['physical'], $balance->fresh()->quantity);
        $this->assertSame($before['reserved'], $balance->fresh()->reserved_quantity);
        $this->assertSame($before['orders'], Order::query()->count());
        $this->assertSame($before['payments'], PaymentTransaction::query()->count());
        $this->assertSame($before['movements'], InventoryMovement::query()->count());
        $this->assertSame($before['cash_sales'], PosCashMovement::query()->where('kind', 'sale')->count());
    }

    public function test_occasional_and_edited_buyer_payloads_can_be_saved_quoted_and_used_for_proformas(): void
    {
        [$cashier, $session, $product] = $this->cashierSession();
        Sanctum::actingAs($cashier);

        $baseInput = [
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ];
        $emptyObject = $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", [...$baseInput, 'buyer' => (object) []])
            ->assertUnprocessable();
        $this->assertNotEmpty($emptyObject->json('errors'), 'Laravel interpreta {} como un objeto sin los campos buyer requeridos.');
        $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", [...$baseInput, 'buyer' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('buyer');
        $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", [...$baseInput, 'buyer' => 'occasional'])
            ->assertUnprocessable()->assertJsonValidationErrors('buyer');

        $created = $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", [
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'buyer' => ['type' => 'occasional', 'name' => '', 'document_number' => '', 'phone' => '', 'email' => ''],
        ])->assertCreated()->assertJsonPath('data.buyer.type', 'occasional')
            ->assertJsonPath('data.quote.total', '10.00');

        $draftId = (int) $created->json('data.id');
        $recovered = $this->getJson("/api/v1/pos/sales/{$draftId}")->assertOk()
            ->assertJsonPath('data.buyer.type', 'occasional');

        $updated = $this->putJson("/api/v1/pos/sales/{$draftId}", [
            'version' => $recovered->json('data.version'),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'buyer' => ['type' => 'identified', 'name' => 'Cliente QA', 'document_number' => '00004567', 'phone' => '999123456', 'email' => 'qa@example.test'],
        ])->assertOk()->assertJsonPath('data.buyer.document_number', '00004567')
            ->assertJsonPath('data.quote.total', '10.00');

        $proforma = $this->postJson("/api/v1/pos/sales/{$draftId}/proformas", [
            'version' => $updated->json('data.version'),
            'quote_hash' => $updated->json('data.quote_hash'),
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.snapshot.buyer.name', 'Cliente QA')
            ->assertJsonPath('data.snapshot.buyer.document_number', '00004567');

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, PaymentTransaction::query()->count());
    }

    public function test_proformas_are_private_immutable_snapshots_and_do_not_charge_or_change_stock(): void
    {
        [$cashier, $session, $product, $balance] = $this->cashierSession();
        Sanctum::actingAs($cashier);
        $created = $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", [
            'idempotency_key' => (string) Str::uuid(), 'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'buyer' => ['type' => 'identified', 'name' => 'Cliente Proforma QA'],
        ])->assertCreated();
        ProductPromotion::query()->create(['product_id' => $product->id, 'promotion_price' => '8.00', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addHour(), 'is_active' => true]);
        $created = $this->getJson("/api/v1/pos/sales/{$created->json('data.id')}")->assertOk();
        $draftId = (int) $created->json('data.id');
        $body = ['version' => $created->json('data.version'), 'quote_hash' => $created->json('data.quote_hash'), 'idempotency_key' => (string) Str::uuid()];
        $before = ['stock' => $product->fresh()->stock, 'quantity' => $balance->fresh()->quantity, 'reserved' => $balance->fresh()->reserved_quantity,
            'orders' => Order::query()->count(), 'payments' => PaymentTransaction::query()->count(), 'movements' => InventoryMovement::query()->count(), 'cash' => PosCashMovement::query()->where('kind', 'sale')->count()];

        $response = $this->postJson("/api/v1/pos/sales/{$draftId}/proformas", $body)->assertCreated()
            ->assertJsonPath('data.draft_version', 1)
            ->assertJsonPath('data.snapshot.quote.total', '16.00')
            ->assertJsonPath('data.snapshot.buyer.name', 'Cliente Proforma QA');
        $proformaId = (int) $response->json('data.id');
        $reference = $response->json('data.reference');
        $this->postJson("/api/v1/pos/sales/{$draftId}/proformas", $body)->assertOk()->assertJsonPath('data.id', $proformaId);
        $this->postJson("/api/v1/pos/sales/{$draftId}/proformas", array_replace($body, ['quote_hash' => str_repeat('a', 64)]))->assertConflict();
        $this->getJson("/api/v1/pos/sales/{$draftId}/proformas")->assertOk()->assertJsonCount(1, 'data');
        $this->get("/api/v1/pos/proformas/{$proformaId}/preview?format=a4")->assertOk()->assertSee('Proforma. No acredita pago ni es comprobante de pago tributario')->assertSee('S/ 16.00')->assertSee('Precio regular')->assertSee('Desglose tributario no disponible');
        foreach (['a4', '80mm', '58mm'] as $format) {
            $pdf = $this->get("/api/v1/pos/proformas/{$proformaId}/pdf?format={$format}")->assertOk()->assertHeader('content-type', 'application/pdf');
            $contents = $pdf->getContent();
            $this->assertStringStartsWith('%PDF', $contents);
        }

        $product->update(['price' => '15.00']);
        $draft = PosSaleDraft::findOrFail($draftId);
        $this->putJson("/api/v1/pos/sales/{$draftId}", ['version' => $draft->version, 'items' => [['product_id' => $product->id, 'quantity' => 1]], 'buyer' => ['type' => 'identified', 'name' => 'Cliente actualizado']])->assertOk()->assertJsonPath('data.version', 2);
        $this->get("/api/v1/pos/proformas/{$proformaId}/preview?format=58mm")->assertOk()->assertSee('S/ 16.00')->assertSee('S/ 10.00')->assertSee('Cliente Proforma QA')->assertDontSee('Cliente actualizado');
        $this->assertSame($before['stock'], $product->fresh()->stock);
        $this->assertSame($before['quantity'], $balance->fresh()->quantity);
        $this->assertSame($before['reserved'], $balance->fresh()->reserved_quantity);
        $this->assertSame($before['orders'], Order::query()->count());
        $this->assertSame($before['payments'], PaymentTransaction::query()->count());
        $this->assertSame($before['movements'], InventoryMovement::query()->count());
        $this->assertSame($before['cash'], PosCashMovement::query()->where('kind', 'sale')->count());
        $this->assertDatabaseHas('pos_sale_proformas', ['id' => $proformaId, 'reference' => $reference, 'draft_version' => 1]);

        [$otherCashier] = $this->assignOtherCashier();
        Sanctum::actingAs($otherCashier);
        $this->getJson("/api/v1/pos/sales/{$draftId}/proformas")->assertForbidden();
        $this->get("/api/v1/pos/proformas/{$proformaId}/pdf?format=a4")->assertNotFound();

        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $this->getJson("/api/v1/pos/sales/{$draftId}/proformas")->assertForbidden();
        $this->get("/api/v1/pos/proformas/{$proformaId}/pdf?format=a4")->assertForbidden();
    }

    public function test_stale_quote_is_rejected_and_generation_does_not_affect_confirmation_revalidation(): void
    {
        [$cashier, $session, $product, $balance] = $this->cashierSession();
        Sanctum::actingAs($cashier);
        $created = $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", [
            'idempotency_key' => (string) Str::uuid(), 'items' => [['product_id' => $product->id, 'quantity' => 1]], 'buyer' => ['type' => 'occasional'],
        ])->assertCreated();
        $draftId = (int) $created->json('data.id');
        $product->update(['price' => '12.00']);
        $this->postJson("/api/v1/pos/sales/{$draftId}/proformas", ['version' => 1, 'quote_hash' => $created->json('data.quote_hash'), 'idempotency_key' => (string) Str::uuid()])->assertConflict();
        $fresh = $this->getJson("/api/v1/pos/sales/{$draftId}")->assertOk()->json('data');
        $proforma = $this->postJson("/api/v1/pos/sales/{$draftId}/proformas", ['version' => 1, 'quote_hash' => $fresh['quote_hash'], 'idempotency_key' => (string) Str::uuid()])->assertCreated();
        $this->assertSame('12.00', $proforma->json('data.snapshot.quote.total'));
        $this->postJson("/api/v1/pos/sales/{$draftId}/confirm", ['version' => 1, 'accepted_quote_hash' => $created->json('data.quote_hash'), 'cash_received' => '10.00', 'idempotency_key' => (string) Str::uuid()])->assertConflict();
        $this->assertSame(3, (int) $balance->fresh()->quantity);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, PaymentTransaction::query()->count());
    }

    public function test_long_accented_products_paginate_in_the_printable_a4_proforma(): void
    {
        [$cashier, $session, , , $warehouse] = $this->cashierSession();
        $items = [];
        for ($index = 1; $index <= 45; $index++) {
            $suffix = Str::upper(Str::random(8));
            $product = Product::query()->create([
                'name' => str_repeat('Lubricante sintético especial áéíóú ñ ', 5).$index,
                'slug' => 'proforma-pagina-'.$suffix, 'sku' => 'PP-'.$suffix,
                'price' => '1.00', 'stock' => 1, 'is_active' => true,
            ]);
            WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'quantity' => 1, 'reserved_quantity' => 0]);
            $items[] = ['product_id' => (int) $product->id, 'quantity' => 1];
        }
        Sanctum::actingAs($cashier);
        $draft = $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", [
            'idempotency_key' => (string) Str::uuid(), 'items' => $items, 'buyer' => ['type' => 'occasional'],
        ])->assertCreated();
        $draftId = (int) $draft->json('data.id');
        $proforma = $this->postJson("/api/v1/pos/sales/{$draftId}/proformas", [
            'version' => 1, 'quote_hash' => $draft->json('data.quote_hash'), 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();
        $id = (int) $proforma->json('data.id');
        $this->get("/api/v1/pos/proformas/{$id}/preview?format=a4")->assertOk()->assertSee('sintético especial áéíóú ñ')->assertSee('Total cotizado');
        $pdf = $this->get("/api/v1/pos/proformas/{$id}/pdf?format=a4")->assertOk()->getContent();
        preg_match_all('/\/Type\s*\/Page\b/', $pdf, $pages);
        $this->assertGreaterThan(1, count($pages[0]), 'El PDF A4 con suficientes líneas debe ocupar varias páginas.');
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(1, PosCashMovement::query()->where('kind', 'opening')->count());
        $this->assertSame(0, InventoryMovement::query()->count());
    }

    private function cashierSession(): array
    {
        $suffix = Str::upper(Str::random(8));
        $branch = Branch::query()->create(['code' => 'PF-'.$suffix, 'name' => 'Sede Proforma QA', 'address' => 'QA', 'is_active' => true]);
        $warehouse = Warehouse::query()->create(['branch_id' => $branch->id, 'code' => 'PF-'.$suffix, 'name' => 'Almacén Proforma QA', 'is_default' => false, 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        $cashier = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        Sanctum::actingAs($admin);
        $registerId = $this->postJson('/api/v1/admin/pos/registers', ['warehouse_id' => $warehouse->id, 'code' => 'PF-'.$suffix, 'name' => 'Caja Proforma QA'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/admin/pos/registers/{$registerId}/cashiers/{$cashier->id}")->assertCreated();
        Sanctum::actingAs($cashier);
        $sessionId = $this->postJson("/api/v1/pos/registers/{$registerId}/sessions", ['opening_cash' => '0.00', 'idempotency_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
        $product = Product::query()->create(['name' => 'Aceite Proforma QA', 'slug' => 'aceite-proforma-'.$suffix, 'sku' => 'PF-'.$suffix, 'price' => '10.00', 'stock' => 3, 'is_active' => true]);
        $balance = WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'quantity' => 3, 'reserved_quantity' => 0]);

        return [$cashier, PosCashSession::findOrFail($sessionId), $product, $balance, $warehouse, PosRegister::findOrFail($registerId)];
    }

    private function assignOtherCashier(): array
    {
        $register = PosRegister::query()->latest('id')->firstOrFail();
        $other = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $this->postJson("/api/v1/admin/pos/registers/{$register->id}/cashiers/{$other->id}")->assertCreated();

        return [$other, $register];
    }
}
