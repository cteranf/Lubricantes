<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderServiceExecutionEvent;
use App\Models\PosRegister;
use App\Models\ServiceBranchAssignment;
use App\Models\ServiceBranchAssignmentEvent;
use App\Models\ServiceWorkOrder;
use App\Models\ServiceWorkOrderAudit;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ServiceWorkOrderService
{
    private const STATES = ['unknown', 'not_started', 'in_progress', 'completed', 'cancelled', 'mixed'];

    public function __construct(private ServiceWorkOrderAuthorization $authorization) {}

    public function ensureForConfirmedOrder(Order $locator, ?User $creator = null): ?ServiceWorkOrder
    {
        return DB::transaction(function () use ($locator, $creator): ?ServiceWorkOrder {
            $order = Order::query()->whereKey($locator->id)->lockForUpdate()->firstOrFail();
            if (! $order->items()->where('line_type', 'service')->exists()) {
                return null;
            }

            $branchId = $this->saleBranchId($order);
            try {
                $workOrder = ServiceWorkOrder::query()->firstOrCreate(
                    ['order_id' => $order->id],
                    ['branch_id' => $branchId, 'created_by' => $creator?->isAdmin() ? $creator->id : null]
                );
            } catch (QueryException $exception) {
                if (! $this->isUniqueViolation($exception)) {
                    throw $exception;
                }
                $workOrder = ServiceWorkOrder::query()->where('order_id', $order->id)->firstOrFail();
            }
            if ($workOrder->wasRecentlyCreated) {
                ServiceWorkOrderAudit::query()->create([
                    'service_work_order_id' => $workOrder->id,
                    'actor_id' => $creator?->isAdmin() ? $creator->id : null,
                    'event' => 'created',
                    'reason' => 'Generada automáticamente al confirmar una venta con servicios.',
                    'after_values' => ['branch_id' => $branchId, 'assigned_to' => null],
                    'created_at' => now(),
                ]);
            }

            return $workOrder;
        }, 3);
    }

    public function listing(User $actor, array $filters): LengthAwarePaginator
    {
        $query = ServiceWorkOrder::query()->with([
            'branch:id,code,name,is_active',
            'technician:id,name,is_active,role',
            'technician.serviceBranchAssignments:id,branch_id,user_id,is_active',
            'order:id,sales_channel,payment_status,paid_at,total,status,created_at,delivery_type',
            'order.paymentTransactions:id,order_id,transaction_type,status,amount',
            'order.items' => fn ($items) => $items->where('line_type', 'service')->select([
                'order_items.id', 'order_items.order_id', 'order_items.line_type', 'order_items.service_id',
                'order_items.line_name_snapshot', 'order_items.line_code_snapshot', 'order_items.product_name', 'order_items.quantity',
            ])->orderBy('order_items.id'),
            'order.items.latestServiceExecutionEvent',
        ])->whereHas('order.items', fn ($items) => $items->where('line_type', 'service'));

        $this->scopeActor($query, $actor);
        if (isset($filters['branch_id'])) {
            $query->where('branch_id', $filters['branch_id']);
        }
        if (isset($filters['assigned_to'])) {
            $query->where('assigned_to', $filters['assigned_to']);
        }
        if (isset($filters['sales_channel'])) {
            $query->whereHas('order', fn ($order) => $order->where('sales_channel', $filters['sales_channel']));
        }
        if (isset($filters['status'])) {
            $this->filterDerivedStatus($query, $filters['status']);
        }
        if (filled($filters['search'] ?? null)) {
            $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($filters['search']));
            $query->where(function (Builder $search) use ($term, $filters): void {
                if (preg_match('/\A[1-9][0-9]*\z/D', (string) $filters['search']) === 1) {
                    $search->where('service_work_orders.id', $filters['search'])
                        ->orWhere('service_work_orders.order_id', $filters['search']);
                }
                $search->orWhere('service_work_orders.vehicle_plate', 'like', '%'.$term.'%')
                    ->orWhereHas('technician', fn ($user) => $user->where('name', 'like', '%'.$term.'%'))
                    ->orWhereHas('order.items', fn ($items) => $items->where('line_type', 'service')->where(function ($line) use ($term): void {
                        $line->where('line_name_snapshot', 'like', '%'.$term.'%')->orWhere('line_code_snapshot', 'like', '%'.$term.'%');
                    }));
            });
        }

        $page = $query->orderByDesc('service_work_orders.updated_at')->orderByDesc('service_work_orders.id')
            ->paginate($filters['per_page'] ?? 25)->withQueryString();
        $page->setCollection($page->getCollection()->map(fn (ServiceWorkOrder $workOrder): array => $this->summary($workOrder, $actor->isAdmin())));

        return $page;
    }

    public function detail(User $actor, int $id): array
    {
        $query = ServiceWorkOrder::query()->with([
            'branch:id,code,name,address,district,is_active',
            'technician:id,name,is_active,role',
            'technician.serviceBranchAssignments:id,branch_id,user_id,is_active',
            'order:id,sales_channel,payment_status,paid_at,total,status,created_at,delivery_type,pickup_branch_id,pickup_branch_name_snapshot',
            'order.paymentTransactions:id,order_id,transaction_type,status,amount',
            'order.items' => fn ($items) => $items->where('line_type', 'service')->select([
                'order_items.id', 'order_items.order_id', 'order_items.line_type', 'order_items.service_id',
                'order_items.line_name_snapshot', 'order_items.line_code_snapshot', 'order_items.product_name', 'order_items.quantity', 'order_items.price', 'order_items.subtotal',
            ])->orderBy('order_items.id'),
            'order.items.serviceExecutionEvents.actor:id,name',
            'audits.actor:id,name',
        ])->whereKey($id);
        $this->scopeActor($query, $actor);
        $workOrder = $query->firstOrFail();

        return $this->detailPayload($workOrder, $actor);
    }

    public function assignmentOptions(): array
    {
        return [
            'branches' => Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'technicians' => User::query()->where('role', 'service_technician')->where('is_active', true)->orderBy('name')->get(['id', 'name', 'email']),
            'assignments' => ServiceBranchAssignment::query()->with(['branch:id,code,name', 'user:id,name,email,is_active,role'])
                ->orderBy('branch_id')->orderBy('user_id')->get(),
        ];
    }

    public function grantBranch(User $actor, int $branchId, int $userId, ?string $reason = null): ServiceBranchAssignment
    {
        $this->assertAdmin($actor);

        return DB::transaction(function () use ($actor, $branchId, $userId, $reason): ServiceBranchAssignment {
            $branch = Branch::query()->whereKey($branchId)->lockForUpdate()->firstOrFail();
            $user = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            if (! $branch->is_active || ! $user->is_active || $user->role !== 'service_technician') {
                $this->invalid('Selecciona una sede activa y una cuenta técnica activa.');
            }
            $assignment = ServiceBranchAssignment::query()->where('branch_id', $branch->id)->where('user_id', $user->id)->lockForUpdate()->first();
            $event = 'assigned';
            if ($assignment) {
                if ($assignment->is_active) {
                    return $assignment->load(['branch:id,code,name', 'user:id,name,email,is_active']);
                }
                $assignment->forceFill(['assigned_by' => $actor->id, 'is_active' => true, 'assigned_at' => now(), 'revoked_at' => null])->save();
                $event = 'reactivated';
            } else {
                $assignment = ServiceBranchAssignment::query()->create([
                    'branch_id' => $branch->id, 'user_id' => $user->id, 'assigned_by' => $actor->id,
                    'is_active' => true, 'assigned_at' => now(), 'revoked_at' => null,
                ]);
            }
            ServiceBranchAssignmentEvent::query()->create([
                'assignment_id' => $assignment->id, 'actor_id' => $actor->id, 'event' => $event,
                'reason' => $reason ? trim($reason) : null, 'created_at' => now(),
            ]);

            return $assignment->load(['branch:id,code,name', 'user:id,name,email,is_active']);
        }, 3);
    }

    public function revokeBranch(User $actor, int $assignmentId, string $reason): ServiceBranchAssignment
    {
        $this->assertAdmin($actor);

        return DB::transaction(function () use ($actor, $assignmentId, $reason): ServiceBranchAssignment {
            $assignment = ServiceBranchAssignment::query()->whereKey($assignmentId)->lockForUpdate()->firstOrFail();
            if ($assignment->is_active) {
                $assignment->forceFill(['is_active' => false, 'revoked_at' => now()])->save();
                ServiceBranchAssignmentEvent::query()->create([
                    'assignment_id' => $assignment->id, 'actor_id' => $actor->id, 'event' => 'revoked',
                    'reason' => trim($reason), 'created_at' => now(),
                ]);
            }

            return $assignment->load(['branch:id,code,name', 'user:id,name,email,is_active']);
        }, 3);
    }

    public function assign(User $actor, int $workOrderId, int $branchId, ?int $technicianId, string $reason): array
    {
        $this->assertAdmin($actor);

        return DB::transaction(function () use ($actor, $workOrderId, $branchId, $technicianId, $reason): array {
            [$order, $workOrder] = $this->lockWorkOrder($workOrderId);
            $branch = Branch::query()->whereKey($branchId)->lockForUpdate()->firstOrFail();
            if (! $branch->is_active) {
                $this->invalid('Solo se puede enrutar el trabajo a una sede activa.');
            }
            if ($this->hasStartedLine($order)) {
                if ((int) $workOrder->branch_id !== $branchId) {
                    $this->invalid('La sede no se puede cambiar después de iniciar un servicio.');
                }
            }
            if ($technicianId !== null) {
                $this->assertTechnicianAssignment($branchId, $technicianId);
            }
            $before = ['branch_id' => $workOrder->branch_id, 'assigned_to' => $workOrder->assigned_to];
            $after = ['branch_id' => $branchId, 'assigned_to' => $technicianId];
            if ($before === $after) {
                return $this->detail($actor, $workOrderId);
            }
            $workOrder->forceFill($after)->save();
            ServiceWorkOrderAudit::query()->create([
                'service_work_order_id' => $workOrder->id, 'actor_id' => $actor->id,
                'event' => $before['assigned_to'] === null ? 'assigned' : 'reassigned',
                'reason' => trim($reason), 'before_values' => $before, 'after_values' => $after, 'created_at' => now(),
            ]);

            return $this->detail($actor, $workOrderId);
        }, 3);
    }

    public function updateDetails(User $actor, int $workOrderId, array $data): array
    {
        $this->assertAdmin($actor);

        return DB::transaction(function () use ($actor, $workOrderId, $data): array {
            [, $workOrder] = $this->lockWorkOrder($workOrderId);
            $fields = ['vehicle_plate', 'vehicle_make', 'vehicle_model', 'odometer_km', 'internal_notes'];
            $before = array_intersect_key($workOrder->getAttributes(), array_flip($fields));
            $after = array_intersect_key($data, array_flip($fields));
            foreach ($fields as $field) {
                if (! array_key_exists($field, $after)) {
                    $after[$field] = $workOrder->getAttribute($field);
                }
            }
            if ($before !== $after) {
                $workOrder->forceFill($after)->save();
                ServiceWorkOrderAudit::query()->create([
                    'service_work_order_id' => $workOrder->id, 'actor_id' => $actor->id, 'event' => 'details_updated',
                    'reason' => trim($data['reason']), 'before_values' => $before, 'after_values' => $after, 'created_at' => now(),
                ]);
            }

            return $this->detail($actor, $workOrderId);
        }, 3);
    }

    public function canChangeBranchAfterOrderLock(Order $order, int $newBranchId): void
    {
        $workOrder = ServiceWorkOrder::query()->where('order_id', $order->id)->lockForUpdate()->first();
        if ($workOrder && (int) $workOrder->branch_id !== $newBranchId && $this->hasStartedLine($order)) {
            $this->invalid('La sede no se puede cambiar después de iniciar un servicio.');
        }
    }

    private function lockWorkOrder(int $id): array
    {
        $locator = ServiceWorkOrder::query()->whereKey($id)->firstOrFail();
        $order = Order::query()->whereKey($locator->order_id)->lockForUpdate()->firstOrFail();
        $workOrder = ServiceWorkOrder::query()->whereKey($id)->where('order_id', $order->id)->lockForUpdate()->firstOrFail();

        return [$order, $workOrder];
    }

    private function assertTechnicianAssignment(int $branchId, int $technicianId): ServiceBranchAssignment
    {
        $technician = User::query()->whereKey($technicianId)->lockForUpdate()->firstOrFail();
        if (! $technician->is_active || $technician->role !== 'service_technician') {
            $this->invalid('El responsable debe ser una cuenta técnica activa.');
        }
        $assignment = ServiceBranchAssignment::query()->where('branch_id', $branchId)->where('user_id', $technicianId)
            ->where('is_active', true)->lockForUpdate()->first();
        if (! $assignment) {
            $this->invalid('El responsable no tiene autorización activa para esta sede.');
        }

        return $assignment;
    }

    private function hasStartedLine(Order $order): bool
    {
        return OrderServiceExecutionEvent::query()->whereIn('order_item_id', $order->items()->where('line_type', 'service')->select('id'))
            ->where('event_type', 'started')
            // The order lock serializes this decision with execution transitions.
            // Use a locking/current read so MySQL REPEATABLE READ does not reuse
            // the earlier snapshot created while locating the work order.
            ->lockForUpdate()->exists();
    }

    private function saleBranchId(Order $order): ?int
    {
        if ($order->sales_channel === 'pos' && $order->pos_register_id) {
            return PosRegister::query()->join('warehouses', 'warehouses.id', '=', 'pos_registers.warehouse_id')
                ->where('pos_registers.id', $order->pos_register_id)->value('warehouses.branch_id');
        }

        return $order->pickup_branch_id ? (int) $order->pickup_branch_id : null;
    }

    private function summary(ServiceWorkOrder $workOrder, bool $includeFinancialDetails): array
    {
        $statuses = $workOrder->order->items->map(function (OrderItem $item): string {
            $state = $item->latestServiceExecutionEvent?->to_status;

            return in_array($state, [OrderServiceExecutionEvent::NOT_STARTED, OrderServiceExecutionEvent::IN_PROGRESS, OrderServiceExecutionEvent::COMPLETED, OrderServiceExecutionEvent::CANCELLED], true)
                ? $state : OrderServiceExecutionEvent::UNKNOWN;
        });
        $counts = $statuses->countBy()->all();
        $derived = count($counts) === 1 ? (string) array_key_first($counts) : (count($counts) === 0 ? 'unknown' : 'mixed');

        $order = [
            'id' => (int) $workOrder->order->id,
            'sales_channel' => $workOrder->order->sales_channel,
            'status' => $workOrder->order->status,
            'created_at' => $workOrder->order->created_at?->toIso8601String(),
        ];
        if ($includeFinancialDetails) {
            $order += [
                'payment_status' => $workOrder->order->payment_status,
                'paid_at' => $workOrder->order->paid_at?->toIso8601String(),
                'total' => (string) $workOrder->order->total,
            ];
        }

        return [
            'id' => (int) $workOrder->id,
            'order' => $order,
            'branch' => $workOrder->branch ? ['id' => (int) $workOrder->branch->id, 'code' => $workOrder->branch->code, 'name' => $workOrder->branch->name] : null,
            'technician' => $workOrder->technician ? ['id' => (int) $workOrder->technician->id, 'name' => $workOrder->technician->name, 'is_active' => $workOrder->technician->is_active] : null,
            'execution_status' => $derived,
            'execution_ready' => $this->executionReady($workOrder),
            'execution_counts' => $counts,
            'service_lines' => $workOrder->order->items->map(fn (OrderItem $item): array => [
                'id' => (int) $item->id, 'name' => $item->line_name_snapshot ?: $item->product_name ?: 'Servicio del pedido',
                'code' => $item->line_code_snapshot, 'quantity' => (int) $item->quantity,
                'execution_status' => $item->latestServiceExecutionEvent?->to_status ?? OrderServiceExecutionEvent::UNKNOWN,
            ])->values()->all(),
            'updated_at' => $workOrder->updated_at?->toIso8601String(),
        ];
    }

    private function executionReady(ServiceWorkOrder $workOrder): bool
    {
        $branch = $workOrder->branch;
        $technician = $workOrder->technician;
        if (! $this->authorization->hasVerifiedFullPayment($workOrder->order)
            || in_array($workOrder->order->status, ['canceled', 'rejected'], true)
            || $workOrder->order->fulfillment_status === Order::FULFILLMENT_CANCELED
            || ! $branch?->is_active
            || ! $technician?->is_active
            || $technician->role !== 'service_technician') {
            return false;
        }

        return $technician->serviceBranchAssignments->contains(fn (ServiceBranchAssignment $assignment): bool => (int) $assignment->branch_id === (int) $branch->id && $assignment->is_active
        );
    }

    private function detailPayload(ServiceWorkOrder $workOrder, User $actor): array
    {
        $isAdmin = $actor->isAdmin();
        $summary = $this->summary($workOrder, $isAdmin);
        $summary['vehicle'] = ['plate' => $workOrder->vehicle_plate, 'make' => $workOrder->vehicle_make, 'model' => $workOrder->vehicle_model, 'odometer_km' => $workOrder->odometer_km];
        if ($isAdmin) {
            $summary['internal_notes'] = $workOrder->internal_notes;
        }
        $summary['branch'] = $workOrder->branch ? ['id' => (int) $workOrder->branch->id, 'code' => $workOrder->branch->code, 'name' => $workOrder->branch->name, 'address' => $workOrder->branch->address, 'district' => $workOrder->branch->district] : null;
        $summary['service_lines'] = $workOrder->order->items->map(function (OrderItem $item) use ($isAdmin): array {
            $line = [
                'id' => (int) $item->id, 'name' => $item->line_name_snapshot ?: $item->product_name ?: 'Servicio del pedido',
                'code' => $item->line_code_snapshot, 'quantity' => (int) $item->quantity,
                'execution_status' => $item->serviceExecutionStatus(),
                'history' => $item->serviceExecutionEvents->map(fn (OrderServiceExecutionEvent $event): array => [
                    'status' => $event->to_status, 'event' => $event->event_type, 'actor' => $event->actor?->name,
                    'observation' => $event->observation, 'created_at' => $event->created_at?->toIso8601String(),
                ])->values()->all(),
            ];
            if ($isAdmin) {
                $line['price'] = (string) $item->price;
                $line['subtotal'] = (string) $item->subtotal;
            }

            return $line;
        })->values()->all();
        if ($isAdmin) {
            $summary['audits'] = $workOrder->audits->map(fn (ServiceWorkOrderAudit $audit): array => [
                'event' => $audit->event, 'reason' => $audit->reason, 'actor' => $audit->actor?->name,
                'before' => $audit->before_values, 'after' => $audit->after_values, 'created_at' => $audit->created_at?->toIso8601String(),
            ])->values()->all();
        }

        return $summary;
    }

    private function scopeActor(Builder $query, User $actor): void
    {
        if ($actor->isAdmin() && $actor->is_active) {
            return;
        }
        abort_unless($actor->is_active && $actor->role === 'service_technician', 403);
        $branchIds = ServiceBranchAssignment::query()->where('user_id', $actor->id)->where('is_active', true)->select('branch_id');
        $query->where('assigned_to', $actor->id)->whereIn('branch_id', $branchIds);
    }

    private function filterDerivedStatus(Builder $query, string $state): void
    {
        if (! in_array($state, self::STATES, true)) {
            return;
        }
        $latest = "COALESCE((SELECT e.to_status FROM order_service_execution_events e WHERE e.order_item_id = oi.id ORDER BY e.id DESC LIMIT 1), 'unknown')";
        $distinct = "(SELECT COUNT(DISTINCT {$latest}) FROM order_items oi WHERE oi.order_id = service_work_orders.order_id AND oi.line_type = 'service')";
        if ($state === 'mixed') {
            $query->whereRaw("{$distinct} > 1");

            return;
        }
        $query->whereRaw("{$distinct} = 1")
            ->whereRaw("EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = service_work_orders.order_id AND oi.line_type = 'service' AND {$latest} = ?)", [$state]);
    }

    private function assertAdmin(User $actor): void
    {
        abort_unless($actor->is_active && $actor->isAdmin(), 403);
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return in_array((string) $exception->getCode(), ['23000', '23505'], true);
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['service_work_order' => [$message]]);
    }
}
