<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class CatalogService extends Model
{
    protected $table = 'services';

    protected $fillable = [
        'code',
        'normalized_code',
        'name',
        'description',
        'price',
        'currency',
        'estimated_duration_minutes',
        'tax_affectation',
        'unit_code',
        'quantity_nature',
        'is_active',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'estimated_duration_minutes' => 'integer',
        'is_active' => 'boolean',
    ];

    public static function normalizeCode(string $code): string
    {
        return Str::upper(trim($code));
    }
}
