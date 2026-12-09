<?php

namespace App\Services;

use App\Exceptions\InventoryException;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\OrderDelivery;
use App\Models\OrderDeliveryHistory;
use App\Models\OrderFulfillmentHistory;
use App\Models\OrderItem;
use App\Models\PaymentSubmission;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Support\EffectiveInventoryReservationStatus;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderFulfillmentService
{
    public function __construct(
        private InventoryService $inventory,
        private OrderPickingPackingService $handling,
        private PickupDeadlineService $pickupDeadline,
        private OrderPaymentService $payments,
        private OrderServiceExecutionService $serviceExecution,
    ) {}

    public function startPreparation(Order $order, User $user, ?string $observation = null): array
    {
        return DB::transaction(function () use ($order, $user, $observation) {
            $order = $this->lock($order);
            $this->assertProductFulfillment($order);
            $from = $order->effectiveFulfillmentStatus();
            if ($from === Order::FULFILLMENT_PREPARING) {
                $this->handling->initializeForOrder($order);

                return $this->present($order);
            }
            $this->requireState($from, Order::FULFILLMENT_RESERVED, 'Solo un pedido reservado puede iniciar preparacion.');
            if (in_array($order->status, ['canceled', 'rejected', 'delivered'], true)) {
                $this->invalid('El pedido finalizado no puede prepararse.');
            }

            if ($this->inventory->orderUsesReservationFlow($order)) {
                $reservations = $order->reservations()->lockForUpdate()->get();
                if ($reservations->count() !== $order->items()->where('line_type', 'product')->count()) {
                    $this->invalid('El pedido no tiene reservas validas para preparar.');
                }
                $now = now();
                $reservationUnavailable = $reservations->contains('status', InventoryReservation::EXPIRED)
                    || $reservations->contains('status', InventoryReservation::RELEASED)
                    || $reservations->contains(fn (InventoryReservation $reservation): bool => $reservation->status === InventoryReservation::ACTIVE
                        && (! $reservation->expires_at || $reservation->expires_at->lessThanOrEqualTo($now)
                            || ($order->reserved_until && $order->reserved_until->lessThanOrEqualTo($now))));
                if ($reservationUnavailable) {
                    $this->invalid('La reserva vencio o fue liberada; el pedido no puede prepararse.');
                }
                if ($order->payment_status !== 'approved' && ! $this->allowsPreparationBeforePayment($order)) {
                    $this->invalid('El pago debe estar aprobado antes de preparar este pedido.');
                }
                if ($reservations->contains('status', InventoryReservation::ACTIVE)) {
                    try {
                        $this->inventory->consumeOrderReservation($order, $user);
                    } catch (InventoryException $e) {
                        $this->invalid($e->getMessage());
                    }
                }
                if ($order->reservations()->where('status', '!=', InventoryReservation::CONSUMED)->exists()) {
                    $this->invalid('El inventario del pedido no esta completamente consumido.');
                }
            }

            $order->update(['fulfillment_status' => Order::FULFILLMENT_PREPARING, 'preparing_at' => $order->preparing_at ?: now(), 'prepared_by' => $order->prepared_by ?: $user->id, 'status' => 'confirmed', 'tracking_status' => 'processing']);
            $this->handling->initializeForOrder($order);
            $this->record($order, $from, Order::FULFILLMENT_PREPARING, $user, $observation, ['payment_method' => $order->payment_method]);

            return $this->present($order->refresh());
        });
    }

    public function approveTransfer(Order $order, User $user): array
    {
        return DB::transaction(function () use ($order, $user) {
            $order = $this->lock($order);
            if ($order->payment_method !== 'transferencia') {
                $this->invalid('Solo los pedidos por transferencia se aprueban manualmente.');
            }
            if (PaymentSubmission::query()->where('order_id', $order->id)->exists()) {
                throw new HttpResponseException(response()->json([
                    'message' => 'La aprobación de esta transferencia debe realizarse desde Tesorería.',
                    'code' => 'treasury_approval_required',
                ], 409));
            }
            if ($order->payment_status === 'approved') {
                return $this->present($order);
            }
            if ($order->effectiveFulfillmentStatus() !== Order::FULFILLMENT_RESERVED) {
                $this->invalid('La transferencia debe aprobarse antes de iniciar preparacion.');
            }
            if ($this->inventory->orderUsesReservationFlow($order)) {
                $reservations = InventoryReservation::query()
                    ->where('order_id', $order->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                $itemsCount = $order->items()->where('line_type', 'product')->count();
                $reservationIsCurrent = $order->isServiceOnly()
                    ? $itemsCount === 0 && $reservations->isEmpty()
                    : $order->reserved_until
                        && $order->reserved_until->isFuture()
                        && $itemsCount > 0
                        && $reservations->count() === $itemsCount
                        && $reservations->every(fn (InventoryReservation $reservation): bool => $reservation->status === InventoryReservation::ACTIVE
                            && $reservation->expires_at !== null
                            && $reservation->expires_at->isFuture()
                        );

                if (! $reservationIsCurrent) {
                    $this->invalid('La reserva del pedido venció y no puede aprobarse.');
                }

                if (! $order->isServiceOnly()) {
                    try {
                        $this->inventory->consumeOrderReservation($order, $user);
                    } catch (InventoryException $e) {
                        $this->invalid($e->getMessage());
                    }
                }
            }
            $order->update(['payment_status' => 'approved', 'paid_at' => $order->paid_at ?: now(), 'status' => 'confirmed', 'tracking_status' => 'confirmed']);

            return $this->present($order->refresh());
        });
    }

    public function markAsReady(Order $order, User $user, ?string $observation = null): array
    {
        return DB::transaction(function () use ($order, $user, $observation) {
            $order = $this->lock($order);
            $this->assertProductFulfillment($order);
            $from = $order->effectiveFulfillmentStatus();
            if ($from === Order::FULFILLMENT_READY) {
                return $this->present($order);
            }
            $this->requireState($from, Order::FULFILLMENT_PREPARING, 'Solo un pedido en preparacion puede marcarse como listo.');
            $this->handling->assertReadyForFulfillment($order);
            $this->assertInventoryConsumed($order);
            $readyAt = $order->ready_at ?: now();
            $updates = ['fulfillment_status' => Order::FULFILLMENT_READY, 'ready_at' => $readyAt, 'ready_by' => $order->ready_by ?: $user->id, 'status' => $order->isPickup() ? 'confirmed' : 'shipped', 'tracking_status' => $order->isPickup() ? 'ready_for_pickup' : 'shipped'];
            if ($order->isPickup()) {
                $updates['ready_for_pickup_at'] = $order->ready_for_pickup_at ?: $readyAt;
                $updates['pickup_deadline_at'] = $order->pickup_deadline_at ?: $this->pickupDeadline->calculate($updates['ready_for_pickup_at']);
            }
            $order->update($updates);
            $this->record($order, $from, Order::FULFILLMENT_READY, $user, $observation, $order->isPickup() ? ['pickup_deadline_at' => $order->pickup_deadline_at?->toIso8601String()] : []);

            return $this->present($order->refresh());
        });
    }

    public function markAsPickedUp(Order $order, User $user, ?string $observation = null, bool $moneyReceived = false, ?string $collectionMethod = null): array
    {
        return DB::transaction(function () use ($order, $user, $observation, $moneyReceived, $collectionMethod) {
            $order = $this->lock($order);
            $this->assertProductFulfillment($order);
            if (! $order->isPickup()) {
                $this->invalid('Solo un pedido con recojo en sede puede marcarse como recogido.');
            }
            if ($order->picked_up_at || $order->tracking_status === 'picked_up') {
                $this->invalid('El pedido ya fue registrado como recogido.');
            }
            $from = $order->effectiveFulfillmentStatus();
            $this->requireState($from, Order::FULFILLMENT_READY, 'El pedido debe estar listo para recojo antes de registrarlo como recogido.');
            $this->assertInventoryConsumed($order);
            if (! $this->payments->verifiedFullPaymentFor($order)) {
                if (! in_array($order->payment_method, ['contra_entrega', 'pago_en_sede'], true) || ! $moneyReceived || ! $collectionMethod) {
                    $this->invalid('Debe existir un pago completo aprobado verificable o confirmar el cobro en sede antes del recojo.');
                }
                $this->payments->confirmCashOnDeliveryCollection($order, $user, $collectionMethod, null, now(), $user);
                if (! $this->payments->verifiedFullPaymentFor($order->refresh())) {
                    $this->invalid('No se pudo verificar el pago completo; el recojo no fue registrado.');
                }
            }
            $pickedUpAt = now();
            $order->update(['fulfillment_status' => Order::FULFILLMENT_DELIVERED, 'picked_up_at' => $pickedUpAt, 'delivered_at' => $pickedUpAt, 'delivered_by' => $user->id, 'status' => 'delivered', 'tracking_status' => 'picked_up']);
            $this->record($order, $from, Order::FULFILLMENT_DELIVERED, $user, $observation, ['pickup' => true, 'deadline_status' => $order->pickupDeadlineStatus()]);

            return $this->present($order->refresh());
        });
    }

    public function markAsDelivered(Order $order, User $user, ?string $observation = null): array
    {
        return DB::transaction(function () use ($order, $user, $observation) {
            $order = $this->lock($order);
            $this->assertProductFulfillment($order);
            if ($order->delivery_flow_version) {
                $delivery = OrderDelivery::where('order_id', $order->id)->lockForUpdate()->first();
                if (! $delivery || $delivery->status !== OrderDelivery::DELIVERED) {
                    $this->invalid('Los pedidos del nuevo flujo deben confirmarse desde Despacho y entrega.');
                }

                if ($this->orderDeliveryFinalizationIsComplete($order, $delivery)) {
                    return $this->present($order);
                }

                return $this->finalizeLockedDelivery(
                    $order,
                    $user,
                    $observation,
                    $this->deliveryCompletionTime($order, $delivery)
                );
            }

            $from = $order->effectiveFulfillmentStatus();
            if ($from === Order::FULFILLMENT_DELIVERED) {
                return $this->present($order);
            }
            $this->requireState($from, Order::FULFILLMENT_READY, 'Solo un pedido listo puede marcarse como entregado.');
            $this->assertInventoryConsumed($order);
            $deliveredAt = $order->delivered_at ?: now();
            $updates = ['fulfillment_status' => Order::FULFILLMENT_DELIVERED, 'delivered_at' => $deliveredAt, 'delivered_by' => $order->delivered_by ?: $user->id, 'status' => 'delivered', 'tracking_status' => $order->delivery_type === 'pickup' ? 'picked_up' : 'delivered'];
            if (in_array($order->payment_method, ['contra_entrega', 'pago_en_sede'], true)) {
                $updates['payment_status'] = 'approved';
                $updates['paid_at'] = $order->paid_at ?: $deliveredAt;
            }
            $order->update($updates);
            $this->record($order, $from, Order::FULFILLMENT_DELIVERED, $user, $observation, ['payment_confirmed_on_delivery' => $order->payment_method === 'contra_entrega']);

            return $this->present($order->refresh());
        });
    }

    public function finalizeDeliveredFromDelivery(Order $order, User $user, ?string $observation = null, $deliveredAt = null): array
    {
        return DB::transaction(function () use ($order, $user, $observation, $deliveredAt) {
            $order = $this->lock($order);
            $this->assertProductFulfillment($order);
            if (! $order->delivery_flow_version) {
                $this->invalid('El pedido no pertenece al flujo de despacho vigente.');
            }
            $delivery = OrderDelivery::where('order_id', $order->id)->lockForUpdate()->first();
            if (! $delivery || $delivery->status !== OrderDelivery::DELIVERED || ! $delivery->confirmed_at || ! $delivery->recipient_name || ! $delivery->recipient_document_type || ! $delivery->recipient_document_number) {
                $this->invalid('La entrega logística y sus datos mínimos deben estar confirmados.');
            }

            if ($this->orderDeliveryFinalizationIsComplete($order, $delivery)) {
                return $this->present($order);
            }

            return $this->finalizeLockedDelivery($order, $user, $observation, $deliveredAt ?: $this->deliveryCompletionTime($order, $delivery));
        });
    }

    public function cancelFulfillment(Order $order, User $user, string $reason): array
    {
        return DB::transaction(function () use ($order, $user, $reason) {
            $order = $this->lock($order);
            $from = $order->effectiveFulfillmentStatus();
            if ($from === Order::FULFILLMENT_CANCELED) {
                return $this->present($order);
            }
            if ($from === Order::FULFILLMENT_DELIVERED) {
                $this->invalid('Un pedido entregado no puede cancelarse desde este flujo.');
            }
            $serviceLines = OrderItem::query()->where('order_id', $order->id)->where('line_type', 'service')->exists();
            if ($serviceLines) {
                $this->serviceExecution->cancelUnstartedLinesWithinOrderLock($order, $user, $reason);
            }
            $delivery = OrderDelivery::where('order_id', $order->id)->lockForUpdate()->first();
            if ($delivery && in_array($delivery->status, [OrderDelivery::DISPATCHED, OrderDelivery::OUT_FOR_DELIVERY, OrderDelivery::FAILED_ATTEMPT, OrderDelivery::RESCHEDULED, OrderDelivery::DELIVERED], true)) {
                $this->invalid('El paquete ya salió; se requiere gestionar un retorno o devolución en una fase futura.');
            }
            if ($delivery && $delivery->status !== OrderDelivery::CANCELED) {
                $deliveryFrom = $delivery->status;
                $delivery->update(['status' => OrderDelivery::CANCELED, 'canceled_at' => now(), 'updated_by' => $user->id]);
                OrderDeliveryHistory::firstOrCreate(['idempotency_key' => 'delivery-order-'.$order->id.'-canceled'], ['order_id' => $order->id, 'order_delivery_id' => $delivery->id, 'event_type' => 'delivery_canceled', 'from_status' => $deliveryFrom, 'to_status' => OrderDelivery::CANCELED, 'user_id' => $user->id, 'observation' => $reason, 'created_at' => now()]);
            }

            if (! $order->isServiceOnly()) {
                if ($this->inventory->orderUsesReservationFlow($order)) {
                    if ($order->reservations()->where('status', InventoryReservation::ACTIVE)->exists()) {
                        $this->inventory->releaseOrderReservation($order);
                    }
                    $this->inventory->returnOrderCancellation($order, $user);
                } else {
                    $this->inventory->returnOrderCancellation($order, $user);
                }
                $this->handling->cancelForOrder($order, $user, $reason);
            }
            $order->update(['fulfillment_status' => Order::FULFILLMENT_CANCELED, 'status' => 'canceled', 'tracking_status' => 'canceled']);
            $this->record($order, $from, Order::FULFILLMENT_CANCELED, $user, $reason, ['inventory_was_consumed' => $order->isServiceOnly() ? false : $this->inventory->orderHasConsumedReservation($order)]);

            return $this->present($order->refresh());
        });
    }

    public function history(Order $order): array
    {
        return $this->present($order);
    }

    public function present(Order $order): array
    {
        $order->load(['user', 'items.product.images', 'items.service:id,code,name', 'items.warehouse', 'items.reservation', 'items.serviceExecutionEvents.actor:id,name', 'paymentSubmission:payment_submissions.id,payment_submissions.order_id,payment_submissions.status', 'paymentSubmissions:id,order_id,status', 'preparedBy:id,name', 'readyBy:id,name', 'deliveredBy:id,name', 'fulfillmentHistory.user:id,name', 'delivery:id,order_id,status']);
        $hasServiceLines = $order->items->contains(fn (OrderItem $item): bool => $item->isServiceLine());
        $order->setAttribute('service_execution_available', $hasServiceLines && $this->serviceExecution->canAdminExecuteOrder($order));
        $serviceOnly = $order->isServiceOnly();
        $state = $order->effectiveFulfillmentStatus();
        $legacy = ! $this->inventory->orderUsesReservationFlow($order);
        $reservationStatuses = $order->items
            ->map(fn ($item) => EffectiveInventoryReservationStatus::forItem(
                $order,
                $item->reservation,
                $order->paymentSubmission?->status
            ))
            ->filter()
            ->unique()
            ->values();
        $hasExpiredReservation = $reservationStatuses->contains(InventoryReservation::EXPIRED);
        $hasUnavailableReservation = $hasExpiredReservation || $reservationStatuses->contains(InventoryReservation::RELEASED);
        $canStart = $state === Order::FULFILLMENT_RESERVED
            && ! $hasUnavailableReservation
            && ($legacy || $this->allowsPreparationBeforePayment($order) || $order->payment_status === 'approved');
        $handling = $this->handling->getOperationalSummary($order);
        // getOperationalSummary may refresh the model; add these ephemeral,
        // safe presentation attributes only after that work has completed.
        $hasPaymentSubmission = $order->paymentSubmissions->isNotEmpty();
        $order->setAttribute('has_payment_submission', $hasPaymentSubmission);
        $order->append('payment_submission_status');
        $order->loadMissing('delivery:id,order_id,status');
        $handlingAllowsReady = ! ($handling['available'] ?? false) || ($handling['actions']['mark_ready'] ?? false);
        $hasDelivery = $order->delivery !== null;
        $canMarkReady = $state === Order::FULFILLMENT_PREPARING && $handlingAllowsReady;
        $serviceLines = $order->items->where('line_type', 'service');
        $servicesUnstarted = $serviceLines->isEmpty() || $serviceLines->every(fn ($item) => $item->serviceExecutionStatus() === 'not_started');
        $actions = ['approve_payment' => $state === Order::FULFILLMENT_RESERVED && $order->payment_method === 'transferencia' && $order->payment_status !== 'approved' && ! $hasPaymentSubmission && ! $hasExpiredReservation, 'start_preparation' => ! $serviceOnly && $canStart, 'mark_ready' => ! $serviceOnly && $canMarkReady, 'mark_ready_for_pickup' => ! $serviceOnly && $canMarkReady && $order->isPickup(), 'mark_picked_up' => ! $serviceOnly && $state === Order::FULFILLMENT_READY && $order->isPickup(), 'mark_delivered' => ! $serviceOnly && $state === Order::FULFILLMENT_READY && ! $order->isPickup() && ! $order->delivery_flow_version, 'manage_delivery' => ! $serviceOnly && $state === Order::FULFILLMENT_READY && ! $order->isPickup() && (bool) $order->delivery_flow_version, 'cancel' => in_array($state, [Order::FULFILLMENT_RESERVED, Order::FULFILLMENT_PREPARING, Order::FULFILLMENT_READY], true) && ! $hasDelivery && $servicesUnstarted];

        return ['order' => $order, 'fulfillment' => [
            'status' => $state, 'label' => $serviceOnly ? 'Servicio pendiente de coordinación' : $this->label($state), 'service_execution_status' => $serviceOnly ? 'pending_outside_delivery_flow' : null, 'actions' => $actions,
            'preparing_at' => $order->preparing_at?->toIso8601String(), 'ready_at' => $order->ready_at?->toIso8601String(), 'delivered_at' => $order->delivered_at?->toIso8601String(),
            'ready_for_pickup_at' => $order->ready_for_pickup_at?->toIso8601String(), 'pickup_deadline_at' => $order->pickup_deadline_at?->toIso8601String(), 'picked_up_at' => $order->picked_up_at?->toIso8601String(), 'pickup_deadline_status' => $order->pickupDeadlineStatus(),
            'prepared_by' => $order->preparedBy, 'ready_by' => $order->readyBy, 'delivered_by' => $order->deliveredBy,
            'payment_status' => $order->payment_status, 'reservation_status' => $serviceOnly ? 'not_applicable' : ($reservationStatuses->count() === 1 ? $reservationStatuses->first() : ($reservationStatuses->isEmpty() ? ($legacy ? 'legacy' : 'none') : 'mixed')),
            'warehouse' => $order->items->first(fn ($item) => $item->isProductLine())?->warehouse, 'expires_at' => $order->reserved_until?->toIso8601String(), 'history' => $order->fulfillmentHistory, 'picking_packing' => $handling,
        ]];
    }

    private function lock(Order $order): Order
    {
        return Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
    }

    private function requireState(string $actual, string $expected, string $message): void
    {
        if ($actual !== $expected) {
            $this->invalid($message);
        }
    }

    private function assertInventoryConsumed(Order $order): void
    {
        if ($this->inventory->orderUsesReservationFlow($order) && $order->reservations()->where('status', '!=', InventoryReservation::CONSUMED)->exists()) {
            $this->invalid('El inventario debe estar consumido antes de continuar.');
        }
    }

    private function finalizeLockedDelivery(Order $order, User $user, ?string $observation, $deliveredAt): array
    {
        $from = in_array($order->fulfillment_status, [
            Order::FULFILLMENT_RESERVED,
            Order::FULFILLMENT_PREPARING,
            Order::FULFILLMENT_READY,
            Order::FULFILLMENT_CANCELED,
            Order::FULFILLMENT_DELIVERED,
        ], true) ? $order->fulfillment_status : Order::FULFILLMENT_READY;
        $this->assertInventoryConsumed($order);
        $updates = [
            'fulfillment_status' => Order::FULFILLMENT_DELIVERED,
            'delivered_at' => $deliveredAt,
            'delivered_by' => $order->delivered_by ?: $user->id,
            'status' => 'delivered',
            'tracking_status' => $order->delivery_type === 'pickup' ? 'picked_up' : 'delivered',
        ];
        if ($order->delivery_type === 'pickup') {
            $updates['picked_up_at'] = $order->picked_up_at ?: $deliveredAt;
        }
        if (in_array($order->payment_method, ['contra_entrega', 'pago_en_sede'], true)) {
            $payment = PaymentTransaction::where('order_id', $order->id)->where('payment_method', 'contra_entrega')->where('transaction_type', PaymentTransaction::PAYMENT)->where('status', PaymentTransaction::APPROVED)->first();
            if (! $payment) {
                $this->invalid('El cobro contraentrega aprobado es obligatorio antes de finalizar la entrega.');
            }
            $updates['payment_status'] = 'approved';
            $updates['paid_at'] = $order->paid_at ?: $payment->collected_at ?: $payment->confirmed_at ?: $deliveredAt;
        }
        $order->update($updates);
        $this->record($order, $from, Order::FULFILLMENT_DELIVERED, $user, $observation, ['delivery_flow_version' => $order->delivery_flow_version, 'payment_confirmed_on_delivery' => $order->payment_method === 'contra_entrega']);

        return $this->present($order->refresh());
    }

    private function orderDeliveryFinalizationIsComplete(Order $order, OrderDelivery $delivery): bool
    {
        $expectedTrackingStatus = $order->delivery_type === 'pickup' ? 'picked_up' : 'delivered';
        $cashPaymentComplete = ! in_array($order->payment_method, ['contra_entrega', 'pago_en_sede'], true)
            || ($order->payment_status === 'approved' && $order->paid_at !== null);

        return $order->fulfillment_status === Order::FULFILLMENT_DELIVERED
            && $order->status === 'delivered'
            && $order->tracking_status === $expectedTrackingStatus
            && $order->delivered_at !== null
            && ($order->delivery_type !== 'pickup' || $order->picked_up_at !== null)
            && $cashPaymentComplete
            && OrderFulfillmentHistory::where('order_id', $order->id)
                ->where('to_status', Order::FULFILLMENT_DELIVERED)
                ->exists();
    }

    private function deliveryCompletionTime(Order $order, OrderDelivery $delivery): mixed
    {
        return $order->delivered_at
            ?: ($order->delivery_type === 'pickup' ? $order->picked_up_at : null)
            ?: ($order->delivery_type === 'pickup' ? $delivery->picked_up_at : null)
            ?: $delivery->delivered_at
            ?: $delivery->confirmed_at
            ?: now();
    }

    private function record(Order $order, string $from, string $to, User $user, ?string $observation, array $metadata = []): void
    {
        OrderFulfillmentHistory::firstOrCreate(['idempotency_key' => 'fulfillment-order-'.$order->id.'-'.$to], ['order_id' => $order->id, 'from_status' => $from, 'to_status' => $to, 'user_id' => $user->id, 'observation' => $observation ? trim($observation) : null, 'metadata' => $metadata, 'created_at' => now()]);
    }

    private function label(string $state): string
    {
        return match ($state) {
            'reserved' => 'Reservado','preparing' => 'En preparacion','ready' => 'Listo','delivered' => 'Entregado','canceled' => 'Cancelado',default => $state
        };
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['fulfillment' => [$message]]);
    }

    private function assertProductFulfillment(Order $order): void
    {
        if ($order->isServiceOnly()) {
            $this->invalid('Los servicios permanecen pendientes de coordinación fuera del flujo de preparación y entrega.');
        }
    }

    private function allowsPreparationBeforePayment(Order $order): bool
    {
        return $order->payment_method === 'contra_entrega'
            || ($order->payment_method === 'pago_en_sede' && $order->isPickup());
    }
}
