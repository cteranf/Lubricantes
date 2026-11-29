<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class PosSaleDraft extends Model
{
    public const DRAFT = 'draft';

    public const CONFIRMED = 'confirmed';

    public const CANCELED = 'canceled';

    protected $fillable = [
        'session_id', 'cashier_user_id', 'version', 'status', 'creation_idempotency_key',
        'creation_request_hash', 'draft_payload_hash', 'items_snapshot', 'buyer_snapshot', 'receipt_request',
        'quote_snapshot', 'quote_hash', 'confirmed_order_id', 'confirmation_idempotency_key',
        'confirmation_request_hash', 'confirmed_at', 'canceled_at',
    ];

    protected $casts = [
        'items_snapshot' => 'array', 'buyer_snapshot' => 'array', 'receipt_request' => 'array',
        'quote_snapshot' => 'array', 'confirmed_at' => 'datetime', 'canceled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Los borradores POS y sus resultados se conservan como historial.'));
    }

    public function session()
    {
        return $this->belongsTo(PosCashSession::class, 'session_id');
    }

    public function cashier()
    {
        return $this->belongsTo(User::class, 'cashier_user_id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class, 'confirmed_order_id');
    }

    public function proformas()
    {
        return $this->hasMany(PosSaleProforma::class, 'draft_id');
    }
}
