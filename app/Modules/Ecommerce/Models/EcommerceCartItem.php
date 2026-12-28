<?php

namespace App\Modules\Ecommerce\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EcommerceCartItem extends Model
{
    protected $table = 'ecommerce_cart_items';

    protected $fillable = [
        'abandoned_cart_id',
        'external_product_id',
        'product_name',
        'sku',
        'quantity',
        'unit_price',
        'metadata',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_price' => 'decimal:2',
        'metadata' => 'array',
    ];

    public function cart(): BelongsTo
    {
        return $this->belongsTo(EcommerceAbandonedCart::class, 'abandoned_cart_id');
    }
}
