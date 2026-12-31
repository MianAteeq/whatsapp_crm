<?php

namespace App\Modules\InteractiveMenus\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InteractiveMenuCategory extends Model
{
    protected $table = 'interactive_menu_categories';

    protected $fillable = [
        'tenant_id',
        'name',
        'description',
        'sort_order',
    ];

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function menus(): HasMany
    {
        return $this->hasMany(InteractiveMenu::class, 'category_id');
    }
}
