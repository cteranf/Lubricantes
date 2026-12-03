<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ServiceBranchAssignment;
use App\Services\OrderServiceExecutionService;
use App\Services\ServiceWorkOrderService;
use Illuminate\Http\Request;

class ServiceWorkOrderController extends Controller
{
    public function __construct(
        private ServiceWorkOrderService $workOrders,
        private OrderServiceExecutionService $execution,
    ) {}

    public function index(Request $request)
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'branch_id' => ['nullable', 'integer', 'min:1', 'exists:branches,id'],
            'assigned_to' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
            'sales_channel' => ['nullable', 'in:web,pos'],
            'status' => ['nullable', 'in:unknown,not_started,in_progress,completed,cancelled,mixed'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = $this->workOrders->listing($request->user(), $data);

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(), 'per_page' => $page->perPage(),
                'total' => $page->total(), 'last_page' => $page->lastPage(),
                'from' => $page->firstItem(), 'to' => $page->lastItem(),
            ],
        ]);
    }

    public function options(Request $request)
    {
        abort_unless($request->user()->is_active && $request->user()->isAdmin(), 403);

        return response()->json($this->workOrders->assignmentOptions());
    }

    public function show(Request $request, int $workOrder)
    {
        return response()->json(['data' => $this->workOrders->detail($request->user(), $workOrder)]);
    }

    public function assign(Request $request, int $workOrder)
    {
        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1', 'exists:branches,id'],
            'assigned_to' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        return response()->json(['data' => $this->workOrders->assign($request->user(), $workOrder, (int) $data['branch_id'], isset($data['assigned_to']) ? (int) $data['assigned_to'] : null, $data['reason'])]);
    }

    public function updateDetails(Request $request, int $workOrder)
    {
        $data = $request->validate([
            'vehicle_plate' => ['nullable', 'string', 'max:16', 'regex:/^[A-Za-z0-9 -]+$/'],
            'vehicle_make' => ['nullable', 'string', 'max:80'],
            'vehicle_model' => ['nullable', 'string', 'max:80'],
            'odometer_km' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'internal_notes' => ['nullable', 'string', 'max:2000'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        if (isset($data['vehicle_plate'])) {
            $data['vehicle_plate'] = mb_strtoupper(trim($data['vehicle_plate']));
        }
        foreach (['vehicle_make', 'vehicle_model', 'internal_notes', 'reason'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }

        return response()->json(['data' => $this->workOrders->updateDetails($request->user(), $workOrder, $data)]);
    }

    public function grant(Request $request)
    {
        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1', 'exists:branches,id'],
            'user_id' => ['required', 'integer', 'min:1', 'exists:users,id'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json(['data' => $this->workOrders->grantBranch($request->user(), (int) $data['branch_id'], (int) $data['user_id'], $data['reason'] ?? null)], 201);
    }

    public function revoke(Request $request, ServiceBranchAssignment $assignment)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return response()->json(['data' => $this->workOrders->revokeBranch($request->user(), (int) $assignment->id, $data['reason'])]);
    }

    public function start(Request $request, Order $order, OrderItem $orderItem)
    {
        $data = $request->validate(['observation' => ['nullable', 'string', 'max:500']]);

        return response()->json($this->execution->start($order, $orderItem, $request->user(), $data['observation'] ?? null));
    }

    public function complete(Request $request, Order $order, OrderItem $orderItem)
    {
        $data = $request->validate(['observation' => ['nullable', 'string', 'max:500']]);

        return response()->json($this->execution->complete($order, $orderItem, $request->user(), $data['observation'] ?? null));
    }
}
