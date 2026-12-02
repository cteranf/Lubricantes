<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class OrderServiceExecutionEvent extends Model
{
    public const NOT_STARTED = 'not_started';

    public const IN_PROGRESS = 'in_progress';

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    public const UNKNOWN = 'unknown';

    public $timestamps = false;

    protected $fillable = ['order_item_id', 'from_status', 'to_status', 'event_type', 'actor_id', 'observation', 'idempotency_key', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El historial de ejecución de servicios es inmutable.'));
        static::deleting(fn () => throw new LogicException('El historial de ejecución de servicios no se puede eliminar.'));
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
