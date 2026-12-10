<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessTaxProfileVersion extends Model
{
    public const REGIMES = ['nrus', 'rer', 'rmt', 'general'];

    public const ACTIONS = ['declared', 'withdrawn'];

    public const REASONS = ['initial_declaration', 'regime_change', 'correction', 'withdrawal'];

    protected $fillable = [
        'version',
        'action',
        'regime_code',
        'effective_from',
        'reason_code',
        'profile_context',
        'profile_context_label',
        'idempotency_key',
        'request_hash',
        'actor_id',
        'recorded_at',
    ];

    protected $casts = [
        'version' => 'integer',
        'effective_from' => 'date:Y-m-d',
        'recorded_at' => 'immutable_datetime',
    ];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
