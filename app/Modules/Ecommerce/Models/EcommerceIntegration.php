<?php

namespace App\Modules\Ecommerce\Models;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class EcommerceIntegration extends Model
{
    use SoftDeletes;

    protected $table = 'ecommerce_integrations';

    protected $fillable = [
        'tenant_id',
        'provider',
        'store_id',
        'store_name',
        'store_domain',
        'access_token',
        'refresh_token',
        'authorization_token',
        'token_expires_at',
        'scopes',
        'api_version',
        'connection_status',
        'last_synced_at',
        'settings',
        'webhook_health',
        'webhook_username',
        'webhook_password',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
        'authorization_token',
        'webhook_password',
    ];

    protected $casts = [
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'authorization_token' => 'encrypted',
        'webhook_password' => 'encrypted',
        'token_expires_at' => 'datetime',
        'scopes' => 'array',
        'last_synced_at' => 'datetime',
        'settings' => 'array',
        'webhook_health' => 'array',
    ];

    public const STATUS_CONNECTED = 'connected';
    public const STATUS_DISCONNECTED = 'disconnected';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_SUSPENDED = 'suspended';

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function customers(): HasMany
    {
        return $this->hasMany(EcommerceCustomer::class, 'integration_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(EcommerceOrder::class, 'integration_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(EcommercePayment::class, 'integration_id');
    }

    public function abandonedCarts(): HasMany
    {
        return $this->hasMany(EcommerceAbandonedCart::class, 'integration_id');
    }

    public function syncLogs(): HasMany
    {
        return $this->hasMany(EcommerceSyncLog::class, 'integration_id');
    }

    public function webhookLogs(): HasMany
    {
        return $this->hasMany(EcommerceWebhookLog::class, 'integration_id');
    }
}
