<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SnapchatLeadSubmission extends Model
{
    protected $table = 'snapchat_lead_submissions';

    protected $fillable = [
        'tenant_id',
        'snapchat_lead_form_id',
        'lead_id',
        'form_id',
        'ad_account_id',
        'campaign_id',
        'campaign_name',
        'ad_squad_id',
        'ad_squad_name',
        'ad_id',
        'ad_name',
        'platform',
        'raw_payload',
        'mapped_data',
        'crm_contact_id',
        'sync_status',
        'error_message',
        'submitted_at',
        'synced_at',
    ];

    protected $casts = [
        'raw_payload' => 'array',
        'mapped_data' => 'array',
        'submitted_at' => 'datetime',
        'synced_at' => 'datetime',
    ];

    const STATUS_SYNCED = 'synced';
    const STATUS_DUPLICATE = 'duplicate';
    const STATUS_FAILED = 'failed';
    const STATUS_PENDING = 'pending';

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(SnapchatLeadForm::class, 'snapchat_lead_form_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'crm_contact_id');
    }
}
