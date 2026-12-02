<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderServiceExecutionEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderServiceExecutionService
{
    public function start(Order $order, OrderItem $item, User $actor, ?string $observation = null): array
    {
        return $this->transition($order, $item, $actor, OrderServiceExecutionEvent::IN_PROGRESS, $observation);
    }

    public function complete(Order $order, OrderItem $item, User $actor, ?string $observation = null): array
    {
        return $this->transition($order, $item, $actor, OrderServiceExecutionEvent::COMPLETED, $observation);
    }

    public function cancelUnstartedLinesWithinOrderLock(Order $order, User $actor, string $reason): void
    {
        $items = OrderItem::query()->where('order_id', $order->id)->where('line_type', 'service')->orderBy('id')->lockForUpdate()->get();
        foreach ($items as $item) {
            $events = OrderServiceExecutionEvent::query()->where('order_item_id', $item->id)->orderBy('id')->lockForUpdate()->with('actor:id,name')->get();
            if ($events->last()?->to_status !== OrderServiceExecutionEvent::NOT_STARTED) {
                $this->invalid('No se puede cancelar: todas las líneas de servicio deben estar sin iniciar y con estado conocido.');
            }
        }

        foreach ($items as $item) {
            $this->append($item, OrderServiceExecutionEvent::NOT_STARTED, OrderServiceExecutionEvent::CANCELLED, 'cancelled', $actor, $reason);
        }
    }

    private function transition(Order $locator, OrderItem $itemLocator, User $actor, string $target, ?string $observation): array
    {
        return DB::transaction(function () use ($locator, $itemLocator, $actor, $target, $observation): array {
            $order = Order::query()->whereKey($locator->id)->lockForUpdate()->firstOrFail();
            $item = OrderItem::query()->whereKey($itemLocator->id)->where('order_id', $order->id)->lockForUpdate()->firstOrFail();
            if (! $item->isServiceLine()) {
                $this->invalid('La ejecución solo se registra para líneas de servicio.');
            }
            $posServiceExecutionAfterCounterPickup = $order->sales_channel === 'pos' && $order->status === 'delivered';
            if (in_array($order->status, ['canceled', 'rejected'], true)
                || (! $posServiceExecutionAfterCounterPickup && $order->status === 'delivered')
                || $order->fulfillment_status === Order::FULFILLMENT_CANCELED) {
                $this->invalid('No se puede actualizar la ejecución de un pedido finalizado.');
            }

            $events = OrderServiceExecutionEvent::query()->where('order_item_id', $item->id)->orderBy('id')->lockForUpdate()->get();
            $current = $events->last()?->to_status ?? OrderServiceExecutionEvent::UNKNOWN;
            if ($current === $target) {
                return $this->present($item, $events);
            }
            $expected = $target === OrderServiceExecutionEvent::IN_PROGRESS ? OrderServiceExecutionEvent::NOT_STARTED : OrderServiceExecutionEvent::IN_PROGRESS;
            if ($current !== $expected) {
                $this->invalid($target === OrderServiceExecutionEvent::IN_PROGRESS
                    ? 'Solo un servicio sin iniciar puede comenzar.'
                    : 'Solo un servicio en curso puede finalizarse.');
            }
            $this->append($item, $current, $target, $target === OrderServiceExecutionEvent::IN_PROGRESS ? 'started' : 'completed', $actor, $observation);
            $events = OrderServiceExecutionEvent::query()->where('order_item_id', $item->id)->orderBy('id')->with('actor:id,name')->get();

            return $this->present($item, $events);
        }, 3);
    }

    private function append(OrderItem $item, string $from, string $to, string $type, User $actor, ?string $observation): void
    {
        OrderServiceExecutionEvent::query()->firstOrCreate(
            ['idempotency_key' => 'service-execution-line-'.$item->id.'-'.$to],
            ['order_item_id' => $item->id, 'from_status' => $from, 'to_status' => $to, 'event_type' => $type, 'actor_id' => $actor->id, 'observation' => $observation ? trim($observation) : null, 'created_at' => now()]
        );
    }

    private function present(OrderItem $item, $events): array
    {
        return ['order_item_id' => $item->id, 'execution_status' => $events->last()?->to_status ?? OrderServiceExecutionEvent::UNKNOWN, 'history' => $events->map(fn ($event) => ['status' => $event->to_status, 'event' => $event->event_type, 'actor' => $event->actor?->name, 'observation' => $event->observation, 'created_at' => $event->created_at?->toIso8601String()])->values()->all()];
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['service_execution' => [$message]]);
    }
}
