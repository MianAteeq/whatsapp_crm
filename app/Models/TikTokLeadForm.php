<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TikTokLeadForm extends Model
{
    protected $table = 'tiktok_lead_forms';

    protected $fillable = [
        'tenant_id',
        'tiktok_business_connection_id',
        'advertiser_id',
        'library_id',
        'region',
        'page_id',
        'name',
        'status',
        'fields',
        'last_synced_at',
    ];

    protected $casts = [
        'fields' => 'array',
        'last_synced_at' => 'datetime',
    ];

    public function connection(): BelongsTo
    {
        return $this->belongsTo(TikTokBusinessConnection::class, 'tiktok_business_connection_id');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(TikTokLeadSubmission::class, 'tiktok_lead_form_id');
    }
}
