<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SnapchatConnection extends Model
{
    protected $fillable = ['tenant_id', 'account_id', 'name', 'access_token', 'refresh_token', 'expires_at', 'status'];

    protected $hidden = ['access_token', 'refresh_token'];

    protected $casts = [
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'expires_at' => 'datetime',
    ];
}
