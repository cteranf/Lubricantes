<?php

namespace App\Http\Resources;

use App\Support\EffectiveInventoryReservationStatus;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminOrderListResource extends JsonResource
{
    public function toArray($request): array
    {
        $serviceOnly = $this->items->isNotEmpty() && $this->items->every(fn ($item) => ($item->line_type ?: 'product') === 'service');
        $firstItem = $this->items->first(fn ($item) => ($item->line_type ?: 'product') === 'product');

        return [
            'id' => $this->id,
            'sales_channel' => $this->sales_channel ?? 'web',
            'created_at' => $this->created_at?->toIso8601String(),
            'customer_name' => $this->user?->name ?? 'Invitado',
            'total' => $this->total,
            'payment_method' => $this->payment_method,
            'payment_status' => $this->payment_status,
            'status' => $this->status,
            'fulfillment_status' => $serviceOnly ? null : $this->effectiveFulfillmentStatus(),
            'service_only' => $serviceOnly,
            'service_execution_status' => $serviceOnly ? 'pending_outside_delivery_flow' : null,
            'service_names' => $serviceOnly ? $this->items->map(fn ($item) => $item->getAttribute('line_name_snapshot') ?: $item->getAttribute('product_name') ?: ($item->relationLoaded('service') ? $item->service?->name : null) ?: 'Servicio no disponible')->values()->all() : [],
            'delivery_type' => $this->delivery_type,
            'pickup_branch_name_snapshot' => $this->pickup_branch_name_snapshot,
            'warehouse_name' => $firstItem?->warehouse?->name,
            'reservation_status' => EffectiveInventoryReservationStatus::forItem(
                $this->resource,
                $firstItem?->currentReservation,
                $this->paymentSubmission?->status
            ),
            'has_payment_submission' => (bool) $this->has_payment_submission,
            'payment_submission_status' => $this->paymentSubmission?->status,
        ];
    }
}
