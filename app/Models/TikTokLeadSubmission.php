<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TikTokLeadSubmission extends Model
{
    protected $table = 'tiktok_lead_submissions';

    protected $fillable = [
        'tenant_id',
        'platform',
        'tiktok_lead_form_id',
        'platform_account_id',
        'platform_user_id',
        'advertiser_id',
        'page_id',
        'lead_id',
        'platform_conversation_id',
        'social_conversation_id',
        'lead_source',
        'source_type',
        'campaign_id',
        'campaign_name',
        'ad_group_id',
        'ad_id',
        'ad_name',
        'form_name',
        'full_name',
        'email',
        'phone',
        'country',
        'state',
        'city',
        'postal_code',
        'message',
        'custom_fields',
        'contact_id',
        'is_test',
        'payload',
        'status',
        'lead_status',
        'assigned_user_id',
        'ai_score',
        'ai_analysis',
        'qualified_at',
        'error_message',
        'processed_at',
    ];

    protected $casts = [
        'is_test' => 'boolean',
        'custom_fields' => 'array',
        'payload' => 'array',
        'ai_score' => 'integer',
        'ai_analysis' => 'array',
        'qualified_at' => 'datetime',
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

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(SocialConversation::class, 'social_conversation_id');
    }
}
