<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessTaxProfileControl extends Model
{
    public const SINGLETON_KEY = 'primary';

    protected $table = 'business_tax_profile_controls';

    protected $primaryKey = 'singleton_key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['*'];

    protected $casts = [
        'current_version' => 'integer',
    ];
}
