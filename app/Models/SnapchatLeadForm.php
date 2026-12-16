<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SnapchatLeadForm extends Model
{
    protected $table = 'snapchat_lead_forms';

    protected $fillable = [
        'tenant_id',
        'snapchat_connection_id',
        'form_id',
        'ad_account_id',
        'name',
        'title',
        'description',
        'privacy_policy_url',
        'strategy_type',
        'form_fields',
        'crm_mapping',
        'rules',
        'is_active',
        'auto_sync',
        'submissions_count',
        'webhook_integration_id',
        'webhook_hmac_secret',
        'webhook_url',
        'webhook_registered_at',
        'last_synced_at',
    ];

    protected $hidden = ['webhook_hmac_secret'];

    protected $casts = [
        'form_fields' => 'array',
        'crm_mapping' => 'array',
        'rules' => 'array',
        'webhook_hmac_secret' => 'encrypted',
        'is_active' => 'boolean',
        'auto_sync' => 'boolean',
        'webhook_registered_at' => 'datetime',
        'last_synced_at' => 'datetime',
    ];

    public function connection(): BelongsTo
    {
        return $this->belongsTo(SnapchatConnection::class, 'snapchat_connection_id');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(SnapchatLeadSubmission::class);
    }
}
