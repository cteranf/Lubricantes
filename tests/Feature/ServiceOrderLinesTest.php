<?php

namespace Tests\Feature;

use App\Exceptions\PaymentRefundConflictException;
use App\Models\Branch;
use App\Models\CatalogService;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\OrderFulfillmentHistory;
use App\Models\PaymentRefund;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Models\ProductPromotion;
use App\Models\User;
use App\Models\WarehouseInventory;
use App\Services\CommercialOrderPdfService;
use App\Services\InventoryReservationExpirationService;
use App\Services\InventoryService;
use App\Services\OrderFulfillmentService;
use App\Services\TreasuryPaymentRefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
        $this->assertNull($order->reserved_until);
        $this->assertSame('0', (string) InventoryReservation::where('order_id', $order->id)->count());
        $this->assertSame('0', (string) InventoryMovement::where('reference_type', 'order')->where('reference_id', (string) $order->id)->count());
        $this->assertSame(0, (int) Product::query()->sum('stock'));

        Sanctum::actingAs($customer);
        $tracking = $this->getJson('/api/v1/orders/'.$order->id.'/tracking')->assertOk()
            ->assertJsonPath('order.service_execution_status', 'pending_outside_delivery_flow')
            ->assertJsonPath('order.items.0.line_type', 'service')
            ->assertJsonPath('order.reservation_status', 'not_applicable')
            ->assertJsonPath('timeline.1.status', 'service_pending');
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

    public function test_service_only_paid_order_refund_is_rejected_without_side_effects_and_constancy_stays_coherent(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $treasury = User::factory()->create(['role' => 'treasury', 'is_active' => true]);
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

        $orderBefore = $this->serviceRefundOrderSnapshot($order);
        $paymentBefore = $this->serviceRefundPaymentSnapshot($payment);
        $inventoryBefore = $this->serviceRefundInventorySnapshot($order);
        $historyCountBefore = OrderFulfillmentHistory::query()->where('order_id', $order->id)->count();

        try {
            app(OrderFulfillmentService::class)->cancelFulfillment($order, $treasury, 'QA: servicio');
            $this->fail('La preparación operativa no debe cancelar una orden solo de servicios.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Los servicios permanecen pendientes de coordinación fuera del flujo de preparación y entrega.',
                $exception->errors()['fulfillment'][0]
            );
        }

        foreach ([1, 2] as $_attempt) {
            try {
                app(TreasuryPaymentRefundService::class)->markPending($order, $treasury, 'Solicitud sintética QA');
                $this->fail('El refund debe rechazarse mientras el pedido no cumpla el estado operativo exigido.');
            } catch (PaymentRefundConflictException $exception) {
                $this->assertSame('La operación de reembolso no es compatible con el estado actual.', $exception->getMessage());
            }
        }

        $this->assertSame($orderBefore, $this->serviceRefundOrderSnapshot($order));
        $this->assertSame($paymentBefore, $this->serviceRefundPaymentSnapshot($payment));
        $this->assertSame($inventoryBefore, $this->serviceRefundInventorySnapshot($order));
        $this->assertSame($historyCountBefore, OrderFulfillmentHistory::query()->where('order_id', $order->id)->count());
        $this->assertSame(0, PaymentRefund::query()->where('original_payment_transaction_id', $payment->id)->count());
        $this->assertSame(0, PaymentTransaction::query()->where('order_id', $order->id)->where('transaction_type', PaymentTransaction::REFUND)->count());

        $availability = app(CommercialOrderPdfService::class)->availability($order->fresh());
        $this->assertTrue($availability['payment_constancy_available']);
        $this->assertSame('179.80', $availability['approved_amount']);
        $this->assertSame('0.00', $availability['refunded_amount']);
        $this->assertSame('0.00', $availability['pending_refund_amount']);
        $this->assertSame('179.80', $availability['net_received_amount']);
        $this->assertSame('Pago completo', $availability['payment_progress_label']);

        Sanctum::actingAs($customer);
        $constancy = $this->get('/api/v1/orders/'.$order->id.'/commercial-documents/payment-constancy')
            ->assertOk()->assertHeader('content-type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF-', $constancy);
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

    public function test_billing_refuses_to_create_electronic_draft_for_service_lines(): void
    {
        config(['electronic_invoicing.enabled' => true]);
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $service = $this->service('DIAGNOSTICO', 'Diagnóstico básico', '40.00');
        $branch = $this->branch();
        Sanctum::actingAs($customer);
        $created = $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(), 'delivery_type' => 'pickup', 'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia', 'items' => [['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated();
        $order = Order::findOrFail($created->json('id'));
        $order->forceFill(['requested_receipt_type' => 'boleta'])->save();

        Sanctum::actingAs(User::factory()->create(['role' => 'billing', 'is_active' => true]));
        $this->postJson('/api/v1/billing/orders/'.$order->id.'/electronic-documents', ['preparation_key' => (string) Str::uuid()])
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'La preparación de documentos electrónicos todavía no admite líneas de servicios. No se creó ningún borrador fiscal.']);

        $this->assertDatabaseCount('electronic_documents', 0);
        $this->assertDatabaseCount('electronic_document_events', 0);
        $this->assertDatabaseCount('electronic_document_attempts', 0);
        $this->assertSame('40.00', $order->fresh()->total);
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

    private function writePdfArtifact(string $environmentVariable, string $contents): void
    {
        $path = getenv($environmentVariable);
        if (is_string($path) && $path !== '') {
            file_put_contents($path, $contents);
        }
    }
}
