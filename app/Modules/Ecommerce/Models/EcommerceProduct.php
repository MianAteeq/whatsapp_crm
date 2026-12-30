<?php

namespace App\Modules\Ecommerce\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class EcommerceProduct extends Model
{
    use SoftDeletes;

    protected $table = 'ecommerce_products';

    protected $fillable = [
        'tenant_id',
        'integration_id',
        'external_product_id',
        'title',
        'description',
        'status',
        'handle',
        'image_url',
        'variants',
        'min_price',
        'currency',
        'total_inventory',
        'metadata',
        'product_created_at',
        'product_updated_at',
        'last_synced_at',
    ];

    protected $casts = [
        'variants' => 'array',
        'min_price' => 'decimal:2',
        'total_inventory' => 'integer',
        'metadata' => 'array',
        'product_created_at' => 'datetime',
        'product_updated_at' => 'datetime',
        'last_synced_at' => 'datetime',
    ];

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(EcommerceIntegration::class, 'integration_id');
    }
}
