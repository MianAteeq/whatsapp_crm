<?php

namespace App\Modules\Ecommerce\Models;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EcommerceAbandonedCart extends Model
{
    protected $table = 'ecommerce_abandoned_carts';

    protected $fillable = [
        'tenant_id',
        'integration_id',
        'ecommerce_customer_id',
        'external_cart_id',
        'customer_email',
        'customer_phone',
        'cart_total',
        'currency',
        'recovery_url',
        'cart_status',
        'recovery_message_sent_at',
        'recovery_message_status',
        'abandoned_at',
        'recovered_at',
        'metadata',
    ];

    protected $casts = [
        'cart_total' => 'decimal:2',
        'recovery_message_sent_at' => 'datetime',
        'abandoned_at' => 'datetime',
        'recovered_at' => 'datetime',
        'metadata' => 'array',
    ];

    public const STATUS_ABANDONED = 'abandoned';
    public const STATUS_RECOVERED = 'recovered';
    public const STATUS_EXPIRED = 'expired';

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(EcommerceIntegration::class, 'integration_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(EcommerceCustomer::class, 'ecommerce_customer_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(EcommerceCartItem::class, 'abandoned_cart_id');
    }
}
