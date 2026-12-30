<?php

namespace App\Modules\Ecommerce\Services\Zid;

use App\Modules\Ecommerce\Models\EcommerceIntegration;
use Illuminate\Support\Str;

class ZidWebhookService
{
    public const DEFAULT_EVENTS = [
        'order.create',
        'order.status.update',
        'order.payment_status.update',
        'order.refund.create',
        'customer.create',
        'customer.update',
        'customer.merchant.update',
        'abandoned_cart.created',
        'abandoned_cart.completed',
        'product.create',
        'product.update',
        'product.delete',
        'product.publish',
        'payment.failed',
    ];

    public function __construct(protected ZidApiClient $client) {}

    public function registerStoreWebhooks(EcommerceIntegration $integration, string $webhookUrl, array $events = []): array
    {
        $username = $integration->webhook_username ?: ('throb_zid_' . $integration->id . '_' . Str::lower(Str::random(6)));
        $password = $integration->webhook_password ?: Str::random(32);

        $integration->update([
            'webhook_username' => $username,
            'webhook_password' => $password,
        ]);

        $targetEvents = $events ?: self::DEFAULT_EVENTS;
        $registered = [];

        foreach ($targetEvents as $event) {
            try {
                $registered[] = $this->client->request($integration, 'POST', '/v1/managers/webhooks', [
                    'event' => $event,
                    'target_url' => $webhookUrl,
                    'original_url' => $webhookUrl,
                    'subscriber' => 'ThrobTech CRM',
                    'username' => $username,
                    'password' => $password,
                ]);
            } catch (\Throwable $e) {
                $registered[] = ['event' => $event, 'error' => $e->getMessage()];
            }
        }

        return $registered;
    }

    public function listWebhooks(EcommerceIntegration $integration): array
    {
        return $this->client->request($integration, 'GET', '/v1/managers/webhooks');
    }

    public function deleteWebhooks(EcommerceIntegration $integration, array $webhookIds = []): bool
    {
        foreach ($webhookIds as $id) {
            try {
                $this->client->request($integration, 'DELETE', "/v1/managers/webhooks/{$id}");
            } catch (\Throwable) {
                // Best effort
            }
        }

        return true;
    }

    public function listBrokenWebhooks(EcommerceIntegration $integration): array
    {
        return $this->client->request($integration, 'GET', '/v1/managers/webhooks/broken');
    }

    public function recoverBrokenWebhooks(EcommerceIntegration $integration): array
    {
        return $this->client->request($integration, 'POST', '/v1/managers/webhooks/recover');
    }

    public function verifyBasicAuth(EcommerceIntegration $integration, ?string $authHeader): bool
    {
        if (!$authHeader || !str_starts_with($authHeader, 'Basic ')) {
            return false;
        }

        $decoded = base64_decode(substr($authHeader, 6), true);
        if ($decoded === false || !str_contains($decoded, ':')) {
            return false;
        }

        [$user, $pass] = explode(':', $decoded, 2);
        $expectedUser = (string) $integration->webhook_username;
        $expectedPass = (string) $integration->webhook_password;

        if ($expectedUser === '' || $expectedPass === '') {
            return false;
        }

        return hash_equals($expectedUser, $user) && hash_equals($expectedPass, $pass);
    }
}
