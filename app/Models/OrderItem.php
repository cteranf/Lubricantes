<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class OrderItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'line_type',
        'product_id',
        'service_id',
        'product_name',
        'product_sku_snapshot',
        'line_name_snapshot',
        'line_code_snapshot',
        'service_unit_code_snapshot',
        'service_quantity_nature_snapshot',
        'warehouse_id',
        'quantity',
        'price',
        'regular_price',
        'promotion_id',
        'subtotal',
        'tax_snapshot',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    protected $casts = [
        'tax_snapshot' => 'array',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function service()
    {
        return $this->belongsTo(CatalogService::class, 'service_id');
    }

    public function getLineNameAttribute(): string
    {
        if ($this->line_name_snapshot || $this->product_name) {
            return (string) ($this->line_name_snapshot ?: $this->product_name);
        }

        if ($this->isServiceLine()) {
            return (string) ($this->service?->name ?: 'Servicio no disponible');
        }

        return (string) ($this->product?->name ?: 'Producto no disponible');
    }

    public function getLineCodeAttribute(): ?string
    {
        return $this->line_code_snapshot ?: $this->product_sku_snapshot ?: $this->service?->code;
    }

    public function isProductLine(): bool
    {
        return ($this->line_type ?: 'product') === 'product';
    }

    public function isServiceLine(): bool
    {
        return $this->line_type === 'service';
    }

    public function promotion()
    {
        return $this->belongsTo(ProductPromotion::class, 'promotion_id');
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * All reservation versions for this item, from the original reservation
     * through any future reassignment versions.
     */
    public function reservations(): HasMany
    {
        return $this->hasMany(InventoryReservation::class)
            ->orderBy('reservation_sequence')
            ->orderBy('id');
    }

    /**
     * The reservation that currently represents this item.
     *
     * The id tie-breaker is defensive: the database makes a sequence unique
     * per item, but the relationship remains deterministic for legacy data.
     */
    public function currentReservation(): HasOne
    {
        return $this->hasOne(InventoryReservation::class)->ofMany([
            'reservation_sequence' => 'max',
            'id' => 'max',
        ]);
    }

    /**
     * Backwards-compatible relation name for existing read consumers.
     *
     * It deliberately aliases the current reservation rather than returning
     * an arbitrary historical first row, and remains eager-loadable.
     */
    public function reservation(): HasOne
    {
        return $this->currentReservation();
    }

    public function handlingItem()
    {
        return $this->hasOne(OrderHandlingItem::class);
    }

    public function serviceExecutionEvents(): HasMany
    {
        return $this->hasMany(OrderServiceExecutionEvent::class)->orderBy('id');
    }

    public function latestServiceExecutionEvent(): HasOne
    {
        return $this->hasOne(OrderServiceExecutionEvent::class)->latestOfMany('id');
    }

    public function serviceExecutionStatus(): string
    {
        if (! $this->isServiceLine()) {
            return OrderServiceExecutionEvent::UNKNOWN;
        }

        if (! $this->relationLoaded('serviceExecutionEvents')) {
            return OrderServiceExecutionEvent::UNKNOWN;
        }

        $latest = $this->getRelation('serviceExecutionEvents')->last()?->to_status;

        return in_array($latest, [
            OrderServiceExecutionEvent::NOT_STARTED,
            OrderServiceExecutionEvent::IN_PROGRESS,
            OrderServiceExecutionEvent::COMPLETED,
            OrderServiceExecutionEvent::CANCELLED,
        ], true) ? $latest : OrderServiceExecutionEvent::UNKNOWN;
    }
}
