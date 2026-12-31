<?php

namespace App\Modules\InteractiveMenus\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class InteractiveMenu extends Model
{
    use SoftDeletes;

    protected $table = 'interactive_menus';

    public const TYPE_LIST = 'list';
    public const TYPE_BUTTONS = 'buttons';
    public const TYPE_TEXT = 'text';

    public const STATUS_DRAFT = 'draft';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_INACTIVE = 'inactive';

    protected $fillable = [
        'tenant_id',
        'category_id',
        'name',
        'description',
        'menu_type',
        'welcome_message',
        'header_text',
        'body_text',
        'footer_text',
        'button_label',
        'trigger_keywords',
        'is_default',
        'status',
        'settings',
    ];

    protected $casts = [
        'trigger_keywords' => 'array',
        'is_default' => 'boolean',
        'settings' => 'array',
    ];

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(InteractiveMenuCategory::class, 'category_id');
    }

    public function sections(): HasMany
    {
        return $this->hasMany(InteractiveMenuSection::class, 'menu_id')->orderBy('sort_order');
    }

    public function options(): HasMany
    {
        return $this->hasMany(InteractiveMenuOption::class, 'menu_id')->orderBy('sort_order');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(InteractiveMenuLog::class, 'menu_id');
    }
}
