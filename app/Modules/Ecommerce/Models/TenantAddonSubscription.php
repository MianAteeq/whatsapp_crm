<?php

namespace App\Modules\Ecommerce\Models;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantAddonSubscription extends Model
{
    protected $table = 'tenant_addon_subscriptions';

    protected $fillable = [
        'tenant_id',
        'addon_key',
        'status',
        'store_limit',
        'price',
        'currency',
        'billing_cycle',
        'settings',
        'activated_at',
        'expires_at',
    ];

    protected $casts = [
        'store_limit' => 'integer',
        'price' => 'decimal:2',
        'settings' => 'array',
        'activated_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public const ADDON_ECOMMERCE = 'ecommerce_integration';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_INACTIVE = 'inactive';
    public const STATUS_SUSPENDED = 'suspended';

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function isActive(): bool
    {
        if ($this->status !== self::STATUS_ACTIVE) {
            return false;
        }

        return $this->expires_at === null || $this->expires_at->isFuture();
    }
}
