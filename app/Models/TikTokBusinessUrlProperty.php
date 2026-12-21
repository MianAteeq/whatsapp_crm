<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TikTokBusinessUrlProperty extends Model
{
    protected $table = 'tiktok_business_url_properties';

    protected $fillable = [
        'tenant_id',
        'tiktok_business_connection_id',
        'business_id',
        'host',
        'property_type',
        'property_id',
        'signature',
        'status',
        'last_error',
        'last_request_id',
        'verified_at',
        'last_checked_at',
    ];

    protected $casts = [
        'property_type' => 'integer',
        'signature' => 'encrypted',
        'verified_at' => 'datetime',
        'last_checked_at' => 'datetime',
    ];

    public function connection(): BelongsTo
    {
        return $this->belongsTo(TikTokBusinessConnection::class, 'tiktok_business_connection_id');
    }
}
