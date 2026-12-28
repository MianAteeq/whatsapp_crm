<?php

namespace App\Modules\Ecommerce\Services;

use App\Models\Contact;
use App\Modules\Ecommerce\Models\EcommerceCustomer;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Models\EcommerceSyncLog;
use App\Services\Scraper\PhoneNormalizationService;
use App\Services\Workflow\WorkflowTriggerManager;
use Throwable;

class CustomerSyncService
{
    public function __construct(
        protected EcommerceProviderManager $providers,
        protected PhoneNormalizationService $phoneNormalizer
    ) {}

    public function syncAll(EcommerceIntegration $integration, string $syncType = 'manual', ?array $params = []): EcommerceSyncLog
    {
        $log = EcommerceSyncLog::create([
            'tenant_id' => $integration->tenant_id,
            'integration_id' => $integration->id,
            'entity_type' => 'customers',
            'sync_type' => $syncType,
            'status' => EcommerceSyncLog::STATUS_RUNNING,
            'started_at' => now(),
        ]);

        $processed = $created = $updated = $failed = 0;

        try {
            $driver = $this->providers->driver($integration->provider);
            $page = 1;

            do {
                $query = array_merge($params ?? [], ['page' => $page, 'per_page' => 50]);
                if ($syncType === 'incremental' && $integration->last_synced_at) {
                    $query['updated_after'] = $integration->last_synced_at->toIso8601String();
                }

                $response = $driver->getCustomers($integration, $query);
                $rows = $response['data'] ?? [];
                foreach ($rows as $raw) {
                    $processed++;
                    try {
                        $normalized = $driver->normalizeCustomer($raw);
                        if (empty($normalized['external_customer_id'])) {
                            $failed++;
                            continue;
                        }
                        [, $wasCreated] = $this->upsertNormalized($integration, $normalized);
                        $wasCreated ? $created++ : $updated++;
                    } catch (Throwable) {
                        $failed++;
                    }
                }

                $pagination = $response['pagination'] ?? [];
                $totalPages = (int) ($pagination['totalPages'] ?? $pagination['total_pages'] ?? 1);
                $page++;
            } while ($page <= $totalPages && !empty($rows));

            $log->update([
                'records_processed' => $processed,
                'records_created' => $created,
                'records_updated' => $updated,
                'records_failed' => $failed,
                'status' => EcommerceSyncLog::STATUS_COMPLETED,
                'completed_at' => now(),
            ]);
        } catch (Throwable $e) {
            $log->update([
                'records_processed' => $processed,
                'records_created' => $created,
                'records_updated' => $updated,
                'records_failed' => $failed,
                'status' => EcommerceSyncLog::STATUS_FAILED,
                'error_message' => $e->getMessage(),
                'completed_at' => now(),
            ]);
        }

        return $log;
    }

    /**
     * @return array{0: EcommerceCustomer, 1: bool}
     */
    public function upsertNormalized(EcommerceIntegration $integration, array $normalized): array
    {
        $existing = EcommerceCustomer::where('integration_id', $integration->id)
            ->where('external_customer_id', $normalized['external_customer_id'])
            ->first();

        $contact = $this->matchOrLinkCrmContact($integration, $normalized, $existing?->contact_id);

        $customer = EcommerceCustomer::updateOrCreate(
            [
                'integration_id' => $integration->id,
                'external_customer_id' => $normalized['external_customer_id'],
            ],
            [
                'tenant_id' => $integration->tenant_id,
                'contact_id' => $contact?->id ?? $existing?->contact_id,
                'name' => $normalized['name'] ?? $existing?->name,
                'email' => $normalized['email'] ?? $existing?->email,
                'phone' => $normalized['phone'] ?? $existing?->phone,
                'country' => $normalized['country'] ?? $existing?->country,
                'city' => $normalized['city'] ?? $existing?->city,
                'orders_count' => $normalized['orders_count'] ?? $existing?->orders_count ?? 0,
                'total_spent' => $normalized['total_spent'] ?? $existing?->total_spent ?? 0,
                'metadata' => $normalized['metadata'] ?? $existing?->metadata,
                'last_synced_at' => now(),
            ]
        );

        $wasCreated = !$existing;
        $event = $wasCreated ? 'ecommerce.customer.created' : 'ecommerce.customer.updated';
        $this->dispatchEvent($event, $integration, $customer, $contact);

        return [$customer, $wasCreated];
    }

    protected function matchOrLinkCrmContact(EcommerceIntegration $integration, array $normalized, ?int $existingContactId): ?Contact
    {
        $tenantId = (int) $integration->tenant_id;

        if ($existingContactId) {
            $existingContact = Contact::where('tenant_id', $tenantId)->find($existingContactId);
            if ($existingContact) {
                return $existingContact;
            }
        }

        $email = !empty($normalized['email']) ? strtolower(trim((string) $normalized['email'])) : null;
        $rawPhone = !empty($normalized['phone']) ? trim((string) $normalized['phone']) : null;
        $normalizedPhone = $rawPhone ? ($this->phoneNormalizer->normalizeE164($rawPhone) ?: preg_replace('/\D+/', '', $rawPhone)) : null;

        if ($normalizedPhone) {
            $byPhone = Contact::where('tenant_id', $tenantId)
                ->where(function ($q) use ($normalizedPhone, $rawPhone) {
                    $q->where('phone_normalized', $normalizedPhone)
                      ->orWhere('phone', $rawPhone);
                })
                ->first();
            if ($byPhone) {
                return $byPhone;
            }
        }

        if ($email) {
            $byEmail = Contact::where('tenant_id', $tenantId)
                ->where(function ($q) use ($email) {
                    $q->where('email_normalized', $email)
                      ->orWhere('email', $email);
                })
                ->first();
            if ($byEmail) {
                return $byEmail;
            }
        }

        // Contacts table requires a valid phone number
        if (!$normalizedPhone || strlen(preg_replace('/\D+/', '', $normalizedPhone)) < 7) {
            return null;
        }

        return Contact::create([
            'tenant_id' => $tenantId,
            'name' => $normalized['name'] ?: ('Salla Customer ' . substr($normalizedPhone, -4)),
            'email' => $email,
            'email_normalized' => $email,
            'phone' => $rawPhone ?: $normalizedPhone,
            'phone_normalized' => $normalizedPhone,
            'contact_type' => 'Customer',
            'status' => 'active',
            'source' => ucfirst($integration->provider) . ': ' . ($integration->store_name ?: $integration->store_id),
            'source_details' => [
                'provider' => $integration->provider,
                'integration_id' => $integration->id,
                'external_customer_id' => $normalized['external_customer_id'],
            ],
        ]);
    }

    protected function dispatchEvent(string $event, EcommerceIntegration $integration, EcommerceCustomer $customer, ?Contact $contact): void
    {
        try {
            WorkflowTriggerManager::dispatchEvent($event, $integration->tenant_id, [
                'contact' => $contact,
                'integration' => $integration,
                'ecommerce_customer' => $customer,
                'customer_type' => $customer->orders_count > 1 ? 'returning' : 'new',
            ]);
        } catch (Throwable) {
            // Do not fail sync if workflow dispatch errors
        }
    }
}
