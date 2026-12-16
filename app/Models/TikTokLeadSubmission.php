<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TikTokLeadSubmission extends Model
{
    protected $table = 'tiktok_lead_submissions';

    protected $fillable = [
        'tenant_id',
        'tiktok_lead_form_id',
        'advertiser_id',
        'page_id',
        'lead_id',
        'contact_id',
        'is_test',
        'payload',
        'status',
        'error_message',
        'processed_at',
    ];

    protected $casts = [
        'is_test' => 'boolean',
        'payload' => 'array',
        'processed_at' => 'datetime',
    ];

    public function form(): BelongsTo
    {
        return $this->belongsTo(TikTokLeadForm::class, 'tiktok_lead_form_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }
}
