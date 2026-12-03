<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class ServiceBranchAssignmentEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['assignment_id', 'actor_id', 'event', 'reason', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El historial de autorizaciones de taller es inmutable.'));
        static::deleting(fn () => throw new LogicException('El historial de autorizaciones de taller no se puede eliminar.'));
    }

    public function assignment()
    {
        return $this->belongsTo(ServiceBranchAssignment::class, 'assignment_id');
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
