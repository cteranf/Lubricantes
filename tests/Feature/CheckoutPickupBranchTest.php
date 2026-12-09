<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\OrderHandlingItem;
use App\Models\OrderHandlingProcess;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Models\User;
use App\Models\WarehouseInventory;
use App\Services\InventoryService;
use App\Services\PickupDeadlineService;
use App\Services\ShippingRateService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\Concerns\CreatesShippingCoverage;
use Tests\TestCase;

class CheckoutPickupBranchTest extends TestCase
{
    use CreatesShippingCoverage, RefreshDatabase;

    public function test_checkout_lists_only_public_active_pickup_branches_with_safe_fields(): void
    {
        $eligible = $this->branch('ELEGIBLE', true, true, true);
        $this->branch('INACTIVA', false, true, true);
        $this->branch('SIN-RECOJO', true, false, true);
        $this->branch('PRIVADA', true, true, false);
        Sanctum::actingAs($this->customer());
        $response = $this->getJson('/api/v1/checkout/pickup-branches')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $eligible->id);
        $this->assertNull($eligible->district_id);
        $this->assertIsArray($response->json());
        $this->assertArrayNotHasKey('data', $response->json());
        $this->assertSame(['id', 'code', 'name', 'address', 'district', 'province', 'department', 'reference', 'phone', 'business_hours', 'pickup_instructions'], array_keys($response->json('0')));
        $this->assertStringNotContainsString('main_guard', $response->getContent());
    }

    public function test_pickup_requires_an_eligible_branch(): void
    {
        $customer = $this->customer();
        $product = $this->product(4);
        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/orders', $this->payload($product, null))->assertUnprocessable()->assertJsonValidationErrors('pickup_branch_id');
        foreach ([$this->branch('OFF', false, true, true), $this->branch('NO-PICK', true, false, true), $this->branch('NO-PUBLIC', true, true, false)] as $branch) {
            $this->postJson('/api/v1/orders', $this->payload($product, $branch->id))->assertUnprocessable()->assertJsonValidationErrors('pickup_branch_id');
        }
    }

    public function test_pickup_without_addresses_phone_zones_or_rates_never_resolves_shipping_coverage(): void
    {
        $customer = $this->customer();
        $branch = $this->branch('AISLADO', true, true, true);
        $product = $this->product(2);
        $this->mock(ShippingRateService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('quote'));
        Sanctum::actingAs($customer);

        $payload = $this->payload($product, $branch->id);
        unset($payload['shipping_info']);
        $this->postJson('/api/v1/orders', $payload)->assertCreated()
            ->assertJsonPath('shipping_amount', '0.00')
            ->assertJsonPath('shipping_zone_id', null)
            ->assertJsonPath('shipping_rate_id', null);

        $this->assertDatabaseCount('user_addresses', 0);
        $this->assertDatabaseCount('shipping_zones', 0);
        $this->assertDatabaseCount('shipping_rates', 0);
    }

    public function test_pickup_order_snapshots_branch_recalculates_money_and_reserves_web_warehouse(): void
    {
        $branch = $this->branch('CENTRO', true, true, true);
        $product = $this->product(5, 25);
        $warehouse = app(InventoryService::class)->defaultWarehouse();
        Sanctum::actingAs($this->customer());
        $payload = $this->payload($product, $branch->id);
        $payload['subtotal'] = 1;
        $payload['shipping_amount'] = 999;
        $payload['discount_total'] = 999;
        $payload['total'] = 1;
        $response = $this->postJson('/api/v1/orders', $payload)->assertCreated()->assertJsonPath('delivery_type', 'pickup')->assertJsonPath('pickup_branch_name_snapshot', $branch->name)->assertJsonPath('shipping_amount', '0.00')->assertJsonPath('total', '50.00');
        $order = Order::findOrFail($response->json('id'));
        $this->assertSame($branch->code, $order->pickup_branch_code_snapshot);
        $this->assertSame($branch->address, $order->pickup_address_snapshot);
        $this->assertSame($branch->business_hours, $order->pickup_business_hours_snapshot);
        $this->assertNull($order->ready_for_pickup_at);
        $this->assertNull($order->pickup_deadline_at);
        $this->assertDatabaseHas('order_items', ['order_id' => $order->id, 'warehouse_id' => $warehouse->id]);
        $this->assertDatabaseHas('inventory_reservations', ['order_id' => $order->id, 'warehouse_id' => $warehouse->id, 'status' => 'active']);
        $this->assertSame(0, InventoryMovement::where('reference_type', 'order')->where('reference_id', (string) $order->id)->count());
    }

    public function test_branch_changes_do_not_change_order_snapshot(): void
    {
        $branch = $this->branch('HISTORIA', true, true, true);
        $product = $this->product(2);
        Sanctum::actingAs($this->customer());
        $id = $this->postJson('/api/v1/orders', $this->payload($product, $branch->id))->assertCreated()->json('id');
        $snapshot = Order::findOrFail($id)->only(['pickup_branch_name_snapshot', 'pickup_address_snapshot', 'pickup_business_hours_snapshot', 'pickup_instructions_snapshot']);
        $branch->update(['name' => 'Nombre nuevo', 'address' => 'Dirección nueva', 'business_hours' => 'Otro horario', 'pickup_instructions' => 'Otras instrucciones']);
        $this->assertSame($snapshot, Order::findOrFail($id)->only(array_keys($snapshot)));
    }

    public function test_checkout_token_is_idempotent_and_does_not_duplicate_reservations(): void
    {
        $branch = $this->branch('IDEMP', true, true, true);
        $product = $this->product(3);
        $payload = $this->payload($product, $branch->id, 'same-token');
        Sanctum::actingAs($this->customer());
        $first = $this->postJson('/api/v1/orders', $payload)->assertCreated()->json('id');
        $invalidPayload = $payload;
        $invalidPayload['items'][0]['quantity'] = 0;
        $this->postJson('/api/v1/orders', $invalidPayload)->assertUnprocessable()->assertJsonValidationErrors('items.0.quantity');
        $second = $this->postJson('/api/v1/orders', $payload)->assertOk()->json('id');
        $this->assertSame($first, $second);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseCount('inventory_reservations', 1);
    }

    public function test_checkout_snapshots_product_name_for_tracking(): void
    {
        $branch = $this->branch('NAME-SNAPSHOT', true, true, true);
        $product = $this->product(3);
        $purchasedName = $product->name;
        $customer = $this->customer();
        Sanctum::actingAs($customer);

        $orderId = $this->postJson('/api/v1/orders', $this->payload($product, $branch->id))
            ->assertCreated()
            ->json('id');

        $item = Order::findOrFail($orderId)->items()->firstOrFail();
        $this->assertSame($purchasedName, $item->product_name);
        $product->update(['name' => 'Nombre cambiado después de la compra']);

        $this->getJson("/api/v1/orders/{$orderId}/tracking")
            ->assertOk()
            ->assertJsonPath('order.items.0.name', $purchasedName);
    }

    public function test_delivery_rejects_pickup_data_and_keeps_existing_address_flow(): void
    {
        $branch = $this->branch('DELIVERY', true, true, true);
        $product = $this->product(2);
        Sanctum::actingAs($this->customer());
        $payload = $this->payload($product, $branch->id);
        $payload['delivery_type'] = 'delivery';
        $payload['shipping_info'] = ['address' => 'Av. Cliente 123', 'city' => 'Lima', 'phone' => '999'];
        $this->postJson('/api/v1/orders', $payload)->assertUnprocessable()->assertJsonValidationErrors('pickup_branch_id');
        unset($payload['pickup_branch_id']);
        $payload = $this->withShippingCoverage($payload);
        $this->postJson('/api/v1/orders', $payload)->assertCreated()->assertJsonPath('delivery_type', 'delivery')->assertJsonPath('pickup_branch_id', null)->assertJsonPath('shipping_info.address', 'Av. Cliente 123');
    }

    public function test_business_deadline_counts_ten_weekdays_excluding_ready_day_and_weekends(): void
    {
        $service = app(PickupDeadlineService::class);
        $this->assertSame('2026-08-21', $service->calculate(CarbonImmutable::parse('2026-08-07 10:00:00'))->toDateString());
        $this->assertSame('2026-08-21', $service->calculate(CarbonImmutable::parse('2026-08-08 10:00:00'))->toDateString());
        $this->assertTrue($service->calculate(CarbonImmutable::parse('2026-08-08'))->isEndOfDay());
    }

    public function test_pickup_operational_actions_set_deadline_and_prevent_invalid_or_duplicate_pickup(): void
    {
        [$admin,$order] = $this->preparedPickupOrder();
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/orders/{$order->id}/fulfillment/picked-up")->assertUnprocessable();
        $ready = $this->postJson("/api/v1/admin/orders/{$order->id}/fulfillment/ready-for-pickup")->assertOk()->assertJsonPath('fulfillment.pickup_deadline_status', 'within_deadline');
        $this->assertNotNull($ready->json('order.ready_for_pickup_at'));
        $this->assertNotNull($ready->json('order.pickup_deadline_at'));
        $this->postJson("/api/v1/admin/orders/{$order->id}/fulfillment/picked-up")->assertOk()->assertJsonPath('fulfillment.pickup_deadline_status', 'picked_up');
        $this->postJson("/api/v1/admin/orders/{$order->id}/fulfillment/picked-up")->assertUnprocessable();
    }

    public function test_pago_en_sede_pickup_can_be_prepared_unpaid_and_collected_atomically_at_pickup(): void
    {
        $admin = $this->admin();
        $branch = $this->branch('PAGO-SEDE'.Str::random(3), true, true, true);
        $product = $this->product(5);
        $customer = $this->customer();
        Sanctum::actingAs($customer);
        $orderId = $this->postJson('/api/v1/orders', array_merge($this->payload($product, $branch->id), ['payment_method' => 'pago_en_sede']))
            ->assertCreated()->json('id');
        $order = Order::with('items.reservation')->findOrFail($orderId);
        $item = $order->items->sole();
        $inventoryBefore = $this->inventory($product);

        Sanctum::actingAs($customer);
        $this->getJson("/api/v1/admin/orders/{$order->id}/fulfillment")->assertForbidden();
        $this->postJson("/api/v1/admin/orders/{$order->id}/fulfillment/start-preparation")->assertForbidden();
        $this->postJson("/api/v1/admin/orders/{$order->id}/fulfillment/picked-up", ['money_received' => true, 'collection_method' => 'cash'])->assertForbidden();

        // Collection authority remains on the established admin fulfillment route; it does not grant Treasury route access.
        $treasury = User::factory()->create(['role' => 'treasury']);
        Sanctum::actingAs($treasury);
        $this->getJson('/api/v1/treasury/payment-submissions')->assertOk();
        $this->getJson("/api/v1/admin/orders/{$order->id}/fulfillment")->assertForbidden();
        $this->postJson("/api/v1/admin/orders/{$order->id}/fulfillment/start-preparation")->assertForbidden();
        $this->postJson("/api/v1/admin/orders/{$order->id}/fulfillment/picked-up", ['money_received' => true, 'collection_method' => 'cash'])->assertForbidden();
        $transfer = Order::create([
            'user_id' => $customer->id,
            'status' => 'confirmed',
            'total' => '20.00',
            'shipping_info' => [],
            'payment_method' => 'transferencia',
            'payment_status' => 'pending',
            'delivery_type' => 'pickup',
            'fulfillment_status' => Order::FULFILLMENT_RESERVED,
            'tracking_status' => 'confirmed',
        ]);
        $this->postJson("/api/v1/admin/orders/{$transfer->id}/fulfillment/approve-transfer")->assertForbidden();

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/treasury/payment-submissions')->assertForbidden();
        $this->getJson("/api/v1/admin/orders/{$order->id}/fulfillment")
            ->assertOk()->assertJsonPath('fulfillment.actions.start_preparation', true);
        $this->postJson("/api/v1/admin/orders/{$order->id}/fulfillment/start-preparation")
            ->assertOk()->assertJsonPath('fulfillment.status', 'preparing')->assertJsonPath('fulfillment.payment_status', 'pending');
        $inventoryAfterStart = $this->inventory($product);
        $this->assertSame((int) $inventoryBefore->quantity - 2, (int) $inventoryAfterStart->quantity);
        $this->assertSame(0, (int) $inventoryAfterStart->reserved_quantity);
        $this->assertDatabaseHas('inventory_reservations', ['order_item_id' => $item->id, 'status' => InventoryReservation::CONSUMED]);
        $this->assertSame(1, InventoryMovement::where('idempotency_key', 'sale-order-item-'.$item->id)->count());
        $this->assertDatabaseCount('payment_transactions', 0);

        $base = "/api/v1/admin/orders/{$order->id}";
        $this->postJson($base.'/picking/start')->assertOk();
        $this->patchJson($base.'/picking/items/'.$item->id, ['picked_quantity' => $item->quantity])->assertOk();
        $this->postJson($base.'/picking/complete')->assertOk();
        $this->postJson($base.'/packing/start')->assertOk();
        $this->patchJson($base.'/packing/items/'.$item->id, ['packed_quantity' => $item->quantity])->assertOk();
        $this->postJson($base.'/packing/complete')->assertOk();
        $this->postJson("/api/v1/admin/orders/{$order->id}/fulfillment/ready-for-pickup")
            ->assertOk()->assertJsonPath('fulfillment.status', 'ready')->assertJsonPath('fulfillment.payment_status', 'pending');

        $this->postJson("/api/v1/admin/orders/{$order->id}/fulfillment/picked-up")->assertUnprocessable();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'fulfillment_status' => Order::FULFILLMENT_READY, 'payment_status' => 'pending']);
        $this->assertDatabaseCount('payment_transactions', 0);

        $this->postJson("/api/v1/admin/orders/{$order->id}/fulfillment/picked-up", ['money_received' => true, 'collection_method' => 'cash'])
            ->assertOk()->assertJsonPath('fulfillment.status', 'delivered')->assertJsonPath('fulfillment.payment_status', 'approved');
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'tracking_status' => 'picked_up', 'payment_status' => 'approved']);
        $this->assertDatabaseHas('payment_transactions', [
            'order_id' => $order->id,
            'payment_method' => 'pago_en_sede',
            'transaction_type' => PaymentTransaction::PAYMENT,
            'status' => PaymentTransaction::APPROVED,
            'amount' => $order->total,
            'idempotency_key' => 'cod-collection-order-'.$order->id,
            'currency' => 'PEN',
            'collection_method' => 'cash',
            'collected_by' => $admin->id,
            'confirmed_by' => $admin->id,
        ]);
        $collection = PaymentTransaction::where('idempotency_key', 'cod-collection-order-'.$order->id)->firstOrFail();
        $this->assertNotNull($collection->collected_at);
        $this->assertNotNull($collection->confirmed_at);
        $this->assertSame('delivery_confirmation', data_get($collection->metadata, 'source'));
        $this->assertSame((string) $order->total, data_get($collection->metadata, 'order_total_snapshot'));
        $this->assertSame(1, PaymentTransaction::where('order_id', $order->id)->where('transaction_type', PaymentTransaction::PAYMENT)->where('status', PaymentTransaction::APPROVED)->count());
        $this->assertSame(1, InventoryMovement::where('idempotency_key', 'sale-order-item-'.$item->id)->count());
        $this->assertSame((int) $inventoryAfterStart->quantity, (int) $this->inventory($product)->quantity);

        $this->postJson("/api/v1/admin/orders/{$order->id}/fulfillment/picked-up", ['money_received' => true, 'collection_method' => 'cash'])->assertUnprocessable();
        $this->assertSame(1, PaymentTransaction::where('order_id', $order->id)->where('transaction_type', PaymentTransaction::PAYMENT)->count());
        $this->assertSame(1, InventoryMovement::where('idempotency_key', 'sale-order-item-'.$item->id)->count());
    }

    public function test_pickup_does_not_accept_approved_projection_without_full_payment_evidence(): void
    {
        $admin = $this->admin();
        $branch = $this->branch('PAGO-SIN-EVIDENCIA'.Str::random(3), true, true, true);
        $product = $this->product(4);
        Sanctum::actingAs($this->customer());
        $orderId = $this->postJson('/api/v1/orders', $this->payload($product, $branch->id))->assertCreated()->json('id');
        $order = Order::with('items')->findOrFail($orderId);
        $order->update(['payment_status' => 'approved', 'paid_at' => now()]);
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/orders/{$orderId}/fulfillment/start-preparation")->assertOk();
        $item = $order->items->sole();
        $base = "/api/v1/admin/orders/{$orderId}";
        $this->postJson($base.'/picking/start')->assertOk();
        $this->patchJson($base.'/picking/items/'.$item->id, ['picked_quantity' => $item->quantity])->assertOk();
        $this->postJson($base.'/picking/complete')->assertOk();
        $this->postJson($base.'/packing/start')->assertOk();
        $this->patchJson($base.'/packing/items/'.$item->id, ['packed_quantity' => $item->quantity])->assertOk();
        $this->postJson($base.'/packing/complete')->assertOk();
        $this->postJson("/api/v1/admin/orders/{$orderId}/fulfillment/ready-for-pickup")->assertOk();

        $this->postJson("/api/v1/admin/orders/{$orderId}/fulfillment/picked-up")->assertUnprocessable();
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'fulfillment_status' => Order::FULFILLMENT_READY]);
        $this->assertDatabaseCount('payment_transactions', 0);
    }

    public function test_unpaid_pago_en_sede_cannot_prepare_if_the_order_is_not_pickup(): void
    {
        $admin = $this->admin();
        $branch = $this->branch('PAGO-SEDE-REGLA'.Str::random(3), true, true, true);
        $product = $this->product(3);
        Sanctum::actingAs($this->customer());
        $orderId = $this->postJson('/api/v1/orders', array_merge($this->payload($product, $branch->id), ['payment_method' => 'pago_en_sede']))
            ->assertCreated()->json('id');
        $order = Order::with('items.reservation')->findOrFail($orderId);
        $order->update(['delivery_type' => 'delivery']);
        $movementCountBefore = InventoryMovement::count();
        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/admin/orders/{$orderId}/fulfillment")
            ->assertOk()->assertJsonPath('fulfillment.actions.start_preparation', false);
        $this->postJson("/api/v1/admin/orders/{$orderId}/fulfillment/start-preparation")->assertUnprocessable();
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'fulfillment_status' => Order::FULFILLMENT_RESERVED, 'payment_status' => 'pending']);
        $this->assertDatabaseHas('inventory_reservations', ['order_id' => $orderId, 'status' => InventoryReservation::ACTIVE]);
        $this->assertSame(3, (int) $this->inventory($product)->quantity);
        $this->assertDatabaseCount('order_handling_processes', 0);
        $this->assertSame($movementCountBefore, InventoryMovement::count());
    }

    public function test_expired_pago_en_sede_pickup_reservation_stays_blocked(): void
    {
        $admin = $this->admin();
        $branch = $this->branch('PAGO-SEDE-VENCIDA'.Str::random(3), true, true, true);
        $product = $this->product(3);
        Sanctum::actingAs($this->customer());
        $orderId = $this->postJson('/api/v1/orders', array_merge($this->payload($product, $branch->id), ['payment_method' => 'pago_en_sede']))
            ->assertCreated()->json('id');
        $order = Order::with('items.reservation')->findOrFail($orderId);
        InventoryReservation::where('order_id', $orderId)->update(['expires_at' => now()->subSecond()]);
        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/admin/orders/{$orderId}/fulfillment")
            ->assertOk()->assertJsonPath('fulfillment.reservation_status', InventoryReservation::EXPIRED)
            ->assertJsonPath('fulfillment.actions.start_preparation', false);
        $this->postJson("/api/v1/admin/orders/{$orderId}/fulfillment/start-preparation")->assertUnprocessable();
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'fulfillment_status' => Order::FULFILLMENT_RESERVED, 'payment_status' => 'pending']);
        $this->assertDatabaseHas('inventory_reservations', ['order_id' => $orderId, 'status' => InventoryReservation::ACTIVE]);
        $this->assertSame(3, (int) $this->inventory($product)->quantity);
        $this->assertDatabaseCount('order_handling_processes', 0);
    }

    public function test_incoherent_existing_payment_cannot_partially_finalize_pickup(): void
    {
        $admin = $this->admin();
        $branch = $this->branch('PAGO-SEDE-ROLLBACK'.Str::random(3), true, true, true);
        $product = $this->product(3);
        Sanctum::actingAs($this->customer());
        $orderId = $this->postJson('/api/v1/orders', array_merge($this->payload($product, $branch->id), ['payment_method' => 'pago_en_sede']))
            ->assertCreated()->json('id');
        $order = Order::with('items')->findOrFail($orderId);
        $item = $order->items->sole();
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/orders/{$orderId}/fulfillment/start-preparation")->assertOk();
        $base = "/api/v1/admin/orders/{$orderId}";
        $this->postJson($base.'/picking/start')->assertOk();
        $this->patchJson($base.'/picking/items/'.$item->id, ['picked_quantity' => $item->quantity])->assertOk();
        $this->postJson($base.'/picking/complete')->assertOk();
        $this->postJson($base.'/packing/start')->assertOk();
        $this->patchJson($base.'/packing/items/'.$item->id, ['packed_quantity' => $item->quantity])->assertOk();
        $this->postJson($base.'/packing/complete')->assertOk();
        $this->postJson("/api/v1/admin/orders/{$orderId}/fulfillment/ready-for-pickup")->assertOk();
        PaymentTransaction::query()->create([
            'order_id' => $orderId,
            'payment_method' => 'pago_en_sede',
            'transaction_type' => PaymentTransaction::PAYMENT,
            'status' => PaymentTransaction::APPROVED,
            'amount' => '1.00',
            'currency' => 'PEN',
            'idempotency_key' => 'malformed-pickup-payment-'.$orderId,
            'approved_scope_key' => PaymentTransaction::approvedScopeKeyForOrder((int) $orderId),
            'confirmed_at' => now(),
        ]);

        $this->postJson("/api/v1/admin/orders/{$orderId}/fulfillment/picked-up", ['money_received' => true, 'collection_method' => 'cash'])->assertUnprocessable();
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'fulfillment_status' => Order::FULFILLMENT_READY, 'payment_status' => 'pending', 'picked_up_at' => null]);
        $this->assertDatabaseHas('payment_transactions', ['idempotency_key' => 'malformed-pickup-payment-'.$orderId, 'amount' => '1.00']);
        $this->assertDatabaseMissing('payment_transactions', ['idempotency_key' => 'cod-collection-order-'.$orderId]);
        $this->assertSame(1, InventoryMovement::where('idempotency_key', 'sale-order-item-'.$item->id)->count());
    }

    public function test_pickup_accepts_card_only_after_a_full_approved_transaction_exists(): void
    {
        config()->set('payment.default_gateway', 'mock');
        config()->set('payment.mock.enabled', true);
        $admin = $this->admin();
        $branch = $this->branch('TARJETA-SEDE'.Str::random(3), true, true, true);
        $product = $this->product(4);
        Sanctum::actingAs($this->customer());
        $orderId = $this->postJson('/api/v1/orders', array_merge($this->payload($product, $branch->id), ['payment_method' => 'card']))
            ->assertCreated()->json('id');
        $order = Order::with('items')->findOrFail($orderId);
        $item = $order->items->sole();
        $this->postJson('/api/v1/payment/webhook', ['payment_id' => 'QA-PICKUP-CARD-'.$orderId, 'order_id' => $orderId])->assertOk();
        $payment = PaymentTransaction::where('order_id', $orderId)->where('status', PaymentTransaction::APPROVED)->firstOrFail();
        $this->assertSame($order->total, $payment->amount);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/orders/{$orderId}/fulfillment/start-preparation")->assertOk();
        $base = "/api/v1/admin/orders/{$orderId}";
        $this->postJson($base.'/picking/start')->assertOk();
        $this->patchJson($base.'/picking/items/'.$item->id, ['picked_quantity' => $item->quantity])->assertOk();
        $this->postJson($base.'/picking/complete')->assertOk();
        $this->postJson($base.'/packing/start')->assertOk();
        $this->patchJson($base.'/packing/items/'.$item->id, ['packed_quantity' => $item->quantity])->assertOk();
        $this->postJson($base.'/packing/complete')->assertOk();
        $this->postJson("/api/v1/admin/orders/{$orderId}/fulfillment/ready-for-pickup")->assertOk();
        $this->postJson("/api/v1/admin/orders/{$orderId}/fulfillment/picked-up")->assertOk();

        $this->assertDatabaseHas('orders', ['id' => $orderId, 'payment_status' => 'approved', 'tracking_status' => 'picked_up']);
        $this->assertSame(1, PaymentTransaction::where('order_id', $orderId)->where('transaction_type', PaymentTransaction::PAYMENT)->where('status', PaymentTransaction::APPROVED)->count());
        $this->assertDatabaseMissing('payment_transactions', ['idempotency_key' => 'cod-collection-order-'.$orderId]);
        $this->assertSame(1, InventoryMovement::where('idempotency_key', 'sale-order-item-'.$item->id)->count());
    }

    public function test_delivery_cannot_use_pickup_actions_and_customer_is_forbidden(): void
    {
        $admin = $this->admin();
        $delivery = Order::create(['user_id' => $this->customer()->id, 'status' => 'confirmed', 'total' => 10, 'shipping_info' => ['address' => 'Av. Uno', 'city' => 'Lima'], 'payment_method' => 'transferencia', 'payment_status' => 'approved', 'delivery_type' => 'delivery', 'tracking_status' => 'processing', 'fulfillment_status' => 'preparing']);
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/orders/{$delivery->id}/fulfillment/ready-for-pickup")->assertUnprocessable();
        Sanctum::actingAs($this->customer());
        $this->postJson("/api/v1/admin/orders/{$delivery->id}/fulfillment/picked-up")->assertForbidden();

        $inactiveAdmin = User::factory()->create(['role' => 'admin', 'is_active' => false]);
        Sanctum::actingAs($inactiveAdmin);
        $this->getJson("/api/v1/admin/orders/{$delivery->id}/fulfillment")
            ->assertForbidden()->assertJsonPath('code', 'account_inactive');
        $this->postJson("/api/v1/admin/orders/{$delivery->id}/fulfillment/start-preparation")
            ->assertForbidden()->assertJsonPath('code', 'account_inactive');
        $this->postJson("/api/v1/admin/orders/{$delivery->id}/fulfillment/picked-up")
            ->assertForbidden()->assertJsonPath('code', 'account_inactive');
    }

    public function test_expired_paid_pickup_is_derived_without_canceling_or_touching_inventory(): void
    {
        [$admin,$order] = $this->preparedPickupOrder();
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/orders/{$order->id}/fulfillment/ready-for-pickup")->assertOk();
        $order->refresh()->update(['pickup_deadline_at' => now()->subDay()]);
        $movements = InventoryMovement::count();
        Sanctum::actingAs($order->user);
        $this->getJson("/api/v1/orders/{$order->id}/tracking")->assertOk()->assertJsonPath('order.pickup.deadline_status', 'expired');
        $this->assertSame('approved', $order->refresh()->payment_status);
        $this->assertNotSame('canceled', $order->status);
        $this->assertSame($movements, InventoryMovement::count());
    }

    public function test_legacy_order_serializes_as_delivery_without_fabricated_pickup_snapshot(): void
    {
        $customer = $this->customer();
        $order = Order::create(['user_id' => $customer->id, 'status' => 'pending', 'total' => 12, 'shipping_info' => ['address' => 'Histórica', 'city' => 'Lima'], 'payment_method' => 'transferencia', 'delivery_type' => 'delivery', 'tracking_status' => 'pending']);
        Sanctum::actingAs($customer);
        $this->getJson("/api/v1/orders/{$order->id}")->assertOk()->assertJsonPath('delivery_type', 'delivery')->assertJsonPath('pickup_branch_id', null)->assertJsonPath('subtotal', '12.00');
    }

    private function preparedPickupOrder(): array
    {
        $admin = $this->admin();
        $branch = $this->branch('OPERATIVA'.Str::random(3), true, true, true);
        $product = $this->product(3);
        $customer = $this->customer();
        Sanctum::actingAs($customer);
        $id = $this->postJson('/api/v1/orders', $this->payload($product, $branch->id))->assertCreated()->json('id');
        $order = Order::findOrFail($id);
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/orders/{$id}/fulfillment/approve-transfer")->assertOk();
        PaymentTransaction::query()->create([
            'order_id' => $id,
            'payment_method' => 'transferencia',
            'transaction_type' => PaymentTransaction::PAYMENT,
            'status' => PaymentTransaction::APPROVED,
            'amount' => '10.00',
            'currency' => 'PEN',
            'idempotency_key' => 'pickup-approved-transfer-part-1-'.$id,
            'confirmed_at' => now(),
        ]);
        PaymentTransaction::query()->create([
            'order_id' => $id,
            'payment_method' => 'transferencia',
            'transaction_type' => PaymentTransaction::PAYMENT,
            'status' => PaymentTransaction::APPROVED,
            'amount' => '10.00',
            'currency' => 'PEN',
            'idempotency_key' => 'pickup-approved-transfer-part-2-'.$id,
            'approved_scope_key' => PaymentTransaction::approvedScopeKeyForOrder((int) $id),
            'confirmed_at' => now(),
        ]);
        $this->postJson("/api/v1/admin/orders/{$id}/fulfillment/start-preparation")->assertOk();
        $process = OrderHandlingProcess::where('order_id', $id)->firstOrFail();
        $process->update(['picking_status' => 'completed', 'packing_status' => 'completed']);
        OrderHandlingItem::where('order_handling_process_id', $process->id)->get()->each(fn ($item) => $item->update(['picked_quantity' => $item->ordered_quantity, 'packed_quantity' => $item->ordered_quantity]));

        return [$admin, $order->refresh()];
    }

    private function payload(Product $product, ?int $branchId, ?string $token = null): array
    {
        return ['checkout_token' => $token ?? (string) Str::uuid(), 'delivery_type' => 'pickup', 'pickup_branch_id' => $branchId, 'shipping_info' => ['phone' => '999111222'], 'payment_method' => 'transferencia', 'items' => [['product_id' => $product->id, 'quantity' => 2]]];
    }

    private function branch(string $code, bool $active, bool $pickup, bool $public): Branch
    {
        return Branch::create(['code' => $code, 'name' => 'Sede '.$code, 'address' => 'Av. Real 123', 'department' => 'Lima', 'province' => 'Lima', 'district' => 'Miraflores', 'business_hours' => 'Lunes a viernes 09:00-18:00', 'pickup_instructions' => 'Presentar número de pedido', 'allows_pickup' => $pickup, 'serves_public' => $public, 'is_active' => $active]);
    }

    private function product(int $stock, float $price = 10): Product
    {
        $product = Product::create(['name' => 'Producto '.Str::random(5), 'slug' => 'pickup-'.Str::uuid(), 'sku' => 'PK-'.Str::upper(Str::random(8)), 'price' => $price, 'is_active' => true]);
        app(InventoryService::class)->initializeProduct($product, $stock, app(InventoryService::class)->defaultWarehouse());

        return $product;
    }

    private function inventory(Product $product): WarehouseInventory
    {
        return WarehouseInventory::query()
            ->where('product_id', $product->id)
            ->where('warehouse_id', app(InventoryService::class)->defaultWarehouse()->id)
            ->firstOrFail()
            ->refresh();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function customer(): User
    {
        return User::factory()->create(['role' => 'customer']);
    }
}
