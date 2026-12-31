<?php

namespace App\Modules\InteractiveMenus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InteractiveMenuSection extends Model
{
    protected $table = 'interactive_menu_sections';

    protected $fillable = [
        'menu_id',
        'title',
        'sort_order',
    ];

    public function menu(): BelongsTo
    {
        return $this->belongsTo(InteractiveMenu::class, 'menu_id');
    }

    public function options(): HasMany
    {
        return $this->hasMany(InteractiveMenuOption::class, 'section_id')->orderBy('sort_order');
    }
}
