<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CatalogService;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderServiceExecutionEvent;
use App\Models\PaymentTransaction;
use App\Models\ServiceBranchAssignment;
use App\Models\ServiceWorkOrder;
use App\Models\ServiceWorkOrderAudit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ServiceWorkOrdersTest extends TestCase
{
    use RefreshDatabase;

    public function test_work_order_is_created_only_for_persisted_service_sale_and_execution_requires_full_payment_and_assignment(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $technician = User::factory()->create(['role' => 'service_technician', 'is_active' => true, 'can_deliver' => false]);
        $unauthorizedTechnician = User::factory()->create(['role' => 'service_technician', 'is_active' => true]);
        $branch = Branch::create([
            'code' => 'WO-'.Str::upper(Str::random(5)), 'name' => 'Sede taller QA', 'address' => 'Av. QA 100',
            'department' => 'Lima', 'province' => 'Lima', 'district' => 'Lima', 'allows_pickup' => true,
            'serves_public' => true, 'is_active' => true,
        ]);
        $code = 'WO-SVC-'.Str::upper(Str::random(8));
        $service = CatalogService::query()->create([
            'code' => $code, 'normalized_code' => $code,
            'name' => 'Diagnóstico de taller', 'price' => '85.50', 'currency' => 'PEN', 'is_active' => true,
        ]);

        Sanctum::actingAs($customer);
        $created = $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(), 'delivery_type' => 'pickup', 'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia', 'items' => [['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated();
        $order = Order::with('items')->findOrFail($created->json('id'));
        $workOrder = ServiceWorkOrder::query()->where('order_id', $order->id)->sole();
        $line = $order->items->sole()->load('serviceExecutionEvents');
        $this->assertSame($branch->id, $workOrder->branch_id);
        $this->assertNull($workOrder->assigned_to);
        $this->assertSame(OrderServiceExecutionEvent::NOT_STARTED, $line->serviceExecutionStatus());
        $this->assertDatabaseHas('service_work_order_audits', ['service_work_order_id' => $workOrder->id, 'event' => 'created']);

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/service-work-orders')->assertOk()
            ->assertJsonPath('data.0.id', $workOrder->id)
            ->assertJsonPath('data.0.execution_ready', false);
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/service-lines/'.$line->id.'/start')->assertUnprocessable();
        $this->assertSame(1, OrderServiceExecutionEvent::query()->where('order_item_id', $line->id)->count());

        $this->postJson('/api/v1/service-work-orders/branch-assignments', [
            'branch_id' => $branch->id, 'user_id' => $technician->id, 'reason' => 'Turno de taller QA',
        ])->assertCreated();
        $this->getJson('/api/v1/service-work-orders/options')->assertOk()
            ->assertJsonPath('assignments.0.user.id', $technician->id)
            ->assertJsonPath('assignments.0.user.role', 'service_technician');
        $assignment = ServiceBranchAssignment::query()->where('branch_id', $branch->id)->where('user_id', $technician->id)->sole();
        $this->postJson('/api/v1/service-work-orders/'.$workOrder->id.'/assign', [
            'branch_id' => $branch->id, 'assigned_to' => $technician->id, 'reason' => 'Asignación inicial QA',
        ])->assertOk()->assertJsonPath('data.technician.id', $technician->id);
        $this->putJson('/api/v1/service-work-orders/'.$workOrder->id.'/details', [
            'vehicle_plate' => 'ABC-123', 'vehicle_make' => 'Toyota', 'vehicle_model' => 'Yaris',
            'odometer_km' => 125000, 'internal_notes' => 'Datos de vehículo sintéticos', 'reason' => 'Registro inicial',
        ])->assertOk()->assertJsonPath('data.vehicle.plate', 'ABC-123');
        $this->assertSame(3, ServiceWorkOrderAudit::query()->where('service_work_order_id', $workOrder->id)->count());
        $this->getJson('/api/v1/service-work-orders/'.$workOrder->id)->assertOk()
            ->assertJsonPath('data.internal_notes', 'Datos de vehículo sintéticos')
            ->assertJsonPath('data.order.total', (string) $order->total)
            ->assertJsonPath('data.service_lines.0.price', (string) $line->price);

        Sanctum::actingAs($unauthorizedTechnician);
        $this->getJson('/api/v1/service-work-orders')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/service-work-orders/'.$workOrder->id)->assertNotFound();

        Sanctum::actingAs($technician);
        $technicianDetail = $this->getJson('/api/v1/service-work-orders/'.$workOrder->id)->assertOk()
            ->assertJsonPath('data.execution_ready', false)
            ->assertJsonPath('data.vehicle.odometer_km', 125000)->json('data');
        $this->assertArrayNotHasKey('internal_notes', $technicianDetail);
        $this->assertArrayNotHasKey('audits', $technicianDetail);
        $this->assertArrayNotHasKey('total', $technicianDetail['order']);
        $this->assertArrayNotHasKey('payment_status', $technicianDetail['order']);
        $this->assertArrayNotHasKey('paid_at', $technicianDetail['order']);
        $this->assertArrayNotHasKey('price', $technicianDetail['service_lines'][0]);
        $this->assertArrayNotHasKey('subtotal', $technicianDetail['service_lines'][0]);
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/service-lines/'.$line->id.'/start')->assertForbidden();
        $this->postJson('/api/v1/service-work-orders/orders/'.$order->id.'/lines/'.$line->id.'/start')->assertUnprocessable();
        $this->assertSame(1, OrderServiceExecutionEvent::query()->where('order_item_id', $line->id)->count());

        $this->approveOrder($order, $admin);
        $this->getJson('/api/v1/service-work-orders/'.$workOrder->id)->assertOk()->assertJsonPath('data.execution_ready', true);
        Sanctum::actingAs($unauthorizedTechnician);
        $this->postJson('/api/v1/service-work-orders/orders/'.$order->id.'/lines/'.$line->id.'/start')->assertNotFound();
        Sanctum::actingAs($technician);
        $this->postJson('/api/v1/service-work-orders/orders/'.$order->id.'/lines/'.$line->id.'/start', ['observation' => 'Ingreso a bahía QA'])
            ->assertOk()->assertJsonPath('execution_status', OrderServiceExecutionEvent::IN_PROGRESS);
        $this->postJson('/api/v1/service-work-orders/orders/'.$order->id.'/lines/'.$line->id.'/complete', ['observation' => 'Servicio terminado QA'])
            ->assertOk()->assertJsonPath('execution_status', OrderServiceExecutionEvent::COMPLETED);
        $this->postJson('/api/v1/service-work-orders/orders/'.$order->id.'/lines/'.$line->id.'/complete')->assertOk();

        $this->assertSame('approved', $order->fresh()->payment_status);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(3, OrderServiceExecutionEvent::query()->where('order_item_id', $line->id)->count());
        $this->assertSame(0, InventoryReservation::query()->where('order_id', $order->id)->count());
        $this->assertSame(0, InventoryMovement::query()->where('reference_type', 'order')->where('reference_id', (string) $order->id)->count());
        $this->assertTrue($assignment->fresh()->is_active);

        $migration = require database_path('migrations/2026_12_02_130000_create_service_work_orders_tables.php');
        try {
            $migration->down();
            $this->fail('Rollback must retain work-order history when records exist.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Cannot roll back service work order history', $exception->getMessage());
        }
        $this->assertDatabaseHas('service_work_orders', ['id' => $workOrder->id]);
        $this->assertDatabaseHas('service_work_order_audits', ['service_work_order_id' => $workOrder->id]);
    }

    public function test_reassign_and_revoke_are_audited_and_revocation_blocks_technician_execution(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $technician = User::factory()->create(['role' => 'service_technician', 'is_active' => true]);
        $branch = Branch::create([
            'code' => 'WOR-'.Str::upper(Str::random(5)), 'name' => 'Sede revocación QA', 'address' => 'Av. QA 200',
            'department' => 'Lima', 'province' => 'Lima', 'district' => 'Lima', 'allows_pickup' => true,
            'serves_public' => true, 'is_active' => true,
        ]);
        $code = 'WOR-SVC-'.Str::upper(Str::random(8));
        $service = CatalogService::query()->create(['code' => $code, 'normalized_code' => $code, 'name' => 'Servicio revocable', 'price' => '12.00', 'currency' => 'PEN', 'is_active' => true]);
        Sanctum::actingAs($customer);
        $response = $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(), 'delivery_type' => 'pickup', 'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia', 'items' => [['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated();
        $order = Order::with('items')->findOrFail($response->json('id'));
        $line = $order->items->sole();
        $workOrder = $order->serviceWorkOrder()->sole();
        $this->approveOrder($order, $admin);

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/service-work-orders/branch-assignments', ['branch_id' => $branch->id, 'user_id' => $technician->id, 'reason' => 'Autorización'])->assertCreated();
        $this->postJson('/api/v1/service-work-orders/'.$workOrder->id.'/assign', ['branch_id' => $branch->id, 'assigned_to' => $technician->id, 'reason' => 'Responsable'])->assertOk();
        $assignment = ServiceBranchAssignment::query()->where('branch_id', $branch->id)->where('user_id', $technician->id)->sole();
        Sanctum::actingAs($technician);
        $this->getJson('/api/v1/service-work-orders/'.$workOrder->id)->assertOk()->assertJsonPath('data.execution_ready', true);

        Sanctum::actingAs($admin);
        $this->patchJson('/api/v1/service-work-orders/branch-assignments/'.$assignment->id.'/revoke', ['reason' => 'Cambio de turno QA'])->assertOk();
        $this->assertSame(1, $assignment->events()->where('event', 'revoked')->count());
        Sanctum::actingAs($technician);
        $this->getJson('/api/v1/service-work-orders/'.$workOrder->id)->assertNotFound();
        $this->postJson('/api/v1/service-work-orders/orders/'.$order->id.'/lines/'.$line->id.'/start')->assertNotFound();
        $this->assertSame(1, OrderServiceExecutionEvent::query()->where('order_item_id', $line->id)->count());

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/service-work-orders/branch-assignments', ['branch_id' => $branch->id, 'user_id' => $technician->id, 'reason' => 'Reactivación QA'])->assertCreated();
        $this->postJson('/api/v1/service-work-orders/'.$workOrder->id.'/assign', ['branch_id' => $branch->id, 'assigned_to' => $technician->id, 'reason' => 'Reasignación QA'])->assertOk();
        $technician->forceFill(['is_active' => false])->save();
        $this->postJson('/api/v1/service-work-orders/orders/'.$order->id.'/lines/'.$line->id.'/start')->assertUnprocessable();
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/service-lines/'.$line->id.'/start')->assertUnprocessable();
        $this->assertSame(1, OrderServiceExecutionEvent::query()->where('order_item_id', $line->id)->count());
    }

    public function test_historical_paid_service_order_without_work_order_remains_readable_and_keeps_legacy_admin_execution(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $serviceCode = 'LEGACY-WO-'.Str::upper(Str::random(6));
        $service = CatalogService::query()->create([
            'code' => $serviceCode, 'normalized_code' => $serviceCode,
            'name' => 'Servicio histórico QA', 'price' => '20.00', 'currency' => 'PEN', 'is_active' => true,
        ]);
        $order = Order::query()->create([
            'user_id' => $customer->id, 'status' => 'pending', 'total' => '20.00', 'shipping_info' => [],
            'payment_method' => 'transferencia', 'payment_status' => 'pending', 'delivery_type' => 'pickup',
            'tracking_status' => 'pending', 'fulfillment_status' => 'preparing',
        ]);
        $line = OrderItem::query()->forceCreate([
            'order_id' => $order->id, 'line_type' => 'service', 'service_id' => $service->id,
            'product_name' => 'Servicio histórico QA', 'line_name_snapshot' => 'Servicio histórico QA',
            'line_code_snapshot' => $service->code, 'quantity' => 1, 'price' => '20.00',
            'regular_price' => '20.00', 'subtotal' => '20.00',
        ]);
        OrderServiceExecutionEvent::query()->create([
            'order_item_id' => $line->id, 'from_status' => null, 'to_status' => OrderServiceExecutionEvent::NOT_STARTED,
            'event_type' => 'registered_at_checkout', 'actor_id' => $admin->id, 'idempotency_key' => 'legacy-order-service-'.$line->id,
            'created_at' => now(),
        ]);
        $this->approveOrder($order, $admin);
        $this->assertDatabaseMissing('service_work_orders', ['order_id' => $order->id]);

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/orders/'.$order->id.'/fulfillment')->assertOk()
            ->assertJsonPath('order.items.0.execution_status', OrderServiceExecutionEvent::NOT_STARTED)
            ->assertJsonPath('order.items.0.execution_actions.start', true);
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/service-lines/'.$line->id.'/start')->assertOk()
            ->assertJsonPath('execution_status', OrderServiceExecutionEvent::IN_PROGRESS);
        $this->assertDatabaseMissing('service_work_orders', ['order_id' => $order->id]);
    }

    public function test_other_roles_cannot_use_work_order_mutations_and_user_role_has_no_delivery_capability(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $technician = User::factory()->create(['role' => 'service_technician', 'is_active' => true]);
        $branch = Branch::create([
            'code' => 'WOP-'.Str::upper(Str::random(5)), 'name' => 'Sede permisos QA', 'address' => 'Av. QA 300',
            'department' => 'Lima', 'province' => 'Lima', 'district' => 'Lima', 'allows_pickup' => true,
            'serves_public' => true, 'is_active' => true,
        ]);
        Sanctum::actingAs(User::factory()->create(['role' => 'treasury', 'is_active' => true]));
        $this->getJson('/api/v1/service-work-orders')->assertForbidden();
        $this->postJson('/api/v1/service-work-orders/branch-assignments', ['branch_id' => $branch->id, 'user_id' => $technician->id])->assertForbidden();

        Sanctum::actingAs($admin);
        $created = $this->postJson('/api/v1/admin/users', [
            'name' => 'Técnico QA', 'email' => 'technician-'.Str::lower(Str::random(8)).'@example.test',
            'password' => 'SyntheticQa#2026', 'password_confirmation' => 'SyntheticQa#2026',
            'role' => 'service_technician', 'can_deliver' => true, 'is_active' => true,
        ])->assertCreated();
        $this->assertSame('service_technician', $created->json('data.role'));
        $this->assertFalse((bool) $created->json('data.can_deliver'));
    }

    private function approveOrder(Order $order, User $admin): void
    {
        $confirmedAt = now();
        PaymentTransaction::forceCreate([
            'order_id' => $order->id, 'gateway' => 'manual', 'payment_method' => 'transferencia',
            'transaction_type' => PaymentTransaction::PAYMENT, 'status' => PaymentTransaction::APPROVED,
            'amount' => $order->total, 'currency' => 'PEN', 'idempotency_key' => 'work-order-payment-'.$order->id,
            'approved_scope_key' => PaymentTransaction::approvedScopeKeyForOrder((int) $order->id),
            'confirmed_by' => $admin->id, 'confirmed_at' => $confirmedAt,
        ]);
        $order->forceFill(['payment_status' => 'approved', 'paid_at' => $confirmedAt])->save();
    }
}
