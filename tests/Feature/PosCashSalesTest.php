<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BusinessTaxProfileControl;
use App\Models\BusinessTaxProfileVersion;
use App\Models\CatalogService;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderServiceExecutionEvent;
use App\Models\PaymentTransaction;
use App\Models\PosCashMovement;
use App\Models\PosCashSession;
use App\Models\PosRegister;
use App\Models\PosSaleDraft;
use App\Models\Product;
use App\Models\ProductPromotion;
use App\Models\ServiceWorkOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseInventory;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PosCashSalesTest extends TestCase
{
    use RefreshDatabase;

    public function test_service_only_pos_sale_records_pending_execution_without_inventory_effects(): void
    {
        [$cashier, , $session, $warehouse, $product] = $this->cashierSessionWithProduct(4);
        $service = CatalogService::query()->create(['code' => 'POS-SERVICE-QA', 'normalized_code' => 'POS-SERVICE-QA', 'name' => 'Alineamiento POS QA', 'price' => '35.00', 'currency' => 'PEN', 'tax_affectation' => '20', 'unit_code' => 'ZZ', 'quantity_nature' => 'non_quantifiable', 'is_active' => true]);
        $balance = WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->firstOrFail();
        $stockBefore = (int) $product->fresh()->stock;
        $physicalBefore = (int) $balance->quantity;
        $reservedBefore = (int) $balance->reserved_quantity;
        Sanctum::actingAs($cashier);

        $this->getJson("/api/v1/pos/sessions/{$session->id}/products?search=POS-SERVICE-QA")
            ->assertOk()->assertJsonPath('data.0.line_type', 'service')->assertJsonPath('data.0.code', 'POS-SERVICE-QA')
            ->assertJsonPath('data.0.available_quantity', null);
        $created = $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", [
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1]],
            'buyer' => ['type' => 'occasional'],
        ])->assertCreated()->assertJsonPath('data.quote.total', '35.00')->assertJsonPath('data.quote.lines.0.line_type', 'service');
        $draft = PosSaleDraft::findOrFail($created->json('data.id'));
        $orderId = $this->postJson("/api/v1/pos/sales/{$draft->id}/confirm", [
            'version' => $draft->version, 'accepted_quote_hash' => $created->json('data.quote_hash'),
            'cash_received' => '40.00', 'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('data.cash.change_given', '5.00')
            ->assertJsonPath('data.order.items.0.line_type', 'service')
            ->assertJsonPath('data.order.items.0.execution_status', OrderServiceExecutionEvent::NOT_STARTED)
            ->json('data.order.id');

        $order = Order::query()->findOrFail($orderId);
        $this->assertSame('unconfigured', $order->tax_profile_snapshot['declaration_status']);
        $this->assertSame('not_assessed', $order->tax_profile_snapshot['eligibility_status']);
        $this->assertNull($order->business_tax_profile_version_id);
        $item = OrderItem::query()->where('order_id', $orderId)->sole();
        $this->assertDatabaseHas('order_items', ['id' => $item->id, 'line_type' => 'service', 'service_id' => $service->id, 'product_id' => null, 'warehouse_id' => null, 'line_name_snapshot' => $service->name, 'line_code_snapshot' => $service->code]);
        $this->assertSame('ZZ', $item->service_unit_code_snapshot);
        $this->assertSame('non_quantifiable', $item->service_quantity_nature_snapshot);
        $this->assertDatabaseHas('order_service_execution_events', ['order_item_id' => $item->id, 'to_status' => OrderServiceExecutionEvent::NOT_STARTED, 'event_type' => 'registered_at_checkout']);
        $this->assertSame(0, InventoryMovement::query()->where('reference_type', 'pos_sale')->count());
        $this->assertSame(1, PaymentTransaction::query()->where('order_id', $orderId)->where('status', PaymentTransaction::APPROVED)->count());
        $this->assertSame($stockBefore, (int) $product->fresh()->stock);
        $this->assertSame($physicalBefore, (int) $balance->fresh()->quantity);
        $this->assertSame($reservedBefore, (int) $balance->fresh()->reserved_quantity);
        $this->getJson("/api/v1/pos/orders/{$orderId}/commercial-documents/summary")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->getJson("/api/v1/pos/orders/{$orderId}/commercial-documents/payment-constancy")->assertOk()->assertHeader('content-type', 'application/pdf');

        // POS cashiers do not receive execution permission through the sale; the existing
        // administrator-only operational endpoint remains the authorized execution path.
        $cashier->forceFill(['role' => 'customer'])->save();
        $this->postJson("/api/v1/admin/orders/{$orderId}/service-lines/{$item->id}/start", [])->assertForbidden();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        Sanctum::actingAs($admin);
        $technician = User::factory()->create(['role' => 'service_technician', 'is_active' => true]);
        $workOrder = ServiceWorkOrder::query()->where('order_id', $orderId)->sole();
        $this->postJson('/api/v1/service-work-orders/branch-assignments', [
            'branch_id' => $workOrder->branch_id, 'user_id' => $technician->id, 'reason' => 'Permiso para prueba POS',
        ])->assertCreated();
        $this->postJson('/api/v1/service-work-orders/'.$workOrder->id.'/assign', [
            'branch_id' => $workOrder->branch_id, 'assigned_to' => $technician->id, 'reason' => 'Asignación para prueba POS',
        ])->assertOk();
        $this->getJson("/api/v1/admin/orders/{$orderId}/fulfillment")->assertOk()
            ->assertJsonPath('order.items.0.execution_status', OrderServiceExecutionEvent::NOT_STARTED)
            ->assertJsonPath('order.items.0.execution_actions.start', true)
            ->assertJsonPath('order.items.0.execution_actions.complete', false);
        $this->postJson("/api/v1/admin/orders/{$orderId}/service-lines/{$item->id}/start", [])->assertOk()
            ->assertJsonPath('execution_status', OrderServiceExecutionEvent::IN_PROGRESS);
        $this->postJson("/api/v1/admin/orders/{$orderId}/service-lines/{$item->id}/complete", [])->assertOk()
            ->assertJsonPath('execution_status', OrderServiceExecutionEvent::COMPLETED);
        $this->postJson("/api/v1/admin/orders/{$orderId}/fulfillment/cancel", ['reason' => 'No cancelar venta POS'])
            ->assertStatus(409);
        $this->postJson("/api/v1/admin/orders/{$orderId}/delivery/initialize", [])->assertStatus(409);

        Sanctum::actingAs(User::factory()->create(['role' => 'treasury', 'is_active' => true]));
        $this->postJson("/api/v1/treasury/orders/{$orderId}/refunds", ['reason' => 'Refund POS no habilitado'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'payment_refund_conflict');
        $this->assertDatabaseMissing('payment_refunds', ['idempotency_key' => 'refund-payment-'.$orderId]);
    }

    public function test_mixed_pos_sale_applies_product_promotion_and_consumes_only_product_inventory(): void
    {
        [$cashier, , $session, $warehouse, $product] = $this->cashierSessionWithProduct(5);
        $service = CatalogService::query()->create(['code' => 'POS-MIXED-QA', 'normalized_code' => 'POS-MIXED-QA', 'name' => 'Instalación POS', 'price' => '20.00', 'currency' => 'PEN', 'is_active' => true]);
        $promotion = ProductPromotion::query()->create(['product_id' => $product->id, 'promotion_price' => '8.00', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addHour(), 'is_active' => true]);
        $balance = WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->firstOrFail();
        Sanctum::actingAs($cashier);
        $draftResponse = $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", [
            'idempotency_key' => (string) Str::uuid(),
            'items' => [
                ['line_type' => 'product', 'product_id' => $product->id, 'quantity' => 2],
                ['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1],
            ],
            'buyer' => ['type' => 'occasional'],
        ])->assertCreated()->assertJsonPath('data.quote.total', '36.00');
        $draft = PosSaleDraft::findOrFail($draftResponse->json('data.id'));
        $orderId = $this->postJson("/api/v1/pos/sales/{$draft->id}/confirm", [
            'version' => $draft->version, 'accepted_quote_hash' => $draftResponse->json('data.quote_hash'),
            'cash_received' => '40.00', 'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('data.order.total', '36.00')->json('data.order.id');

        $this->assertDatabaseHas('order_items', ['order_id' => $orderId, 'line_type' => 'product', 'product_id' => $product->id, 'quantity' => 2, 'regular_price' => '10.00', 'price' => '8.00', 'promotion_id' => $promotion->id]);
        $serviceLine = OrderItem::query()->where('order_id', $orderId)->where('line_type', 'service')->sole();
        $this->assertDatabaseHas('order_service_execution_events', ['order_item_id' => $serviceLine->id, 'to_status' => OrderServiceExecutionEvent::NOT_STARTED]);
        $this->assertSame(3, (int) $balance->fresh()->quantity);
        $this->assertSame(0, (int) $balance->fresh()->reserved_quantity);
        $this->assertSame(3, (int) $product->fresh()->stock);
        $this->assertSame(1, InventoryMovement::query()->where('reference_type', 'pos_sale')->where('reference_id', (string) $orderId)->count());
        $this->assertSame(1, PaymentTransaction::query()->where('order_id', $orderId)->where('transaction_type', PaymentTransaction::PAYMENT)->count());
    }

    public function test_service_price_and_active_state_are_revalidated_before_pos_confirmation(): void
    {
        [$cashier, , $session] = $this->cashierSessionWithProduct(2);
        $service = CatalogService::query()->create(['code' => 'POS-REVALIDATE-QA', 'normalized_code' => 'POS-REVALIDATE-QA', 'name' => 'Balanceo POS', 'price' => '30.00', 'currency' => 'PEN', 'is_active' => true]);
        Sanctum::actingAs($cashier);
        $created = $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", [
            'idempotency_key' => (string) Str::uuid(), 'items' => [['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1]], 'buyer' => ['type' => 'occasional'],
        ])->assertCreated();
        $draft = PosSaleDraft::findOrFail($created->json('data.id'));
        $service->update(['price' => '35.00']);
        $freshQuote = $this->getJson("/api/v1/pos/sales/{$draft->id}")->assertOk()
            ->assertJsonPath('data.quote_changed', true)->assertJsonPath('data.quote.total', '35.00');
        $this->postJson("/api/v1/pos/sales/{$draft->id}/confirm", [
            'version' => $draft->version, 'accepted_quote_hash' => $created->json('data.quote_hash'), 'cash_received' => '35.00', 'idempotency_key' => (string) Str::uuid(),
        ])->assertConflict();
        $service->update(['is_active' => false]);
        $this->getJson("/api/v1/pos/sales/{$draft->id}")->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, PaymentTransaction::query()->count());
        $this->assertSame(0, InventoryMovement::query()->count());
    }

    public function test_pos_confirmation_requotes_profile_changes_and_replay_returns_original_snapshot(): void
    {
        [$cashier, , $session, , $product] = $this->cashierSessionWithProduct(3);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->recordProfileVersion($admin, 1, 'rer', 'initial_declaration');
        $this->recordProfileVersion($admin, 2, 'general', 'regime_change', now(config('app.timezone'))->addDay()->toDateString());
        Sanctum::actingAs($cashier);
        $created = $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", [
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'buyer' => ['type' => 'occasional'],
        ])->assertCreated()->assertJsonPath('data.quote.business_tax_profile.regime_code', 'rer')
            ->assertJsonPath('data.quote.business_tax_profile.version', 1);
        $draft = PosSaleDraft::query()->findOrFail($created->json('data.id'));
        $this->recordProfileVersion($admin, 3, 'rmt', 'correction');

        $freshQuote = $this->getJson("/api/v1/pos/sales/{$draft->id}")->assertOk()
            ->assertJsonPath('data.quote_changed', true)
            ->assertJsonPath('data.quote.business_tax_profile.regime_code', 'rmt');
        $idempotencyKey = (string) Str::uuid();
        $confirmation = [
            'version' => $draft->version, 'accepted_quote_hash' => $created->json('data.quote_hash'),
            'cash_received' => '20.00', 'idempotency_key' => $idempotencyKey,
        ];
        $this->postJson("/api/v1/pos/sales/{$draft->id}/confirm", $confirmation)->assertConflict();
        $this->assertSame(0, Order::query()->count());
        $confirmation['accepted_quote_hash'] = $freshQuote->json('data.quote_hash');
        $orderId = $this->postJson("/api/v1/pos/sales/{$draft->id}/confirm", $confirmation)
            ->assertOk()->assertJsonPath('data.order.tax_profile_snapshot.regime_code', 'rmt')
            ->json('data.order.id');
        $snapshot = Order::query()->findOrFail($orderId)->tax_profile_snapshot;

        $this->recordProfileVersion($admin, 4, 'general', 'regime_change');
        $replayed = $this->postJson("/api/v1/pos/sales/{$draft->id}/confirm", $confirmation)->assertOk()
            ->assertJsonPath('data.recovered', true)
            ->assertJsonPath('data.order.tax_profile_snapshot.regime_code', 'rmt');
        $this->assertSame($snapshot, Order::query()->findOrFail($orderId)->tax_profile_snapshot);
        $this->assertSame(1, Order::query()->where('sales_channel', 'pos')->count());
        $this->assertSame(1, PaymentTransaction::query()->where('order_id', $orderId)->where('transaction_type', PaymentTransaction::PAYMENT)->count());
    }

    public function test_pos_sale_quotes_saves_draft_then_confirms_cash_and_recovers_after_close_without_duplicate_effects(): void
    {
        [$cashier, $register, $session, $warehouse, $product] = $this->cashierSessionWithProduct(5);
        $balance = WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->firstOrFail();
        $customer = User::factory()->create(['role' => 'customer']);
        $webOrder = Order::query()->create(['user_id' => $customer->id, 'total' => '10.00', 'subtotal' => '10.00', 'status' => 'pending', 'shipping_info' => []]);
        $webItem = OrderItem::query()->create([
            'order_id' => $webOrder->id, 'product_id' => $product->id, 'product_name' => $product->name,
            'quantity' => 1, 'price' => '10.00', 'regular_price' => '10.00', 'subtotal' => '10.00', 'warehouse_id' => $warehouse->id,
        ]);
        $reservation = InventoryReservation::query()->create([
            'order_id' => $webOrder->id, 'order_item_id' => $webItem->id, 'product_id' => $product->id,
            'warehouse_id' => $warehouse->id, 'quantity' => 1, 'status' => InventoryReservation::ACTIVE,
            'expires_at' => now()->addHour(), 'idempotency_key' => 'test-web-reservation-'.$webItem->id,
        ]);
        $balance->update(['reserved_quantity' => 1]);
        $beforeStock = (int) $product->fresh()->stock;
        Sanctum::actingAs($cashier);
        $this->getJson('/api/v1/auth/user')->assertOk()->assertJsonPath('data.can_access_pos', true);

        $this->getJson("/api/v1/pos/sessions/{$session->id}/products?search={$product->sku}")
            ->assertOk()->assertJsonPath('data.0.available_quantity', 4)->assertJsonPath('data.0.price', '10.00');
        $create = ['idempotency_key' => (string) Str::uuid(), 'items' => [['product_id' => $product->id, 'quantity' => 2]], 'buyer' => ['type' => 'occasional']];
        $draftResponse = $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", $create)->assertCreated();
        $draftId = $draftResponse->json('data.id');
        $this->assertSame($beforeStock, (int) $product->fresh()->stock);
        $this->assertSame(5, (int) $balance->fresh()->quantity);
        $this->assertSame(1, (int) $balance->fresh()->reserved_quantity);
        $this->assertDatabaseCount('orders', 1);

        $draft = PosSaleDraft::findOrFail($draftId);
        $confirm = [
            'version' => $draft->version, 'accepted_quote_hash' => $draftResponse->json('data.quote_hash'),
            'cash_received' => '25.00', 'idempotency_key' => (string) Str::uuid(),
        ];
        $this->postJson("/api/v1/pos/sales/{$draftId}/confirm", array_replace($confirm, ['cash_received' => '19.99']))->assertUnprocessable()->assertJsonValidationErrors('cash_received');
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(5, (int) $balance->fresh()->quantity);
        $orderId = $this->postJson("/api/v1/pos/sales/{$draftId}/confirm", $confirm)
            ->assertOk()->assertJsonPath('data.cash.change_given', '5.00')->assertJsonPath('data.order.payment_status', 'approved')
            ->assertJsonPath('data.order.sales_channel', 'pos')->json('data.order.id');
        $order = Order::findOrFail($orderId);
        $this->assertNull($order->user_id);
        $this->assertSame('Cliente ocasional', $order->pos_buyer_snapshot['name']);
        $this->assertDatabaseHas('order_items', ['order_id' => $orderId, 'product_sku_snapshot' => $product->sku, 'product_name' => $product->name]);
        $this->assertSame(3, (int) $balance->fresh()->quantity);
        $this->assertSame(1, (int) $balance->fresh()->reserved_quantity);
        $this->assertSame(3, (int) $product->fresh()->stock);
        $this->assertSame(InventoryReservation::ACTIVE, $reservation->fresh()->status);
        $this->assertSame(1, InventoryMovement::query()->where('reference_type', 'pos_sale')->where('reference_id', (string) $orderId)->count());
        $this->assertSame(1, PaymentTransaction::query()->where('order_id', $orderId)->where('transaction_type', PaymentTransaction::PAYMENT)->count());
        $this->assertDatabaseHas('pos_cash_movements', ['order_id' => $orderId, 'cash_received' => '25.00', 'change_given' => '5.00', 'net_amount' => '20.00']);
        $this->assertDatabaseHas('pos_audit_events', ['session_id' => $session->id, 'event' => 'sale_confirmed']);

        $this->getJson("/api/v1/pos/orders/{$orderId}/commercial-documents/summary")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->getJson("/api/v1/pos/orders/{$orderId}/commercial-documents/payment-constancy")->assertOk()->assertHeader('content-type', 'application/pdf');
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $this->getJson("/api/v1/pos/orders/{$orderId}/commercial-documents/summary")->assertForbidden();
        Sanctum::actingAs($customer);
        $this->getJson("/api/v1/pos/orders/{$orderId}/commercial-documents/summary")->assertForbidden();
        $this->getJson("/api/v1/orders/{$orderId}/commercial-documents/summary")->assertNotFound();
        Sanctum::actingAs($cashier);
        $this->postJson("/api/v1/pos/sessions/{$session->id}/close", ['counted_cash' => '30.00', 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $this->postJson("/api/v1/pos/sales/{$draftId}/confirm", $confirm)->assertOk()->assertJsonPath('data.recovered', true)->assertJsonPath('data.order.id', $orderId);
        $this->assertSame(1, Order::query()->where('sales_channel', 'pos')->count());
        $this->assertSame(1, PaymentTransaction::query()->where('order_id', $orderId)->count());
        $this->assertSame(1, PosCashMovement::query()->where('order_id', $orderId)->count());
        $this->assertSame(1, InventoryMovement::query()->where('reference_type', 'pos_sale')->where('reference_id', (string) $orderId)->count());
        $this->assertSame(1, (int) $balance->fresh()->reserved_quantity);
    }

    public function test_quote_change_requires_reacceptance_and_draft_cancel_does_not_touch_stock(): void
    {
        [$cashier, , $session, $warehouse, $product] = $this->cashierSessionWithProduct(3);
        Sanctum::actingAs($cashier);
        $payload = ['idempotency_key' => (string) Str::uuid(), 'items' => [['product_id' => $product->id, 'quantity' => 1]], 'buyer' => ['type' => 'identified', 'name' => 'Comprador sintético', 'email' => 'qa-buyer@example.test']];
        $response = $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", $payload)->assertCreated();
        $draftId = $response->json('data.id');
        $oldHash = $response->json('data.quote_hash');
        $product->update(['price' => '12.00']);
        $this->getJson("/api/v1/pos/sales/{$draftId}")->assertOk()->assertJsonPath('data.quote_changed', true)->assertJsonPath('data.quote.total', '12.00');
        $draft = PosSaleDraft::findOrFail($draftId);
        $this->postJson("/api/v1/pos/sales/{$draftId}/confirm", [
            'version' => $draft->version, 'accepted_quote_hash' => $oldHash, 'cash_received' => '10.00', 'idempotency_key' => (string) Str::uuid(),
        ])->assertConflict();
        $this->postJson("/api/v1/pos/sales/{$draftId}/cancel", ['version' => $draft->version])->assertOk();
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(3, (int) WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->value('quantity'));
        $this->assertSame(0, InventoryMovement::query()->where('reference_type', 'pos_sale')->count());
        $this->assertSame(0, PaymentTransaction::query()->count());
    }

    public function test_draft_creation_is_idempotent_and_updates_require_the_current_version(): void
    {
        [$cashier, , $session, $warehouse, $product] = $this->cashierSessionWithProduct(5);
        Sanctum::actingAs($cashier);
        $key = (string) Str::uuid();
        $payload = ['idempotency_key' => $key, 'items' => [['product_id' => $product->id, 'quantity' => 1]], 'buyer' => ['type' => 'occasional']];
        $first = $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", $payload)->assertCreated();
        $draftId = $first->json('data.id');
        $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", $payload)->assertOk()->assertJsonPath('data.id', $draftId);
        $changedCreate = $payload;
        $changedCreate['items'][0]['quantity'] = 2;
        $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", $changedCreate)->assertConflict();
        $update = ['version' => 1, 'items' => [['product_id' => $product->id, 'quantity' => 2]], 'buyer' => ['type' => 'occasional']];
        $this->putJson("/api/v1/pos/sales/{$draftId}", $update)->assertOk()->assertJsonPath('data.version', 2);
        $this->putJson("/api/v1/pos/sales/{$draftId}", $update)->assertConflict();
        $this->postJson("/api/v1/pos/sales/{$draftId}/cancel", ['version' => 2])->assertOk()->assertJsonPath('data.status', 'canceled');
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(5, (int) WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->value('quantity'));
        $this->assertSame(0, InventoryMovement::query()->where('reference_type', 'pos_sale')->count());
    }

    public function test_generic_administrative_mutations_are_blocked_for_pos_orders(): void
    {
        [$cashier, $register, $session] = $this->cashierSessionWithProduct(2);
        $order = Order::query()->create([
            'user_id' => null, 'sales_channel' => 'pos', 'pos_sold_by' => $cashier->id, 'pos_register_id' => $register->id,
            'pos_cash_session_id' => $session->id, 'pos_buyer_snapshot' => ['name' => 'QA'], 'total' => '10.00',
            'subtotal' => '10.00', 'status' => 'delivered', 'payment_status' => 'approved', 'shipping_info' => [],
        ]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson('/api/v1/auth/user')->assertOk()->assertJsonPath('data.can_access_pos', false);
        $this->putJson("/api/v1/admin/orders/{$order->id}", [])->assertStatus(409);
        $this->putJson("/api/v1/admin/orders/{$order->id}/tracking", [])->assertStatus(409);
        $this->postJson("/api/v1/admin/orders/{$order->id}/fulfillment/cancel", [])->assertStatus(409);
        $this->postJson("/api/v1/admin/orders/{$order->id}/delivery/initialize", [])->assertStatus(409);

        $order->update(['payment_status' => PaymentTransaction::APPROVED]);
        PaymentTransaction::forceCreate([
            'order_id' => $order->id,
            'gateway' => 'manual',
            'payment_method' => 'cash',
            'transaction_type' => PaymentTransaction::PAYMENT,
            'status' => PaymentTransaction::APPROVED,
            'amount' => '10.00',
            'currency' => 'PEN',
            'idempotency_key' => 'pos-refund-guard-'.$order->id,
            'approved_scope_key' => PaymentTransaction::approvedScopeKeyForOrder((int) $order->id),
            'confirmed_by' => $cashier->id,
            'confirmed_at' => now(),
        ]);
        $treasury = User::factory()->create(['role' => 'treasury', 'is_active' => true]);
        Sanctum::actingAs($treasury);
        $this->postJson("/api/v1/treasury/orders/{$order->id}/refunds", ['reason' => 'Refund POS no habilitado'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'payment_refund_conflict');
        $this->assertSame('approved', $order->fresh()->payment_status);
        $this->assertDatabaseMissing('payment_refunds', ['idempotency_key' => 'refund-payment-'.$order->id]);
    }

    public function test_current_promotion_is_applied_once_and_snapshotted_on_the_pos_order_item(): void
    {
        [$cashier, , $session, $warehouse, $product] = $this->cashierSessionWithProduct(4);
        $promotion = ProductPromotion::query()->create([
            'product_id' => $product->id, 'promotion_price' => '8.00', 'starts_at' => now()->subMinute(),
            'ends_at' => now()->addHour(), 'is_active' => true,
        ]);
        Sanctum::actingAs($cashier);
        $this->getJson("/api/v1/pos/sessions/{$session->id}/products?search={$product->sku}")
            ->assertOk()->assertJsonPath('data.0.regular_price', '10.00')->assertJsonPath('data.0.price', '8.00');
        $draftResponse = $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", [
            'idempotency_key' => (string) Str::uuid(), 'items' => [['product_id' => $product->id, 'quantity' => 2]], 'buyer' => ['type' => 'occasional'],
        ])->assertCreated()->assertJsonPath('data.quote.subtotal', '16.00');
        $draftId = $draftResponse->json('data.id');
        $draft = PosSaleDraft::findOrFail($draftId);
        $orderId = $this->postJson("/api/v1/pos/sales/{$draftId}/confirm", [
            'version' => $draft->version, 'accepted_quote_hash' => $draftResponse->json('data.quote_hash'),
            'cash_received' => '20.00', 'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('data.order.total', '16.00')->json('data.order.id');
        $this->assertDatabaseHas('order_items', [
            'order_id' => $orderId, 'product_id' => $product->id, 'quantity' => 2,
            'regular_price' => '10.00', 'price' => '8.00', 'subtotal' => '16.00', 'promotion_id' => $promotion->id,
        ]);
        $this->assertSame(2, (int) WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->value('quantity'));
    }

    public function test_intermediate_failure_rolls_back_order_payment_cash_and_inventory_effects(): void
    {
        [$cashier, , $session, $warehouse, $product] = $this->cashierSessionWithProduct(3);
        Sanctum::actingAs($cashier);
        $draftResponse = $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", [
            'idempotency_key' => (string) Str::uuid(), 'items' => [['product_id' => $product->id, 'quantity' => 1]], 'buyer' => ['type' => 'occasional'],
        ])->assertCreated();
        $draft = PosSaleDraft::findOrFail($draftResponse->json('data.id'));
        $inventory = \Mockery::mock(app(InventoryService::class))->makePartial();
        $inventory->shouldReceive('sellPosItemsWithLockedContext')->once()->andThrow(new \RuntimeException('simulated rollback'));
        $this->app->instance(InventoryService::class, $inventory);

        $this->postJson("/api/v1/pos/sales/{$draft->id}/confirm", [
            'version' => $draft->version, 'accepted_quote_hash' => $draftResponse->json('data.quote_hash'),
            'cash_received' => '10.00', 'idempotency_key' => (string) Str::uuid(),
        ])->assertServerError();

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderItem::query()->count());
        $this->assertSame(0, PaymentTransaction::query()->count());
        $this->assertSame(3, (int) WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->value('quantity'));
        $this->assertSame(PosSaleDraft::DRAFT, $draft->fresh()->status);
        $this->assertSame(0, InventoryMovement::query()->where('reference_type', 'pos_sale')->count());
        $this->assertSame(1, PosCashMovement::query()->where('session_id', $session->id)->count());
    }

    public function test_confirm_idempotency_key_with_different_data_conflicts_without_side_effects(): void
    {
        [$cashier, , $session, $warehouse, $product] = $this->cashierSessionWithProduct(3);
        Sanctum::actingAs($cashier);
        $response = $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", [
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'buyer' => ['type' => 'occasional'],
        ])->assertCreated();
        $draft = PosSaleDraft::findOrFail($response->json('data.id'));
        $key = (string) Str::uuid();
        $confirmation = [
            'version' => $draft->version,
            'accepted_quote_hash' => $response->json('data.quote_hash'),
            'cash_received' => '15.00',
            'idempotency_key' => $key,
        ];

        $orderId = $this->postJson("/api/v1/pos/sales/{$draft->id}/confirm", $confirmation)
            ->assertOk()->assertJsonPath('data.cash.change_given', '5.00')->json('data.order.id');
        $this->postJson("/api/v1/pos/sales/{$draft->id}/confirm", array_replace($confirmation, ['cash_received' => '16.00']))
            ->assertConflict();

        $this->assertSame(1, Order::query()->where('sales_channel', 'pos')->count());
        $this->assertSame(1, PaymentTransaction::query()->where('order_id', $orderId)->where('transaction_type', PaymentTransaction::PAYMENT)->count());
        $this->assertSame(1, PosCashMovement::query()->where('order_id', $orderId)->where('kind', 'sale')->count());
        $this->assertDatabaseHas('pos_cash_movements', ['order_id' => $orderId, 'cash_received' => '15.00', 'change_given' => '5.00', 'net_amount' => '10.00']);
        $this->assertSame(1, InventoryMovement::query()->where('reference_type', 'pos_sale')->where('reference_id', (string) $orderId)->count());
        $this->assertSame(2, (int) WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->value('quantity'));
    }

    public function test_closed_session_reports_difference_and_rejects_new_sales_without_effects(): void
    {
        [$cashier, , $session, $warehouse, $product] = $this->cashierSessionWithProduct(3);
        Sanctum::actingAs($cashier);
        $response = $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", [
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'buyer' => ['type' => 'occasional'],
        ])->assertCreated();
        $draftId = (int) $response->json('data.id');
        $draft = PosSaleDraft::findOrFail($draftId);
        $this->postJson("/api/v1/pos/sales/{$draftId}/confirm", [
            'version' => $draft->version,
            'accepted_quote_hash' => $response->json('data.quote_hash'),
            'cash_received' => '15.00',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();

        $this->postJson("/api/v1/pos/sessions/{$session->id}/close", [
            'counted_cash' => '19.50',
            'closing_reason' => 'Diferencia de conteo QA',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()
            ->assertJsonPath('data.expected_cash', '20.00')
            ->assertJsonPath('data.counted_cash', '19.50')
            ->assertJsonPath('data.difference', '-0.50')
            ->assertJsonPath('data.closing_reason', 'Diferencia de conteo QA');

        $this->postJson("/api/v1/pos/sessions/{$session->id}/sales", [
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'buyer' => ['type' => 'occasional'],
        ])->assertConflict();
        $this->assertSame(1, PosSaleDraft::query()->count());
        $this->assertSame(1, Order::query()->where('sales_channel', 'pos')->count());
        $this->assertSame(1, PosCashMovement::query()->where('kind', 'sale')->count());
        $this->assertSame(1, InventoryMovement::query()->where('reference_type', 'pos_sale')->count());
        $this->assertSame(2, (int) WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->value('quantity'));
    }

    private function cashierSessionWithProduct(int $quantity): array
    {
        $suffix = Str::upper(Str::random(8));
        $branch = Branch::query()->create(['code' => 'POS-'.$suffix, 'name' => 'Sede POS', 'address' => 'QA', 'is_active' => true]);
        $warehouse = Warehouse::query()->create(['branch_id' => $branch->id, 'code' => 'POS-'.$suffix, 'name' => 'Almacén POS', 'is_default' => false, 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        $cashier = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        Sanctum::actingAs($admin);
        $registerId = $this->postJson('/api/v1/admin/pos/registers', ['warehouse_id' => $warehouse->id, 'code' => 'POS-'.$suffix, 'name' => 'Caja POS'])->assertCreated()->json('data.id');
        $register = PosRegister::findOrFail($registerId);
        $this->postJson("/api/v1/admin/pos/registers/{$registerId}/cashiers/{$cashier->id}")->assertCreated();
        Sanctum::actingAs($cashier);
        $sessionId = $this->postJson("/api/v1/pos/registers/{$registerId}/sessions", ['opening_cash' => '10.00', 'idempotency_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
        $session = PosCashSession::findOrFail($sessionId);
        $product = Product::query()->create(['name' => 'Aceite POS QA', 'slug' => 'aceite-pos-'.$suffix, 'sku' => 'POS-'.$suffix, 'price' => '10.00', 'stock' => $quantity, 'is_active' => true]);
        WarehouseInventory::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'quantity' => $quantity, 'reserved_quantity' => 0]);

        return [$cashier, $register, $session, $warehouse, $product];
    }

    private function recordProfileVersion(User $actor, int $version, string $regime, string $reason, ?string $effectiveFrom = null): void
    {
        BusinessTaxProfileVersion::query()->create([
            'version' => $version, 'action' => 'declared', 'regime_code' => $regime,
            'effective_from' => $effectiveFrom ?? now(config('app.timezone'))->toDateString(), 'reason_code' => $reason,
            'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat((string) $version, 64),
            'actor_id' => $actor->id, 'recorded_at' => now('UTC'),
        ]);
        BusinessTaxProfileControl::query()->whereKey(BusinessTaxProfileControl::SINGLETON_KEY)
            ->update(['current_version' => $version]);
    }
}
