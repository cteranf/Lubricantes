<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class ServiceSpotAssessment extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'operation_snapshot' => 'array',
        'created_at' => 'immutable_datetime',
    ];

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Las evaluaciones SPOT son append-only. Registra una nueva versión.');
        });
        static::deleting(static function (): never {
            throw new LogicException('Las evaluaciones SPOT son append-only.');
        });
    }

    public function document()
    {
        return $this->belongsTo(ElectronicDocument::class, 'electronic_document_id');
    }

    public function orderItem()
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
