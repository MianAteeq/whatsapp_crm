<?php

namespace App\Modules\Ecommerce\Models;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EcommerceSyncLog extends Model
{
    protected $table = 'ecommerce_sync_logs';

    protected $fillable = [
        'tenant_id',
        'integration_id',
        'entity_type',
        'sync_type',
        'records_processed',
        'records_created',
        'records_updated',
        'records_failed',
        'status',
        'error_message',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'records_processed' => 'integer',
        'records_created' => 'integer',
        'records_updated' => 'integer',
        'records_failed' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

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
}
