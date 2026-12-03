<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class ServiceWorkOrderAudit extends Model
{
    public $timestamps = false;

    protected $fillable = ['service_work_order_id', 'actor_id', 'event', 'reason', 'before_values', 'after_values', 'created_at'];

    protected $casts = ['before_values' => 'array', 'after_values' => 'array', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('La auditoría de órdenes de trabajo es inmutable.'));
        static::deleting(fn () => throw new LogicException('La auditoría de órdenes de trabajo no se puede eliminar.'));
    }

    public function workOrder()
    {
        return $this->belongsTo(ServiceWorkOrder::class, 'service_work_order_id');
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
