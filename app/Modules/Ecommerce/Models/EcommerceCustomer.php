<?php

namespace App\Modules\Ecommerce\Models;

use App\Models\Contact;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class EcommerceCustomer extends Model
{
    use SoftDeletes;

    protected $table = 'ecommerce_customers';

    protected $fillable = [
        'tenant_id',
        'integration_id',
        'contact_id',
        'external_customer_id',
        'name',
        'email',
        'phone',
        'country',
        'city',
        'orders_count',
        'total_spent',
        'metadata',
        'last_synced_at',
    ];

    protected $casts = [
        'orders_count' => 'integer',
        'total_spent' => 'decimal:2',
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

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(EcommerceOrder::class, 'ecommerce_customer_id');
    }
}
