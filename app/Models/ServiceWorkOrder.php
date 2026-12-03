<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class ServiceWorkOrder extends Model
{
    protected $fillable = ['order_id', 'branch_id', 'assigned_to', 'vehicle_plate', 'vehicle_make', 'vehicle_model', 'odometer_km', 'internal_notes', 'created_by'];

    protected $casts = ['odometer_km' => 'integer'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Las órdenes de trabajo no se eliminan.'));
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function technician()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function audits()
    {
        return $this->hasMany(ServiceWorkOrderAudit::class)->orderBy('id');
    }
}
