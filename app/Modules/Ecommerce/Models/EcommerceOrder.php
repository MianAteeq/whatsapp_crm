<?php

namespace App\Modules\Ecommerce\Models;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class EcommerceOrder extends Model
{
    use SoftDeletes;

    protected $table = 'ecommerce_orders';

    protected $fillable = [
        'tenant_id',
        'integration_id',
        'ecommerce_customer_id',
        'external_order_id',
        'order_number',
        'order_status',
        'payment_status',
        'fulfillment_status',
        'subtotal',
        'discount',
        'shipping_amount',
        'tax_amount',
        'total_amount',
        'currency',
        'order_date',
        'metadata',
        'last_synced_at',
    ];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'discount' => 'decimal:2',
        'shipping_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'order_date' => 'datetime',
        'metadata' => 'array',
        'last_synced_at' => 'datetime',
    ];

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
        return $this->hasMany(EcommerceOrderItem::class, 'order_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(EcommercePayment::class, 'order_id');
    }
}
