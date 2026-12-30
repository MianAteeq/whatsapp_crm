<?php

namespace App\Modules\Ecommerce\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EcommerceFulfillment extends Model
{
    protected $table = 'ecommerce_fulfillments';

    protected $fillable = [
        'tenant_id',
        'integration_id',
        'order_id',
        'external_fulfillment_id',
        'external_order_id',
        'status',
        'tracking_number',
        'tracking_url',
        'shipping_company',
        'fulfilled_at',
        'metadata',
    ];

    protected $casts = [
        'fulfilled_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(EcommerceIntegration::class, 'integration_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(EcommerceOrder::class, 'order_id');
    }
}
