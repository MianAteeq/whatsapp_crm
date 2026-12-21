<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TikTokBusinessConnection extends Model
{
    protected $table = 'tiktok_business_connections';

    protected $fillable = [
        'tenant_id',
        'connection_type',
        'account_id',
        'name',
        'username',
        'avatar_url',
        'access_token',
        'refresh_token',
        'expires_at',
        'advertiser_ids',
        'granted_scopes',
        'status',
        'metadata',
        'last_verified_at',
    ];

    protected $hidden = ['access_token', 'refresh_token'];

    protected $casts = [
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'expires_at' => 'datetime',
        'advertiser_ids' => 'array',
        'granted_scopes' => 'array',
        'metadata' => 'array',
        'last_verified_at' => 'datetime',
    ];

    public function leadForms(): HasMany
    {
        return $this->hasMany(TikTokLeadForm::class, 'tiktok_business_connection_id');
    }

    public function urlProperties(): HasMany
    {
        return $this->hasMany(TikTokBusinessUrlProperty::class, 'tiktok_business_connection_id');
    }
}
