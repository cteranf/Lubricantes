<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentTransaction;
use App\Models\ServiceBranchAssignment;
use App\Models\ServiceWorkOrder;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class ServiceWorkOrderAuthorization
{
    public function __construct(private MoneyService $money) {}

    public function assertCanExecute(Order $order, OrderItem $item, User $actor): void
    {
        if (! $actor->is_active || (! $actor->isAdmin() && $actor->role !== 'service_technician')) {
            abort(403);
        }
        if (! $item->isServiceLine()) {
            $this->invalid('La ejecución solo se registra para líneas de servicio.');
        }
        if (in_array($order->status, ['canceled', 'rejected'], true)
            || $order->fulfillment_status === Order::FULFILLMENT_CANCELED
            || ($order->status === 'delivered' && $order->sales_channel !== 'pos')) {
            $this->invalid('No se puede actualizar la ejecución de un pedido cancelado o finalizado.');
        }

        $this->assertFullyPaid($order);

        $workOrder = ServiceWorkOrder::query()->where('order_id', $order->id)->lockForUpdate()->first();
        if (! $workOrder) {
            if (! $actor->isAdmin()) {
                abort(404);
            }

            // Historical orders without a work order keep their existing admin
            // workflow; no synthetic work order or execution evidence is added.
            return;
        }

        if (! $workOrder->branch_id || ! $workOrder->assigned_to) {
            if (! $actor->isAdmin()) {
                abort(404);
            }
            $this->invalid('Asigna una sede y una persona técnica autorizada antes de iniciar o finalizar el trabajo.');
        }
        if (! $actor->isAdmin() && ((int) $workOrder->assigned_to !== (int) $actor->id
            || ! ServiceBranchAssignment::query()->where('branch_id', $workOrder->branch_id)
                ->where('user_id', $actor->id)->where('is_active', true)->lockForUpdate()->exists())) {
            abort(404);
        }
        $technician = User::query()->whereKey($workOrder->assigned_to)->lockForUpdate()->first();
        $authorized = $technician && $technician->is_active && $technician->role === 'service_technician'
            && ServiceBranchAssignment::query()->where('branch_id', $workOrder->branch_id)
                ->where('user_id', $technician->id)->where('is_active', true)->lockForUpdate()->exists();
        if (! $authorized) {
            $this->invalid('La persona asignada ya no tiene autorización activa para esta sede. Reasigna el trabajo desde Administración.');
        }
    }

    public function assertFullyPaid(Order $order): void
    {
        if ($order->payment_status !== 'approved' || ! $order->paid_at) {
            $this->invalid('El trabajo solo puede comenzar cuando el pedido esté pagado por completo y la aprobación esté confirmada.');
        }

        $transactions = PaymentTransaction::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
        $approvedMinor = 0;
        foreach ($transactions as $transaction) {
            if ($transaction->transaction_type === PaymentTransaction::REFUND) {
                $this->invalid('El pedido tiene una devolución registrada y no admite nuevas acciones de ejecución.');
            }
            if ($transaction->transaction_type === PaymentTransaction::PAYMENT && $transaction->status === PaymentTransaction::APPROVED) {
                try {
                    $approvedMinor += $this->money->toMinor((string) $transaction->amount);
                } catch (\InvalidArgumentException) {
                    $this->invalid('No se pudo verificar el importe pagado. Solicita revisión de Tesorería.');
                }
            }
        }
        try {
            $orderMinor = $this->money->toMinor((string) $order->total);
        } catch (\InvalidArgumentException) {
            $this->invalid('No se pudo verificar el total del pedido.');
        }
        if ($approvedMinor !== $orderMinor) {
            $this->invalid('El pedido no tiene transacciones aprobadas verificables por el total completo.');
        }
    }

    public function hasVerifiedFullPayment(Order $order): bool
    {
        if ($order->payment_status !== 'approved' || ! $order->paid_at) {
            return false;
        }

        $transactions = $order->relationLoaded('paymentTransactions')
            ? $order->paymentTransactions
            : PaymentTransaction::query()->where('order_id', $order->id)->get(['transaction_type', 'status', 'amount']);
        $approvedMinor = 0;
        foreach ($transactions as $transaction) {
            if ($transaction->transaction_type === PaymentTransaction::REFUND) {
                return false;
            }
            if ($transaction->transaction_type === PaymentTransaction::PAYMENT && $transaction->status === PaymentTransaction::APPROVED) {
                try {
                    $approvedMinor += $this->money->toMinor((string) $transaction->amount);
                } catch (\InvalidArgumentException) {
                    return false;
                }
            }
        }

        try {
            return $approvedMinor === $this->money->toMinor((string) $order->total);
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    public function canAdminExecuteOrder(Order $order): bool
    {
        if (! $this->hasVerifiedFullPayment($order)
            || in_array($order->status, ['canceled', 'rejected'], true)
            || $order->fulfillment_status === Order::FULFILLMENT_CANCELED) {
            return false;
        }

        $workOrder = ServiceWorkOrder::query()->where('order_id', $order->id)->first();
        if (! $workOrder) {
            return true;
        }
        if (! $workOrder->branch_id || ! $workOrder->assigned_to) {
            return false;
        }

        return ServiceBranchAssignment::query()->where('branch_id', $workOrder->branch_id)
            ->where('user_id', $workOrder->assigned_to)->where('is_active', true)
            ->whereHas('user', fn ($user) => $user->where('is_active', true)->where('role', 'service_technician'))
            ->exists();
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['service_execution' => [$message]]);
    }
}
