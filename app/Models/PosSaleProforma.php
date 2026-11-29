<?php

namespace App\Models;

use App\Models\Builders\ImmutablePosBuilder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class PosSaleProforma extends Model
{
    protected $fillable = ['draft_id', 'cashier_user_id', 'reference', 'idempotency_key', 'draft_version', 'quote_hash', 'snapshot', 'issued_at', 'valid_until'];

    protected $casts = ['snapshot' => 'array', 'issued_at' => 'datetime', 'valid_until' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Una proforma POS emitida es inmutable.'));
        static::deleting(fn () => throw new LogicException('Las proformas POS se conservan como historial.'));
    }

    public function newEloquentBuilder($query): ImmutablePosBuilder
    {
        return new ImmutablePosBuilder($query);
    }

    public function draft()
    {
        return $this->belongsTo(PosSaleDraft::class, 'draft_id');
    }

    public function cashier()
    {
        return $this->belongsTo(User::class, 'cashier_user_id');
    }
}
