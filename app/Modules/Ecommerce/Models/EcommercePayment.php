<?php

namespace App\Modules\Ecommerce\Models;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EcommercePayment extends Model
{
    protected $table = 'ecommerce_payments';

    protected $fillable = [
        'tenant_id',
        'integration_id',
        'order_id',
        'external_payment_id',
        'payment_method',
        'payment_status',
        'transaction_amount',
        'currency',
        'transaction_date',
        'metadata',
    ];

    protected $casts = [
        'transaction_amount' => 'decimal:2',
        'transaction_date' => 'datetime',
        'metadata' => 'array',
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

    public function order(): BelongsTo
    {
        return $this->belongsTo(EcommerceOrder::class, 'order_id');
    }
}
