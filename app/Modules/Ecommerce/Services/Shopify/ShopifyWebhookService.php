<?php

namespace App\Modules\Ecommerce\Services\Shopify;

use App\Modules\Ecommerce\Models\EcommerceIntegration;
use Throwable;

class ShopifyWebhookService
{
    public const DEFAULT_TOPICS = [
        'CUSTOMERS_CREATE',
        'CUSTOMERS_UPDATE',
        'CUSTOMERS_DELETE',
        'ORDERS_CREATE',
        'ORDERS_UPDATED',
        'ORDERS_CANCELLED',
        'ORDERS_PAID',
        'REFUNDS_CREATE',
        'PRODUCTS_CREATE',
        'PRODUCTS_UPDATE',
        'PRODUCTS_DELETE',
        'FULFILLMENTS_CREATE',
        'FULFILLMENTS_UPDATE',
        'APP_UNINSTALLED',
        'APP_SCOPES_UPDATE',
    ];

    public function __construct(protected ShopifyApiClient $client) {}

    public function verifyHmac(string $rawBody, array $headers): bool
    {
        $normalized = [];
        foreach ($headers as $k => $v) {
            $normalized[strtolower((string) $k)] = is_array($v) ? ($v[0] ?? '') : (string) $v;
        }

        $hmac = $normalized['x-shopify-hmac-sha256'] ?? '';
        $secret = (string) (config('services.shopify.webhook_secret') ?: config('services.shopify.client_secret'));
        if ($hmac === '' || $secret === '') {
            return false;
        }

        $computed = base64_encode(hash_hmac('sha256', $rawBody, $secret, true));
        return hash_equals($computed, $hmac);
    }

    public function registerStoreWebhooks(EcommerceIntegration $integration, string $webhookUrl, array $topics = []): array
    {
        $targetTopics = $topics ?: self::DEFAULT_TOPICS;
        $results = [];

        foreach ($targetTopics as $topic) {
            $enumTopic = strtoupper(str_replace(['/', '.'], '_', (string) $topic));
            try {
                $data = $this->client->graphql($integration, <<<'GRAPHQL'
                    mutation webhookSubscriptionCreate($topic: WebhookSubscriptionTopic!, $webhookSubscription: WebhookSubscriptionInput!) {
                        webhookSubscriptionCreate(topic: $topic, webhookSubscription: $webhookSubscription) {
                            webhookSubscription {
                                id
                                topic
                            }
                            userErrors {
                                field
                                message
                            }
                        }
                    }
                GRAPHQL, [
                    'topic' => $enumTopic,
                    'webhookSubscription' => [
                        'callbackUrl' => $webhookUrl,
                        'format' => 'JSON',
                    ],
                ]);
                $results[] = [
                    'topic' => $enumTopic,
                    'result' => $data['webhookSubscriptionCreate'] ?? [],
                ];
            } catch (Throwable $e) {
                $results[] = [
                    'topic' => $enumTopic,
                    'error' => $e->getMessage(),
                ];
            }
        }

        $integration->update([
            'webhook_health' => [
                'last_checked_at' => now()->toIso8601String(),
                'registered_count' => count(array_filter($results, fn ($r) => empty($r['error']))),
                'total_attempted' => count($results),
            ],
        ]);

        return $results;
    }

    public function listWebhooks(EcommerceIntegration $integration): array
    {
        $data = $this->client->graphql($integration, <<<'GRAPHQL'
            query {
                webhookSubscriptions(first: 50) {
                    nodes {
                        id
                        topic
                        format
                        endpoint {
                            __typename
                            ... on WebhookHttpEndpoint {
                                callbackUrl
                            }
                        }
                    }
                }
            }
        GRAPHQL);

        return $data['webhookSubscriptions']['nodes'] ?? [];
    }

    public function deleteWebhooks(EcommerceIntegration $integration, array $webhookIds = []): bool
    {
        $ids = $webhookIds;
        if (empty($ids)) {
            $existing = $this->listWebhooks($integration);
            $ids = array_values(array_filter(array_map(fn ($w) => $w['id'] ?? null, $existing)));
        }

        foreach ($ids as $gid) {
            try {
                $this->client->graphql($integration, <<<'GRAPHQL'
                    mutation webhookSubscriptionDelete($id: ID!) {
                        webhookSubscriptionDelete(id: $id) {
                            deletedWebhookSubscriptionId
                            userErrors { field message }
                        }
                    }
                GRAPHQL, ['id' => $gid]);
            } catch (Throwable) {
                // Best effort during uninstall/disconnect
            }
        }

        return true;
    }
}
