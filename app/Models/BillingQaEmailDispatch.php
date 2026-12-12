<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BillingQaEmailDispatch extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['document_version' => 'integer', 'resend_of_id' => 'integer', 'queued_at' => 'datetime', 'started_at' => 'datetime', 'completed_at' => 'datetime', 'uncertain_at' => 'datetime'];

    public function events()
    {
        return $this->hasMany(BillingQaEmailEvent::class, 'billing_qa_email_dispatch_id')->orderBy('id');
    }

    public function document()
    {
        return $this->belongsTo(ElectronicDocument::class, 'electronic_document_id');
    }

    public function resendOf()
    {
        return $this->belongsTo(self::class, 'resend_of_id');
    }
}
