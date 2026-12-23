<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TikTokLeadSyncLog extends Model
{
    protected $table = 'tiktok_lead_sync_logs';

    protected $fillable = [
        'tenant_id',
        'tiktok_business_connection_id',
        'sync_type',
        'source_type',
        'status',
        'fetched_count',
        'created_count',
        'duplicate_count',
        'error_message',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'fetched_count' => 'integer',
        'created_count' => 'integer',
        'duplicate_count' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function connection(): BelongsTo
    {
        return $this->belongsTo(TikTokBusinessConnection::class, 'tiktok_business_connection_id');
    }
}
