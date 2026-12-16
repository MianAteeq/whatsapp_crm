<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TikTokPost extends Model
{
    protected $table = 'tiktok_posts';

    protected $fillable = [
        'tenant_id', 'connection_id', 'request_id', 'workflow', 'status',
        'video_path', 'video_size', 'settings', 'publish_id', 'message',
    ];

    protected $hidden = ['video_path', 'settings', 'publish_id'];

    protected $casts = ['settings' => 'array', 'video_size' => 'integer'];
}
