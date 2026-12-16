<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TikTokConnection extends Model
{
    protected $table = 'tiktok_connections';

    protected $fillable = ['tenant_id', 'account_id', 'name', 'access_token', 'refresh_token', 'expires_at', 'status', 'granted_scopes', 'posting_app'];

    protected $hidden = ['access_token', 'refresh_token', 'posting_app'];

    protected $casts = [
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'expires_at' => 'datetime',
        'granted_scopes' => 'array',
    ];
}
