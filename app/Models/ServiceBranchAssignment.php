<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class ServiceBranchAssignment extends Model
{
    protected $fillable = ['branch_id', 'user_id', 'assigned_by', 'is_active', 'assigned_at', 'revoked_at'];

    protected $casts = ['is_active' => 'boolean', 'assigned_at' => 'datetime', 'revoked_at' => 'datetime'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Las autorizaciones de taller se conservan como historial.'));
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function events()
    {
        return $this->hasMany(ServiceBranchAssignmentEvent::class, 'assignment_id')->orderBy('id');
    }
}
