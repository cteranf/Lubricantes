<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CatalogService;
use App\Models\ElectronicDocument;
use App\Models\ElectronicDocumentSpotAssessment;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\OrderFulfillmentHistory;
use App\Models\OrderItem;
use App\Models\OrderServiceExecutionEvent;
use App\Models\PaymentRefund;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Models\ProductPromotion;
use App\Models\ServiceSpotAssessment;
use App\Models\User;
use App\Models\WarehouseInventory;
use App\Services\CommercialOrderPdfService;
use App\Services\ElectronicInvoiceEligibility;
use App\Services\InventoryReservationExpirationService;
use App\Services\InventoryService;
use App\Services\TreasuryPaymentRefundService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ServiceOrderLinesTest extends TestCase
{
    use RefreshDatabase;

    public function test_service_only_checkout_uses_server_price_and_creates_no_inventory_or_delivery_work(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $branch = $this->branch();
        $service = $this->service('CAMBIO-ACEITE', 'Diagnóstico de alineación', '89.90');
        $service->forceFill(['unit_code' => 'ZZ', 'quantity_nature' => 'quantifiable'])->save();
        Sanctum::actingAs($customer);

        $cart = $this->postJson('/api/v1/cart', ['items' => [[
            'line_type' => 'service', 'service_id' => $service->id, 'quantity' => 2,
            'price' => '0.01', 'subtotal' => '0.02', 'tax_affectation' => '10',
        ]]])->assertOk()->assertJsonPath('items.0.line_type', 'service')
            ->assertJsonPath('items.0.applied_price', '89.90')
            ->assertJsonPath('valid', true);

        $response = $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(),
            'delivery_type' => 'pickup',
            'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia',
            'items' => [['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 2, 'price' => '0.01']],
        ])->assertCreated()->assertJsonPath('subtotal', '179.80')->assertJsonPath('total', '179.80');

        $order = Order::with('items')->findOrFail($response->json('id'));
        $this->assertSame('service', $order->items->sole()->line_type);
        $this->assertSame((int) $service->id, (int) $order->items->sole()->service_id);
        $this->assertSame('Diagnóstico de alineación', $order->items->sole()->line_name_snapshot);
        $this->assertSame('CAMBIO-ACEITE', $order->items->sole()->line_code_snapshot);
        $this->assertSame('ZZ', $order->items->sole()->service_unit_code_snapshot);
        $this->assertSame('quantifiable', $order->items->sole()->service_quantity_nature_snapshot);
        $this->assertNull($order->reserved_until);
        $this->assertSame('0', (string) InventoryReservation::where('order_id', $order->id)->count());
        $this->assertSame('0', (string) InventoryMovement::where('reference_type', 'order')->where('reference_id', (string) $order->id)->count());
        $this->assertSame(0, (int) Product::query()->sum('stock'));

        Sanctum::actingAs($customer);
        $tracking = $this->getJson('/api/v1/orders/'.$order->id.'/tracking')->assertOk()
            ->assertJsonPath('order.service_execution_status', 'pending_outside_delivery_flow')
            ->assertJsonPath('order.items.0.line_type', 'service')
            ->assertJsonPath('order.reservation_status', 'not_applicable')
            ->assertJsonPath('timeline.1.status', 'service_not_started');
        $this->assertNull($tracking->json('order.items.0.reservation'));

        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/orders/'.$order->id.'/fulfillment')
            ->assertOk()
            ->assertJsonPath('order.service_only', true)
            ->assertJsonPath('fulfillment.service_execution_status', 'pending_outside_delivery_flow')
            ->assertJsonPath('fulfillment.reservation_status', 'not_applicable')
            ->assertJsonPath('fulfillment.actions.start_preparation', false)
            ->assertJsonPath('order.items.0.line_type', 'service')
            ->assertJsonPath('order.items.0.name', 'Diagnóstico de alineación');

        $this->travel(90)->minutes();
        $expiration = app(InventoryReservationExpirationService::class)->expireDueReservations($order->id);
        $this->assertSame(0, $expiration['processed']);
        $this->assertSame('pending', $order->fresh()->status);
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/fulfillment/approve-transfer')->assertOk();
        $this->assertSame('approved', $order->fresh()->payment_status);
        $this->assertSame('reserved', $order->fresh()->effectiveFulfillmentStatus());
        $this->assertSame(0, InventoryMovement::query()->count());
        $this->assertSame(0, InventoryReservation::query()->count());

        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'payment_method' => 'transferencia',
            'transaction_type' => PaymentTransaction::PAYMENT,
            'status' => PaymentTransaction::APPROVED,
            'amount' => $order->total,
            'currency' => 'PEN',
            'idempotency_key' => 'service-only-commercial-pdf-'.$order->id,
            'manual_reference' => 'SYNTHETIC-SERVICE-PAYMENT',
            'confirmed_at' => now(),
        ]);
        Sanctum::actingAs($customer);
        $summaryPdf = $this->get('/api/v1/orders/'.$order->id.'/commercial-documents/summary')
            ->assertOk()->assertHeader('content-type', 'application/pdf')->getContent();
        $constancyPdf = $this->get('/api/v1/orders/'.$order->id.'/commercial-documents/payment-constancy')
            ->assertOk()->assertHeader('content-type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF-', $summaryPdf);
        $this->assertStringStartsWith('%PDF-', $constancyPdf);
        $this->assertStringContainsString('Producto o servicio', file_get_contents(resource_path('views/commercial-documents/order-summary.blade.php')));
        $this->writePdfArtifact('SERVICE_ONLY_SUMMARY_PDF_OUTPUT', $summaryPdf);
        $this->writePdfArtifact('SERVICE_ONLY_CONSTANCY_PDF_OUTPUT', $constancyPdf);
    }

    public function test_non_quantifiable_service_quantity_must_be_one_and_legacy_unitless_service_remains_commercially_sellable(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $branch = $this->branch();
        $unitless = $this->service('LEGACY-UNITLESS', 'Servicio histórico sin unidad', '22.00');
        $nonQuantifiable = $this->service('NO-CUANTIFICABLE', 'Diagnóstico integral', '70.00');
        $nonQuantifiable->forceFill(['unit_code' => 'ZZ', 'quantity_nature' => 'non_quantifiable'])->save();
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(), 'delivery_type' => 'pickup', 'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia', 'items' => [['line_type' => 'service', 'service_id' => $nonQuantifiable->id, 'quantity' => 2]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');

        $created = $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(), 'delivery_type' => 'pickup', 'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia', 'items' => [['line_type' => 'service', 'service_id' => $unitless->id, 'quantity' => 1]],
        ])->assertCreated();
        $item = OrderItem::query()->where('order_id', $created->json('id'))->sole();
        $this->assertNull($item->service_unit_code_snapshot);
        $this->assertNull($item->service_quantity_nature_snapshot);
    }

    public function test_service_only_order_can_be_operationally_cancelled_then_refunded_once_by_treasury(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $treasury = User::factory()->create(['role' => 'treasury', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $branch = $this->branch();
        $service = $this->service('REFUND-SVC', 'Servicio sintético sujeto a revisión', '89.90');
        Sanctum::actingAs($customer);

        $created = $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(),
            'delivery_type' => 'pickup',
            'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia',
            'items' => [['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 2]],
        ])->assertCreated()->assertJsonPath('total', '179.80');
        $order = Order::with('items')->findOrFail($created->json('id'));
        $this->assertSame('service', $order->items->sole()->line_type);

        $confirmedAt = now();
        $payment = PaymentTransaction::forceCreate([
            'order_id' => $order->id,
            'gateway' => 'manual',
            'payment_method' => 'transferencia',
            'transaction_type' => PaymentTransaction::PAYMENT,
            'status' => PaymentTransaction::APPROVED,
            'amount' => $order->total,
            'currency' => 'PEN',
            'idempotency_key' => 'service-only-refund-payment-'.$order->id,
            'approved_scope_key' => PaymentTransaction::approvedScopeKeyForOrder((int) $order->id),
            'confirmed_by' => $treasury->id,
            'confirmed_at' => $confirmedAt,
        ]);
        $order->forceFill(['payment_status' => 'approved', 'paid_at' => $confirmedAt])->save();
        $order->refresh();

        $this->assertSame('approved', $order->payment_status);
        $this->assertSame('pending', $order->status);
        $this->assertSame(Order::FULFILLMENT_RESERVED, $order->getRawOriginal('fulfillment_status'));
        $this->assertSame('approved', $payment->status);
        $this->assertSame('179.80', $payment->amount);
        $this->assertSame(PaymentTransaction::approvedScopeKeyForOrder((int) $order->id), $payment->getRawOriginal('approved_scope_key'));

        $inventoryBefore = $this->serviceRefundInventorySnapshot($order);
        Sanctum::actingAs($admin);
        $cancel = $this->postJson('/api/v1/admin/orders/'.$order->id.'/fulfillment/cancel', ['reason' => 'QA: cancelación operativa de servicio'])->assertOk();
        $cancel->assertJsonPath('fulfillment.actions.cancel', false);
        $this->getJson('/api/v1/admin/orders/'.$order->id.'/fulfillment')->assertOk()
            ->assertJsonPath('order.items.0.execution_status', 'cancelled');
        $this->assertSame('approved', $order->fresh()->payment_status);
        $this->assertSame('canceled', $order->fresh()->status);
        $this->assertSame(Order::FULFILLMENT_CANCELED, $order->fresh()->fulfillment_status);
        $eventCount = OrderServiceExecutionEvent::query()->where('order_item_id', $order->items->sole()->id)->count();
        $historyCount = OrderFulfillmentHistory::query()->where('order_id', $order->id)->count();
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/fulfillment/cancel', ['reason' => 'Repetición'])->assertOk();
        $this->assertSame($eventCount, OrderServiceExecutionEvent::query()->where('order_item_id', $order->items->sole()->id)->count());
        $this->assertSame($historyCount, OrderFulfillmentHistory::query()->where('order_id', $order->id)->count());

        $refundService = app(TreasuryPaymentRefundService::class);
        $pending = $refundService->markPending($order->fresh(), $treasury, 'Solicitud sintética QA');
        $this->assertSame($pending->id, $refundService->markPending($order->fresh(), $treasury, 'Solicitud sintética QA')->id);
        $this->assertSame('refund_pending', $order->fresh()->payment_status);
        $this->assertSame(0, PaymentTransaction::query()->where('order_id', $order->id)->where('transaction_type', PaymentTransaction::REFUND)->count());
        $completed = $refundService->complete($pending->id, (int) $treasury->id, 'SYNTHETIC-REFUND-SERVICE');
        $this->assertSame(PaymentRefund::COMPLETED, $completed->status);
        $this->assertSame(PaymentRefund::COMPLETED, $refundService->complete($pending->id, (int) $treasury->id, 'SYNTHETIC-REFUND-SERVICE')->status);
        $this->assertSame('refunded', $order->fresh()->payment_status);
        $this->assertSame($inventoryBefore, $this->serviceRefundInventorySnapshot($order));
        $this->assertSame(1, PaymentRefund::query()->where('original_payment_transaction_id', $payment->id)->count());
        $this->assertSame(1, PaymentTransaction::query()->where('order_id', $order->id)->where('transaction_type', PaymentTransaction::REFUND)->count());

        $availability = app(CommercialOrderPdfService::class)->availability($order->fresh());
        $this->assertTrue($availability['payment_constancy_available']);
        $this->assertSame('179.80', $availability['approved_amount']);
        $this->assertSame('179.80', $availability['refunded_amount']);
        $this->assertSame('0.00', $availability['net_received_amount']);
        $this->assertSame('Pedido reembolsado', $availability['payment_progress_label']);

        Sanctum::actingAs($customer);
        $constancy = $this->get('/api/v1/orders/'.$order->id.'/commercial-documents/payment-constancy')
            ->assertOk()->assertHeader('content-type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF-', $constancy);
    }

    public function test_service_execution_transitions_are_audited_and_block_cancel_after_start_or_for_unknown_history(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $order = $this->serviceOnlyOrder($customer, $this->branch(), $this->service('EXEC-SVC', 'Servicio ejecución', '50.00'));
        $line = $order->items->sole();
        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/service-lines/'.$line->id.'/start')->assertForbidden();
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/service-lines/'.$line->id.'/complete')->assertUnprocessable();
        $technician = User::factory()->create(['role' => 'service_technician', 'is_active' => true]);
        $this->approveServiceOrder($order, $admin);
        $this->authorizeTechnician($admin, $order, $technician);
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/service-lines/'.$line->id.'/start', ['observation' => 'Inicio QA'])->assertOk()
            ->assertJsonPath('execution_status', 'in_progress');
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/service-lines/'.$line->id.'/start')->assertOk();
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/fulfillment/cancel', ['reason' => 'No cancelar'])->assertUnprocessable();
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/service-lines/'.$line->id.'/complete', ['observation' => 'Fin QA'])->assertOk()
            ->assertJsonPath('execution_status', 'completed');
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/service-lines/'.$line->id.'/complete')->assertOk();
        $this->assertSame(3, OrderServiceExecutionEvent::query()->where('order_item_id', $line->id)->count());

        $unknownOrder = $this->serviceOnlyOrder($customer, $this->branch(), $this->service('UNKNOWN-SVC', 'Servicio histórico', '25.00'));
        $unknownLine = OrderItem::query()->create([
            'order_id' => $unknownOrder->id, 'line_type' => 'service', 'service_id' => $this->service('UNKNOWN-SVC-2', 'Servicio sin historial', '10.00')->id,
            'product_name' => 'Servicio sin historial', 'line_name_snapshot' => 'Servicio sin historial', 'line_code_snapshot' => 'UNKNOWN-SVC-2',
            'quantity' => 1, 'price' => '10.00', 'regular_price' => '10.00', 'subtotal' => '10.00',
        ]);
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/orders/'.$unknownOrder->id.'/fulfillment')->assertOk()
            ->assertJsonPath('order.items.1.execution_status', 'unknown')
            ->assertJsonPath('fulfillment.actions.cancel', false);
        $this->postJson('/api/v1/admin/orders/'.$unknownOrder->id.'/fulfillment/cancel', ['reason' => 'Bloqueo histórico'])->assertUnprocessable();
    }

    public function test_unpaid_service_order_cancels_without_inventory_and_mixed_order_blocks_cancel_after_service_start(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $branch = $this->branch();
        $service = $this->service('CANCEL-SVC', 'Servicio cancelable', '30.00');
        $unpaid = $this->serviceOnlyOrder($customer, $branch, $service);
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/orders/'.$unpaid->id.'/fulfillment/cancel', ['reason' => 'Cliente desistió'])->assertOk();
        $this->assertSame('pending', $unpaid->fresh()->payment_status);
        $this->assertSame('cancelled', $unpaid->items->sole()->load('serviceExecutionEvents')->serviceExecutionStatus());
        $this->assertSame(0, InventoryReservation::query()->where('order_id', $unpaid->id)->count());
        $this->assertSame(0, InventoryMovement::query()->where('reference_id', (string) $unpaid->id)->count());

        $product = Product::create(['name' => 'Producto mixto QA', 'slug' => 'mixed-'.Str::uuid(), 'sku' => 'MIX-'.Str::upper(Str::random(6)), 'price' => '12.00', 'is_active' => true]);
        $warehouse = app(InventoryService::class)->defaultWarehouse();
        app(InventoryService::class)->initializeProduct($product, 3, $warehouse);
        Sanctum::actingAs($customer);
        $created = $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(), 'delivery_type' => 'pickup', 'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia',
            'items' => [['product_id' => $product->id, 'quantity' => 1], ['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated();
        $mixed = Order::with('items')->findOrFail($created->json('id'));
        $serviceLine = $mixed->items->firstWhere('line_type', 'service');
        Sanctum::actingAs($admin);
        $technician = User::factory()->create(['role' => 'service_technician', 'is_active' => true]);
        $this->approveServiceOrder($mixed, $admin);
        $this->authorizeTechnician($admin, $mixed, $technician);
        $this->postJson('/api/v1/admin/orders/'.$mixed->id.'/service-lines/'.$serviceLine->id.'/start')->assertOk();
        $this->getJson('/api/v1/admin/orders/'.$mixed->id.'/fulfillment')->assertOk()->assertJsonPath('fulfillment.actions.cancel', false);
        $this->postJson('/api/v1/admin/orders/'.$mixed->id.'/fulfillment/cancel', ['reason' => 'Debe bloquearse'])->assertUnprocessable();
        $this->assertSame('pending', $mixed->fresh()->status);
        $this->assertSame(0, InventoryMovement::query()->where('reference_id', (string) $mixed->id)->count());
        $this->assertSame(1, InventoryReservation::query()->where('order_id', $mixed->id)->where('status', 'active')->count());
        $balance = WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->firstOrFail();
        $this->assertSame(3, (int) $balance->quantity);
        $this->assertSame(1, (int) $balance->reserved_quantity);
        $this->assertSame(0, OrderFulfillmentHistory::query()->where('order_id', $mixed->id)->where('to_status', 'canceled')->count());
    }

    public function test_mixed_order_cancellation_returns_only_product_inventory_when_service_is_unstarted(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $branch = $this->branch();
        $service = $this->service('MIX-CANCEL-SVC', 'Servicio mixto sin iniciar', '30.00');
        $product = Product::create(['name' => 'Producto mixto a reponer', 'slug' => 'mixed-return-'.Str::uuid(), 'sku' => 'MIXRET-'.Str::upper(Str::random(6)), 'price' => '12.00', 'is_active' => true]);
        $warehouse = app(InventoryService::class)->defaultWarehouse();
        app(InventoryService::class)->initializeProduct($product, 3, $warehouse);

        Sanctum::actingAs($customer);
        $created = $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(),
            'delivery_type' => 'pickup',
            'pickup_branch_id' => $branch->id,
            'payment_method' => 'pago_en_sede',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
                ['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1],
            ],
        ])->assertCreated();
        $order = Order::with('items')->findOrFail($created->json('id'));
        $serviceLine = $order->items->firstWhere('line_type', 'service');

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/fulfillment/start-preparation')->assertOk();
        $this->assertSame(2, (int) WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->value('quantity'));
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/fulfillment/cancel', ['reason' => 'Cancelación mixta QA'])->assertOk();
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/fulfillment/cancel', ['reason' => 'Repetición QA'])->assertOk();

        $balance = WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->firstOrFail();
        $this->assertSame(3, (int) $balance->quantity);
        $this->assertSame(0, (int) $balance->reserved_quantity);
        $this->assertSame(1, InventoryMovement::query()->where('type', 'cancellation_return')->where('reference_id', (string) $order->id)->count());
        $this->assertSame('cancelled', $serviceLine->load('serviceExecutionEvents')->serviceExecutionStatus());
        $this->assertSame(2, OrderServiceExecutionEvent::query()->where('order_item_id', $serviceLine->id)->count());
        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame(1, OrderFulfillmentHistory::query()->where('order_id', $order->id)->where('to_status', 'canceled')->count());
        $this->assertSame(0, InventoryMovement::query()->where('order_item_id', $serviceLine->id)->count());
    }

    public function test_service_execution_audit_is_immutable_even_for_bulk_updates_and_deletes(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $order = $this->serviceOnlyOrder($customer, $this->branch(), $this->service('AUDIT-SVC', 'Servicio auditado', '15.00'));
        $event = OrderServiceExecutionEvent::query()->where('order_item_id', $order->items->sole()->id)->sole();
        $technician = User::factory()->create(['role' => 'service_technician', 'is_active' => true]);
        $this->approveServiceOrder($order, $admin);
        $this->authorizeTechnician($admin, $order, $technician);
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/service-lines/'.$order->items->sole()->id.'/start')->assertOk();
        $event = OrderServiceExecutionEvent::query()->where('order_item_id', $order->items->sole()->id)->orderByDesc('id')->firstOrFail();
        try {
            DB::table('order_service_execution_events')->where('id', $event->id)->update(['observation' => 'alteración']);
            $this->fail('La auditoría debe rechazar actualizaciones masivas.');
        } catch (QueryException) {
            $this->assertSame('started', $event->fresh()->event_type);
        }
        try {
            DB::table('order_service_execution_events')->where('id', $event->id)->delete();
            $this->fail('La auditoría debe rechazar borrados masivos.');
        } catch (QueryException) {
            $this->assertDatabaseHas('order_service_execution_events', ['id' => $event->id]);
        }
    }

    private function serviceOnlyOrder(User $customer, Branch $branch, CatalogService $service): Order
    {
        Sanctum::actingAs($customer);
        $response = $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(), 'delivery_type' => 'pickup', 'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia', 'items' => [['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated();

        return Order::with('items')->findOrFail($response->json('id'));
    }

    public function test_mixed_checkout_snapshots_both_types_and_reserves_only_products(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $branch = $this->branch();
        $service = $this->service('ALINEAMIENTO', 'Alineamiento', '35.50');
        $service->update(['tax_affectation' => '20']);
        $product = Product::create(['name' => 'Filtro', 'slug' => 'filter-'.Str::uuid(), 'sku' => 'FLT-'.Str::upper(Str::random(5)), 'price' => '20.00', 'is_active' => true]);
        ProductPromotion::create([
            'product_id' => $product->id,
            'promotion_price' => '15.00',
            'starts_at' => now()->subMinute(),
            'ends_at' => now()->addHour(),
            'is_active' => true,
        ]);
        $warehouse = app(InventoryService::class)->defaultWarehouse();
        app(InventoryService::class)->initializeProduct($product, 5, $warehouse);
        Sanctum::actingAs($customer);

        $response = $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(), 'delivery_type' => 'pickup', 'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 2],
                ['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1],
            ],
        ])->assertCreated()->assertJsonPath('subtotal', '65.50')->assertJsonPath('total', '65.50');

        $order = Order::with('items')->findOrFail($response->json('id'));
        $this->assertSame(2, $order->items->count());
        $this->assertSame(1, $order->items->where('line_type', 'product')->count());
        $this->assertSame(1, $order->items->where('line_type', 'service')->count());
        $this->assertSame(1, InventoryReservation::where('order_id', $order->id)->count());
        $this->assertDatabaseHas('inventory_reservations', ['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 2]);
        $balance = WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->firstOrFail();
        $this->assertSame(5, (int) $balance->quantity);
        $this->assertSame(2, (int) $balance->reserved_quantity);
        $this->assertSame('service', $order->items->firstWhere('service_id', $service->id)->line_type);

        $service->update(['name' => 'Alineamiento actualizado', 'code' => 'ALINEAMIENTO-NUEVO', 'normalized_code' => 'ALINEAMIENTO-NUEVO', 'price' => '99.00', 'tax_affectation' => '10']);
        $serviceLine = $order->items->firstWhere('service_id', $service->id)->fresh();
        $productLine = $order->items->firstWhere('product_id', $product->id)->fresh();
        $this->assertSame('Alineamiento', $serviceLine->line_name_snapshot);
        $this->assertSame('ALINEAMIENTO', $serviceLine->line_code_snapshot);
        $this->assertSame(35.5, (float) $serviceLine->price);
        $this->assertSame('20', (string) data_get($serviceLine->tax_snapshot, 'tax_affectation.code'));
        $this->assertSame(20.0, (float) $productLine->regular_price);
        $this->assertSame(15.0, (float) $productLine->price);
        $this->assertNotNull($productLine->promotion_id);
        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/orders/'.$order->id.'/tracking')->assertOk()
            ->assertJsonPath('order.items.0.name', 'Alineamiento')
            ->assertJsonPath('order.items.0.price', 35.5);
        $mixedPdf = $this->get('/api/v1/orders/'.$order->id.'/commercial-documents/summary')
            ->assertOk()->assertHeader('content-type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF-', $mixedPdf);
        $this->writePdfArtifact('MIXED_PROMO_SUMMARY_PDF_OUTPUT', $mixedPdf);

        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/fulfillment/approve-transfer')->assertOk();
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/fulfillment/start-preparation')->assertOk();
        $balance->refresh();
        $this->assertSame(3, (int) $balance->quantity);
        $this->assertSame(0, (int) $balance->reserved_quantity);
        $this->assertSame(1, InventoryMovement::where('type', InventoryMovement::SALE)->where('reference_id', (string) $order->id)->count());
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/fulfillment/cancel', ['reason' => 'QA cancelación mixta'])->assertOk();
        $balance->refresh();
        $this->assertSame(5, (int) $balance->quantity);
        $this->assertSame(0, (int) $balance->reserved_quantity);
        $this->assertSame(1, InventoryMovement::where('type', InventoryMovement::CANCELLATION_RETURN)->where('reference_id', (string) $order->id)->count());
        $this->assertSame(2, InventoryMovement::whereIn('type', [InventoryMovement::SALE, InventoryMovement::CANCELLATION_RETURN])->where('reference_id', (string) $order->id)->count());
    }

    public function test_services_must_be_active_and_exactly_one_line_reference_is_required(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $branch = $this->branch();
        $inactive = $this->service('INACTIVO', 'Servicio inactivo', '10.00');
        $inactive->update(['is_active' => false]);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(), 'delivery_type' => 'pickup', 'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia', 'items' => [['service_id' => $inactive->id, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(), 'delivery_type' => 'pickup', 'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia', 'items' => [['product_id' => 1, 'service_id' => $inactive->id, 'quantity' => 1]],
        ])->assertUnprocessable();
    }

    public function test_admin_listing_excludes_service_only_lines_from_product_operational_counts_and_status_filters(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $service = $this->service('BALANCEO', 'Balanceo de ruedas', '25.00');
        $branch = $this->branch();
        Sanctum::actingAs($customer);
        $orderResponse = $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(), 'delivery_type' => 'pickup', 'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia', 'items' => [['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated();
        $order = Order::findOrFail($orderResponse->json('id'));

        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $this->getJson('/api/v1/admin/orders?order_id='.$order->id)->assertOk()
            ->assertJsonPath('data.0.service_only', true)
            ->assertJsonPath('data.0.fulfillment_status', null)
            ->assertJsonPath('data.0.service_execution_status', 'pending_outside_delivery_flow')
            ->assertJsonPath('meta.operational_counts.reserved', 0);
        $this->getJson('/api/v1/admin/orders?order_id='.$order->id.'&fulfillment_status=reserved')->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_billing_prepares_service_draft_with_unit_snapshot_but_keeps_fiscal_generation_blocked(): void
    {
        config(['electronic_invoicing.enabled' => true]);
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $service = $this->service('DIAGNOSTICO', 'Diagnóstico básico', '40.00');
        $service->forceFill(['unit_code' => 'ZZ', 'quantity_nature' => 'non_quantifiable'])->save();
        $branch = $this->branch();
        Sanctum::actingAs($customer);
        $created = $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(), 'delivery_type' => 'pickup', 'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia', 'items' => [['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated();
        $order = Order::findOrFail($created->json('id'));
        $order->forceFill(['requested_receipt_type' => 'boleta'])->save();

        config(['electronic_invoicing.enabled' => true]);
        $billing = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        Sanctum::actingAs($billing);
        $prepared = $this->postJson('/api/v1/billing/orders/'.$order->id.'/electronic-documents', ['preparation_key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('data.lines.items.0.line_type', 'service')
            ->assertJsonPath('data.lines.items.0.service_unit_code', 'ZZ')
            ->assertJsonPath('data.lines.items.0.service_quantity_nature', 'non_quantifiable');
        $documentId = $prepared->json('data.id');
        $this->assertContains('service_line_not_supported', $prepared->json('data.readiness.blocking_reasons'));
        $this->assertContains('service_spot_assessment_required', $prepared->json('data.readiness.blocking_reasons'));
        $this->assertNull($prepared->json('data.series'));
        $this->assertDatabaseCount('electronic_documents', 1);
        $this->assertDatabaseCount('electronic_document_events', 1);
        $this->assertDatabaseCount('electronic_document_attempts', 0);
        $this->assertSame('40.00', $order->fresh()->total);

        $line = $order->items()->sole();
        $initialReadiness = $this->getJson('/api/v1/billing/electronic-documents/'.$documentId.'/readiness')->assertOk();
        $this->assertContains('service_line_not_supported', $initialReadiness->json('data.blocking_reasons'));
        $this->assertContains('service_spot_assessment_required', $initialReadiness->json('data.blocking_reasons'));
        $assessmentInput = [
            'document_version' => 1,
            'idempotency_key' => (string) Str::uuid(),
            'outcome' => 'not_subject',
            'rationale' => 'Evaluación sintética documentada para QA.',
            'evidence_reference' => 'EXP-QA-2026-01',
        ];
        $this->postJson("/api/v1/billing/electronic-documents/{$documentId}/service-lines/{$line->id}/spot-assessments", [...$assessmentInput, 'outcome' => 'other'])
            ->assertUnprocessable()->assertJsonValidationErrors('outcome');
        $this->assertDatabaseCount('service_spot_assessments', 0);
        $assessment = $this->postJson("/api/v1/billing/electronic-documents/{$documentId}/service-lines/{$line->id}/spot-assessments", $assessmentInput)
            ->assertOk()->assertJsonPath('data.outcome', 'not_subject')->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.applicable_to_current_snapshot', true);
        $this->assertDatabaseCount('service_spot_assessments', 1);
        $storedAssessment = ServiceSpotAssessment::query()->findOrFail($assessment->json('data.id'));
        $document = ElectronicDocument::query()->findOrFail($documentId);
        $this->assertCount(1, $storedAssessment->operation_snapshot['lines']);
        $this->assertSame((int) $line->id, $storedAssessment->operation_snapshot['evaluated_line_id']);
        $this->assertSame($document->recipient_snapshot, $storedAssessment->operation_snapshot['recipient']);
        $this->postJson("/api/v1/billing/electronic-documents/{$documentId}/service-lines/{$line->id}/spot-assessments", $assessmentInput)
            ->assertOk()->assertJsonPath('data.id', $assessment->json('data.id'));
        $this->assertDatabaseCount('service_spot_assessments', 1);

        $this->putJson('/api/v1/billing/electronic-documents/'.$documentId, [
            'version' => 1,
            'recipient' => ['name' => 'Receptor actualizado'],
        ])->assertOk();
        $history = $this->getJson("/api/v1/billing/electronic-documents/{$documentId}/service-spot-assessments")->assertOk();
        $this->assertFalse($history->json('data.0.applicable_to_current_snapshot'));
        $this->assertContains('service_spot_assessment_stale', app(ElectronicInvoiceEligibility::class)->reasons($document->fresh(), $order->fresh()));
        $secondInput = [...$assessmentInput, 'document_version' => 2, 'idempotency_key' => (string) Str::uuid(), 'outcome' => 'subject'];
        $secondAssessment = $this->postJson("/api/v1/billing/electronic-documents/{$documentId}/service-lines/{$line->id}/spot-assessments", $secondInput)
            ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.outcome', 'subject')
            ->assertJsonPath('data.applicable_to_current_snapshot', true);
        $this->assertDatabaseCount('service_spot_assessments', 2);
        $this->postJson("/api/v1/billing/electronic-documents/{$documentId}/service-lines/{$line->id}/spot-assessments", [...$assessmentInput, 'rationale' => 'Fundamento diferente para mismo idempotency key.'])
            ->assertStatus(409);

        foreach ([['admin', true], ['treasury', true], ['customer', true], ['billing', false]] as [$role, $active]) {
            Sanctum::actingAs(User::factory()->create(['role' => $role, 'is_active' => $active]));
            $this->getJson("/api/v1/billing/electronic-documents/{$documentId}/service-spot-assessments")->assertForbidden();
            $this->postJson("/api/v1/billing/electronic-documents/{$documentId}/service-lines/{$line->id}/spot-assessments", $assessmentInput)->assertForbidden();
        }
        Sanctum::actingAs($billing);
        $readyAfterAssessment = $this->getJson('/api/v1/billing/electronic-documents/'.$documentId.'/readiness')->assertOk();
        $this->assertContains('service_line_not_supported', $readyAfterAssessment->json('data.blocking_reasons'));
        $this->assertNotContains('service_spot_assessment_stale', $readyAfterAssessment->json('data.blocking_reasons'));
        $this->assertContains('service_spot_subject_not_supported', app(ElectronicInvoiceEligibility::class)->reasons($document->fresh(), $order->fresh()));
        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/orders/'.$order->id.'/tracking')->assertOk()
            ->assertDontSee('EXP-QA-2026-01')->assertDontSee('Evaluación sintética documentada para QA.');
        Sanctum::actingAs($billing);
        try {
            DB::table('service_spot_assessments')->where('id', $assessment->json('data.id'))->update(['rationale' => 'alteración masiva']);
            $this->fail('La restricción de base debe impedir cambios masivos al historial SPOT.');
        } catch (QueryException) {
            $this->assertDatabaseHas('service_spot_assessments', ['id' => $assessment->json('data.id'), 'rationale' => 'Evaluación sintética documentada para QA.']);
        }
        try {
            DB::table('service_spot_assessments')->where('id', $assessment->json('data.id'))->delete();
            $this->fail('La restricción de base debe impedir borrar el historial SPOT.');
        } catch (QueryException) {
            $this->assertDatabaseCount('service_spot_assessments', 2);
        }
        $this->postJson('/api/v1/billing/electronic-documents/'.$documentId.'/issue', ['version' => 2])->assertStatus(409);
        $this->assertNull($document->fresh()->series);
        $this->assertNull($document->fresh()->document_number);
        $this->assertDatabaseCount('electronic_document_attempts', 0);
        $this->assertDatabaseCount('electronic_document_outbox', 0);
        $this->assertDatabaseCount('electronic_document_events', 4);
    }

    public function test_not_subject_declarations_for_every_service_line_do_not_conclude_the_whole_operation_is_not_subject(): void
    {
        config(['electronic_invoicing.enabled' => true]);
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $branch = $this->branch();
        $services = [
            $this->service('SPOT-ONE', 'Servicio SPOT uno', '40.00'),
            $this->service('SPOT-TWO', 'Servicio SPOT dos', '60.00'),
        ];
        foreach ($services as $service) {
            $service->forceFill(['unit_code' => 'ZZ', 'quantity_nature' => 'quantifiable'])->save();
        }

        Sanctum::actingAs($customer);
        $created = $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(),
            'delivery_type' => 'pickup',
            'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia',
            'items' => collect($services)->map(fn (CatalogService $service): array => [
                'line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1,
            ])->all(),
        ])->assertCreated();
        $order = Order::query()->findOrFail($created->json('id'));
        $order->forceFill(['requested_receipt_type' => 'boleta'])->save();

        $billing = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        Sanctum::actingAs($billing);
        $prepared = $this->postJson('/api/v1/billing/orders/'.$order->id.'/electronic-documents', [
            'preparation_key' => (string) Str::uuid(),
        ])->assertCreated();
        $documentId = $prepared->json('data.id');
        $this->assertCount(2, $prepared->json('data.lines.items'));

        foreach ($order->items as $line) {
            $this->postJson("/api/v1/billing/electronic-documents/{$documentId}/service-lines/{$line->id}/spot-assessments", [
                'document_version' => $prepared->json('data.version'),
                'idempotency_key' => (string) Str::uuid(),
                'outcome' => 'not_subject',
                'rationale' => 'Declaración sintética por línea para QA.',
                'evidence_reference' => null,
            ])->assertOk()->assertJsonPath('data.outcome', 'not_subject')
                ->assertJsonPath('data.applicable_to_current_snapshot', true);
        }

        $readiness = $this->getJson('/api/v1/billing/electronic-documents/'.$documentId.'/readiness')->assertOk();
        $blockingReasons = $readiness->json('data.blocking_reasons');
        $this->assertContains('service_line_not_supported', $blockingReasons);
        $this->assertNotContains('service_spot_assessment_required', $blockingReasons);
        $this->assertSame(['service_line_not_supported'], collect($blockingReasons)
            ->filter(fn (string $reason): bool => str_starts_with($reason, 'service_spot_') || $reason === 'service_line_not_supported')
            ->unique()->values()->all());
        $this->assertNull($readiness->json('data.series'));
        $this->assertNull($readiness->json('data.document_number'));
        $this->assertDatabaseCount('service_spot_assessments', 2);
        $this->assertDatabaseCount('electronic_document_attempts', 0);
        $this->assertDatabaseCount('electronic_document_outbox', 0);
    }

    public function test_document_spot_assessment_is_independent_versioned_private_and_snapshot_bound(): void
    {
        config(['electronic_invoicing.enabled' => true]);
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $billing = User::factory()->create(['role' => 'billing', 'is_active' => true]);
        $service = $this->service('DOC-SPOT', 'Servicio de evaluación documental', '125.00');
        $service->forceFill(['unit_code' => 'ZZ', 'quantity_nature' => 'non_quantifiable'])->save();
        $branch = $this->branch();
        Sanctum::actingAs($customer);
        $orderResponse = $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(), 'delivery_type' => 'pickup', 'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia', 'items' => [['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated();
        $order = Order::with('items')->findOrFail($orderResponse->json('id'));
        $order->forceFill(['requested_receipt_type' => 'factura'])->save();

        Sanctum::actingAs($billing);
        $draft = $this->postJson('/api/v1/billing/orders/'.$order->id.'/electronic-documents', ['preparation_key' => (string) Str::uuid()])->assertCreated();
        $documentId = (int) $draft->json('data.id');
        $line = $order->items->sole();
        $base = '/api/v1/billing/electronic-documents/'.$documentId.'/document-spot-assessments';
        $this->getJson($base)->assertOk()->assertJsonPath('data.status', 'absent')->assertJsonPath('data.history', []);

        $lineAssessment = $this->postJson("/api/v1/billing/electronic-documents/{$documentId}/service-lines/{$line->id}/spot-assessments", [
            'document_version' => 1, 'idempotency_key' => (string) Str::uuid(), 'outcome' => 'subject',
            'rationale' => 'Declaración por línea separada.', 'evidence_reference' => 'LINEA-QA',
        ])->assertOk();
        $operationInput = [
            'document_version' => 1, 'idempotency_key' => (string) Str::uuid(), 'outcome' => 'not_subject',
            'facts_considered' => 'Servicio individual, receptor y operación nacional revisados.',
            'rationale' => 'Declaración integral de prueba respaldada por revisión interna.',
            'evidence_reference' => 'OPERACION-QA-1',
        ];
        $this->postJson($base, [...$operationInput, 'facts_considered' => 'corto'])->assertUnprocessable()->assertJsonValidationErrors('facts_considered');
        $this->assertDatabaseCount('electronic_document_spot_assessments', 0);

        $saved = $this->postJson($base, $operationInput)->assertOk()
            ->assertJsonPath('data.version', 1)->assertJsonPath('data.outcome', 'not_subject')
            ->assertJsonPath('data.applicable_to_current_snapshot', true)
            ->assertJsonPath('data.line_assessment_references.0.assessment_id', $lineAssessment->json('data.id'))
            ->assertJsonPath('data.line_assessment_references.0.version', 1)
            ->assertJsonPath('data.line_assessment_references.0.applicable_to_current_snapshot', true);
        $this->postJson($base, $operationInput)->assertOk()->assertJsonPath('data.id', $saved->json('data.id'));
        $this->assertDatabaseCount('electronic_document_spot_assessments', 1);
        $savedSnapshot = ElectronicDocumentSpotAssessment::query()->findOrFail($saved->json('data.id'))->operation_snapshot;
        $this->assertSame('factura', $savedSnapshot['document_type']);
        $this->assertSame('PEN', $savedSnapshot['currency']);
        $this->assertSame('125.00', $savedSnapshot['amounts']['total']);
        $this->assertSame(1, $savedSnapshot['lines'][0]['quantity']);
        $this->assertSame('ZZ', $savedSnapshot['lines'][0]['service_unit_code']);
        $this->postJson($base, [...$operationInput, 'rationale' => 'Otra declaración con misma clave.'])->assertStatus(409);

        $document = ElectronicDocument::query()->findOrFail($documentId);
        DB::table('electronic_documents')->where('id', $documentId)->update([
            'seller_snapshot' => json_encode([...$document->seller_snapshot, 'source' => 'metadato-no-evaluado']),
        ]);
        $this->getJson($base)->assertOk()->assertJsonPath('data.status', 'current');

        $currentDocument = ElectronicDocument::query()->findOrFail($documentId);
        $amounts = [...$currentDocument->amounts_snapshot, 'shipping_amount' => '7.00', 'tax_snapshot' => ['tax' => '7.00']];
        $lines = $currentDocument->lines_snapshot;
        $lines['items'][0] = [...$lines['items'][0], 'quantity' => 2, 'service_unit_code' => 'XX', 'unit_price' => '62.50', 'subtotal' => '125.00', 'tax' => ['tax' => '7.00']];
        DB::table('electronic_documents')->where('id', $documentId)->update([
            'amounts_snapshot' => json_encode($amounts), 'lines_snapshot' => json_encode($lines),
        ]);
        $this->getJson($base)->assertOk()->assertJsonPath('data.status', 'stale');

        $this->putJson('/api/v1/billing/electronic-documents/'.$documentId, ['version' => 1, 'recipient' => ['name' => 'Receptor modificado']])->assertOk();
        $this->getJson($base)->assertOk()->assertJsonPath('data.status', 'stale')->assertJsonPath('data.history.0.applicable_to_current_snapshot', false);
        $secondInput = [...$operationInput, 'document_version' => 2, 'idempotency_key' => (string) Str::uuid(), 'outcome' => 'subject'];
        $second = $this->postJson($base, $secondInput)->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.outcome', 'subject');
        $this->postJson($base, [...$secondInput, 'idempotency_key' => (string) Str::uuid(), 'outcome' => 'indeterminate'])->assertOk()
            ->assertJsonPath('data.version', 3)->assertJsonPath('data.outcome', 'indeterminate');
        $this->assertSame('not_subject', ElectronicDocumentSpotAssessment::query()->findOrFail($saved->json('data.id'))->outcome);
        $this->assertSame('subject', ElectronicDocumentSpotAssessment::query()->findOrFail($second->json('data.id'))->outcome);

        $lineSecond = $this->postJson("/api/v1/billing/electronic-documents/{$documentId}/service-lines/{$line->id}/spot-assessments", [
            'document_version' => 2, 'idempotency_key' => (string) Str::uuid(), 'outcome' => 'not_subject',
            'rationale' => 'Segunda versión por línea.', 'evidence_reference' => null,
        ])->assertOk();
        $this->assertSame(2, $lineSecond->json('data.version'));
        $this->getJson($base)->assertOk()->assertJsonPath('data.status', 'stale');

        $readiness = $this->getJson('/api/v1/billing/electronic-documents/'.$documentId.'/readiness')->assertOk();
        $this->assertContains('service_line_not_supported', $readiness->json('data.blocking_reasons'));
        $this->assertNull(ElectronicDocument::findOrFail($documentId)->series);
        $this->assertNull(ElectronicDocument::findOrFail($documentId)->document_number);
        $this->assertDatabaseCount('electronic_document_attempts', 0);
        $this->assertDatabaseCount('electronic_document_outbox', 0);
        $this->assertSame('125.00', $order->fresh()->total);
        $this->assertSame(0, InventoryReservation::query()->where('order_id', $order->id)->count());
        $this->assertSame(0, InventoryMovement::query()->where('reference_type', 'order')->where('reference_id', (string) $order->id)->count());
        $this->assertSame(0, PaymentTransaction::query()->where('order_id', $order->id)->count());

        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/orders/'.$order->id.'/tracking')->assertOk()->assertDontSee('OPERACION-QA-1')->assertDontSee('Servicio individual, receptor');
        foreach ([['admin', true], ['treasury', true], ['customer', true], ['billing', false]] as [$role, $active]) {
            Sanctum::actingAs(User::factory()->create(['role' => $role, 'is_active' => $active]));
            $this->getJson($base)->assertForbidden();
            $this->postJson($base, [...$operationInput, 'idempotency_key' => (string) Str::uuid()])->assertForbidden();
        }
        Sanctum::actingAs($billing);
        try {
            DB::table('electronic_document_spot_assessments')->where('id', $saved->json('data.id'))->update(['rationale' => 'alteración masiva']);
            $this->fail('El trigger debe impedir actualizar evaluaciones documentales en bloque.');
        } catch (QueryException) {
            $this->assertSame('Declaración integral de prueba respaldada por revisión interna.', ElectronicDocumentSpotAssessment::findOrFail($saved->json('data.id'))->rationale);
        }
        try {
            DB::table('electronic_document_spot_assessments')->where('id', $saved->json('data.id'))->delete();
            $this->fail('El trigger debe impedir borrar el historial documental.');
        } catch (QueryException) {
            $this->assertDatabaseCount('electronic_document_spot_assessments', 3);
        }
    }

    private function serviceRefundOrderSnapshot(Order $order): array
    {
        $order->refresh();

        return [
            'status' => $order->getRawOriginal('status'),
            'fulfillment_status' => $order->getRawOriginal('fulfillment_status'),
            'tracking_status' => $order->getRawOriginal('tracking_status'),
            'payment_status' => $order->getRawOriginal('payment_status'),
            'total' => $order->getRawOriginal('total'),
            'paid_at' => $order->getRawOriginal('paid_at'),
            'delivered_at' => $order->getRawOriginal('delivered_at'),
            'updated_at' => $order->getRawOriginal('updated_at'),
        ];
    }

    private function serviceRefundPaymentSnapshot(PaymentTransaction $payment): array
    {
        $payment->refresh();

        return [
            'transaction_type' => $payment->getRawOriginal('transaction_type'),
            'status' => $payment->getRawOriginal('status'),
            'amount' => $payment->getRawOriginal('amount'),
            'approved_scope_key' => $payment->getRawOriginal('approved_scope_key'),
            'confirmed_at' => $payment->getRawOriginal('confirmed_at'),
            'updated_at' => $payment->getRawOriginal('updated_at'),
        ];
    }

    private function serviceRefundInventorySnapshot(Order $order): array
    {
        $itemIds = $order->items()->pluck('id');

        return [
            'reservations' => InventoryReservation::query()
                ->where(fn ($query) => $query->where('order_id', $order->id)->orWhereIn('order_item_id', $itemIds))
                ->orderBy('id')->get(['id', 'order_id', 'order_item_id', 'product_id', 'quantity', 'status'])
                ->map(fn (InventoryReservation $reservation) => $reservation->getRawOriginal())->all(),
            'movements' => InventoryMovement::query()->where('reference_type', 'order')->where('reference_id', (string) $order->id)
                ->orderBy('id')->get(['id', 'type', 'product_id', 'quantity', 'idempotency_key'])->map(fn (InventoryMovement $movement) => $movement->getRawOriginal())->all(),
            'warehouse_balances' => WarehouseInventory::query()->orderBy('id')->get(['id', 'warehouse_id', 'product_id', 'quantity', 'reserved_quantity'])
                ->map(fn (WarehouseInventory $balance) => $balance->getRawOriginal())->all(),
            'product_stock' => Product::query()->orderBy('id')->get(['id', 'stock'])->map(fn (Product $product) => $product->getRawOriginal())->all(),
        ];
    }

    private function branch(): Branch
    {
        return Branch::create(['code' => 'SVC-'.Str::upper(Str::random(5)), 'name' => 'Sede QA', 'address' => 'Av. QA 100', 'department' => 'Lima', 'province' => 'Lima', 'district' => 'Lima', 'allows_pickup' => true, 'serves_public' => true, 'is_active' => true]);
    }

    private function service(string $code, string $name, string $price): CatalogService
    {
        return CatalogService::query()->create(['code' => $code, 'normalized_code' => $code, 'name' => $name, 'price' => $price, 'currency' => 'PEN', 'is_active' => true]);
    }

    private function approveServiceOrder(Order $order, User $admin): void
    {
        $confirmedAt = now();
        PaymentTransaction::forceCreate([
            'order_id' => $order->id, 'gateway' => 'manual', 'payment_method' => 'transferencia',
            'transaction_type' => PaymentTransaction::PAYMENT, 'status' => PaymentTransaction::APPROVED,
            'amount' => $order->total, 'currency' => 'PEN', 'idempotency_key' => 'service-execution-approved-'.$order->id,
            'approved_scope_key' => PaymentTransaction::approvedScopeKeyForOrder((int) $order->id),
            'confirmed_by' => $admin->id, 'confirmed_at' => $confirmedAt,
        ]);
        $order->forceFill(['payment_status' => 'approved', 'paid_at' => $confirmedAt])->save();
    }

    private function authorizeTechnician(User $admin, Order $order, User $technician): void
    {
        Sanctum::actingAs($admin);
        $workOrder = $order->serviceWorkOrder()->firstOrFail();
        $branchId = $workOrder->branch_id;
        $this->postJson('/api/v1/service-work-orders/branch-assignments', [
            'branch_id' => $branchId, 'user_id' => $technician->id, 'reason' => 'Autorización de prueba',
        ])->assertCreated();
        $this->postJson('/api/v1/service-work-orders/'.$workOrder->id.'/assign', [
            'branch_id' => $branchId, 'assigned_to' => $technician->id, 'reason' => 'Asignación de prueba',
        ])->assertOk();
    }

    private function writePdfArtifact(string $environmentVariable, string $contents): void
    {
        $path = getenv($environmentVariable);
        if (is_string($path) && $path !== '') {
            file_put_contents($path, $contents);
        }
    }
}
