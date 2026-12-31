<?php

namespace App\Modules\InteractiveMenus\Models;

use App\Models\Contact;
use App\Models\Conversation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InteractiveMenuSession extends Model
{
    protected $table = 'interactive_menu_sessions';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_HANDED_OVER = 'handed_over';
    public const STATUS_EXPIRED = 'expired';

    protected $fillable = [
        'tenant_id',
        'menu_id',
        'contact_id',
        'conversation_id',
        'current_menu_id',
        'current_state',
        'status',
        'context',
        'last_interaction_at',
    ];

    protected $casts = [
        'context' => 'array',
        'last_interaction_at' => 'datetime',
    ];

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function menu(): BelongsTo
    {
        return $this->belongsTo(InteractiveMenu::class, 'menu_id');
    }

    public function currentMenu(): BelongsTo
    {
        return $this->belongsTo(InteractiveMenu::class, 'current_menu_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }
}
