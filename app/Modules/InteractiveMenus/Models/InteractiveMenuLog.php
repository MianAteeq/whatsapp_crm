<?php

namespace App\Modules\InteractiveMenus\Models;

use App\Models\Contact;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InteractiveMenuLog extends Model
{
    protected $table = 'interactive_menu_logs';

    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'tenant_id',
        'menu_id',
        'contact_id',
        'conversation_id',
        'session_id',
        'selected_option_id',
        'action_type',
        'incoming_message_id',
        'outgoing_message_id',
        'execution_status',
        'error_message',
        'metadata',
    ];

    protected $casts = [
        'metadata' => 'array',
    ];

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function menu(): BelongsTo
    {
        return $this->belongsTo(InteractiveMenu::class, 'menu_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }
}
