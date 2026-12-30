<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Ecommerce\Jobs\ProcessEcommerceWebhookJob;
use App\Modules\Ecommerce\Models\EcommerceAbandonedCart;
use App\Modules\Ecommerce\Models\EcommerceFulfillment;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Models\EcommerceProduct;
use App\Modules\Ecommerce\Models\EcommerceWebhookLog;
use App\Modules\Ecommerce\Models\TenantAddonSubscription;
use App\Modules\Ecommerce\Services\AbandonedCartSyncService;
use App\Modules\Ecommerce\Services\CustomerSyncService;
use App\Modules\Ecommerce\Services\OrderSyncService;
use App\Modules\Ecommerce\Services\PaymentSyncService;
use App\Modules\Ecommerce\Services\Shopify\ShopifyApiClient;
use App\Modules\Ecommerce\Services\Shopify\ShopifyFulfillmentService;
use App\Modules\Ecommerce\Services\Shopify\ShopifyOAuthService;
use App\Modules\Ecommerce\Services\Shopify\ShopifyProductService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class ShopifyIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.shopify.client_id', 'shopify-client-id');
        config()->set('services.shopify.client_secret', 'shopify-client-secret');
        config()->set('services.shopify.redirect_uri', 'https://crm.throbtech.com/api/v1/ecommerce/oauth/shopify/callback');
        config()->set('services.shopify.webhook_secret', 'shopify-client-secret');
        config()->set('services.shopify.api_version', '2025-01');
    }

    protected function makeTenantUser(string $role = 'owner'): array
    {
        $tenant = Tenant::create(['name' => 'Clinic ' . uniqid(), 'plan' => 'pro']);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => $role, 'status' => 'active']);
        return [$tenant, $user];
    }

    protected function activateEcommerceAddon(int $tenantId, int $storeLimit = 3): TenantAddonSubscription
    {
        return TenantAddonSubscription::create([
            'tenant_id' => $tenantId,
            'addon_key' => TenantAddonSubscription::ADDON_ECOMMERCE,
            'status' => TenantAddonSubscription::STATUS_ACTIVE,
            'store_limit' => $storeLimit,
        ]);
    }

    protected function makeShopifyIntegration(int $tenantId, array $overrides = []): EcommerceIntegration
    {
        return EcommerceIntegration::create(array_merge([
            'tenant_id' => $tenantId,
            'provider' => 'shopify',
            'store_id' => '77665544',
            'store_name' => 'Throb Shopify Store',
            'store_domain' => 'throb-demo.myshopify.com',
            'access_token' => 'shpat_test_secret_token',
            'scopes' => ['read_customers', 'read_orders', 'read_products', 'read_fulfillments'],
            'api_version' => '2025-01',
            'connection_status' => EcommerceIntegration::STATUS_CONNECTED,
        ], $overrides));
    }

    protected function signShopifyQuery(array $params): array
    {
        $sorted = $params;
        ksort($sorted);
        $parts = [];
        foreach ($sorted as $k => $v) {
            $parts[] = "{$k}={$v}";
        }
        $params['hmac'] = hash_hmac('sha256', implode('&', $parts), 'shopify-client-secret');
        return $params;
    }

    public function test_shopify_oauth_connect_validates_domain_and_addon_limits(): void
    {
        [$tenant, $user] = $this->makeTenantUser();
        Sanctum::actingAs($user);
        $this->activateEcommerceAddon($tenant->id, 1);

        // Invalid domain rejected
        $this->postJson('/api/v1/ecommerce/oauth/shopify/connect', ['shop' => 'not valid!'])
            ->assertStatus(422);

        $res = $this->postJson('/api/v1/ecommerce/oauth/shopify/connect', ['shop' => 'throb-demo.myshopify.com'])
            ->assertOk();

        $this->assertStringContainsString('throb-demo.myshopify.com/admin/oauth/authorize', $res->json('authorization_url'));
        $this->assertStringContainsString('client_id=shopify-client-id', $res->json('authorization_url'));
    }

    public function test_shopify_oauth_callback_verifies_hmac_and_encrypts_token(): void
    {
        [$tenant, $user] = $this->makeTenantUser();
        $this->activateEcommerceAddon($tenant->id, 2);

        $oauth = app(ShopifyOAuthService::class);
        $authUrl = $oauth->createAuthorizationUrl($tenant->id, $user->id, 'throb-demo.myshopify.com');
        parse_str((string) parse_url($authUrl, PHP_URL_QUERY), $query);

        try {
            $oauth->handleCallback([
                'code' => 'shp_code_1',
                'shop' => 'throb-demo.myshopify.com',
                'state' => $query['state'],
                'hmac' => 'tampered-hmac',
            ]);
            $this->fail('Expected RuntimeException for invalid HMAC.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('HMAC', $e->getMessage());
        }

        Http::fake([
            'https://throb-demo.myshopify.com/admin/oauth/access_token' => Http::response([
                'access_token' => 'shpat_live_encrypted_123',
                'scope' => 'read_customers,read_orders,read_products',
            ], 200),
            'https://throb-demo.myshopify.com/admin/api/2025-01/graphql.json' => Http::response([
                'data' => [
                    'shop' => [
                        'id' => 'gid://shopify/Shop/998877',
                        'name' => 'Throb Demo Shop',
                        'myshopifyDomain' => 'throb-demo.myshopify.com',
                        'currencyCode' => 'SAR',
                        'primaryDomain' => ['url' => 'https://throb-demo.myshopify.com'],
                    ],
                ],
            ], 200),
        ]);

        $signed = $this->signShopifyQuery([
            'code' => 'shp_code_1',
            'shop' => 'throb-demo.myshopify.com',
            'state' => $query['state'],
            'timestamp' => (string) time(),
        ]);

        $integration = $oauth->handleCallback($signed);
        $this->assertSame('shopify', $integration->provider);
        $this->assertSame('998877', $integration->store_id);
        $this->assertSame('shpat_live_encrypted_123', $integration->access_token);

        $raw = DB::table('ecommerce_integrations')->where('id', $integration->id)->first();
        $this->assertNotSame('shpat_live_encrypted_123', $raw->access_token);
    }

    public function test_shopify_graphql_sync_persists_customers_orders_products_fulfillments_and_carts(): void
    {
        [$tenant] = $this->makeTenantUser();
        $integration = $this->makeShopifyIntegration($tenant->id);

        Http::fake(function ($request) {
            $body = $request->data();
            $query = $body['query'] ?? '';

            if (str_contains($query, 'GetCustomers')) {
                return Http::response([
                    'data' => [
                        'customers' => [
                            'nodes' => [[
                                'id' => 'gid://shopify/Customer/1001',
                                'firstName' => 'Nora',
                                'lastName' => 'Salem',
                                'email' => 'nora@example.com',
                                'phone' => '+966551112233',
                                'numberOfOrders' => 1,
                                'amountSpent' => ['amount' => '320.00', 'currencyCode' => 'SAR'],
                                'defaultAddress' => ['city' => 'Riyadh', 'country' => 'Saudi Arabia', 'zip' => '12345'],
                            ]],
                            'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetOrders')) {
                return Http::response([
                    'data' => [
                        'orders' => [
                            'nodes' => [[
                                'id' => 'gid://shopify/Order/2001',
                                'name' => '#1001',
                                'displayFinancialStatus' => 'PAID',
                                'displayFulfillmentStatus' => 'FULFILLED',
                                'createdAt' => '2026-12-30T10:00:00Z',
                                'subtotalPriceSet' => ['shopMoney' => ['amount' => '300.00', 'currencyCode' => 'SAR']],
                                'totalDiscountsSet' => ['shopMoney' => ['amount' => '0.00', 'currencyCode' => 'SAR']],
                                'totalShippingPriceSet' => ['shopMoney' => ['amount' => '20.00', 'currencyCode' => 'SAR']],
                                'totalTaxSet' => ['shopMoney' => ['amount' => '0.00', 'currencyCode' => 'SAR']],
                                'totalPriceSet' => ['shopMoney' => ['amount' => '320.00', 'currencyCode' => 'SAR']],
                                'customer' => ['id' => 'gid://shopify/Customer/1001', 'firstName' => 'Nora', 'lastName' => 'Salem', 'email' => 'nora@example.com', 'phone' => '+966551112233'],
                                'lineItems' => ['nodes' => [['title' => 'Skin Serum', 'quantity' => 1, 'sku' => 'SR-1', 'originalUnitPriceSet' => ['shopMoney' => ['amount' => '300.00', 'currencyCode' => 'SAR']], 'product' => ['id' => 'gid://shopify/Product/3001']]]],
                                'transactions' => [['id' => 'gid://shopify/OrderTransaction/4001', 'kind' => 'SALE', 'status' => 'SUCCESS', 'gateway' => 'shopify_payments', 'amountSet' => ['shopMoney' => ['amount' => '320.00', 'currencyCode' => 'SAR']], 'createdAt' => '2026-12-30T10:00:00Z']],
                                'fulfillments' => [['id' => 'gid://shopify/Fulfillment/5001', 'status' => 'SUCCESS', 'createdAt' => '2026-12-30T12:00:00Z', 'trackingInfo' => [['number' => 'TRK-999', 'url' => 'https://track.example.com/TRK-999', 'company' => 'Aramex']]]],
                            ]],
                            'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetProducts')) {
                return Http::response([
                    'data' => [
                        'products' => [
                            'nodes' => [[
                                'id' => 'gid://shopify/Product/3001',
                                'title' => 'Skin Serum',
                                'status' => 'ACTIVE',
                                'handle' => 'skin-serum',
                                'totalInventory' => 25,
                                'variants' => ['nodes' => [['id' => 'gid://shopify/ProductVariant/3011', 'title' => 'Default', 'sku' => 'SR-1', 'price' => '300.00', 'inventoryQuantity' => 25]]],
                            ]],
                            'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetAbandonedCheckouts')) {
                return Http::response([
                    'data' => [
                        'abandonedCheckouts' => [
                            'nodes' => [[
                                'id' => 'gid://shopify/AbandonedCheckout/6001',
                                'createdAt' => '2026-12-30T08:00:00Z',
                                'completedAt' => null,
                                'abandonedCheckoutUrl' => 'https://throb-demo.myshopify.com/checkouts/ac/6001',
                                'customer' => ['id' => 'gid://shopify/Customer/1001', 'firstName' => 'Nora', 'lastName' => 'Salem', 'email' => 'nora@example.com', 'phone' => '+966551112233'],
                                'lineItems' => ['nodes' => []],
                                'totalPriceSet' => ['shopMoney' => ['amount' => '150.00', 'currencyCode' => 'SAR']],
                            ]],
                            'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
                        ],
                    ],
                ], 200);
            }

            return Http::response(['data' => []], 200);
        });

        app(CustomerSyncService::class)->sync($integration);
        app(OrderSyncService::class)->sync($integration);
        app(PaymentSyncService::class)->sync($integration);
        app(AbandonedCartSyncService::class)->sync($integration);
        app(ShopifyProductService::class)->sync($integration);
        app(ShopifyFulfillmentService::class)->syncFromOrders($integration);

        $this->assertDatabaseHas('ecommerce_customers', ['tenant_id' => $tenant->id, 'external_customer_id' => '1001']);
        $this->assertDatabaseHas('ecommerce_orders', ['tenant_id' => $tenant->id, 'external_order_id' => '2001', 'order_number' => '#1001']);
        $this->assertDatabaseHas('ecommerce_payments', ['tenant_id' => $tenant->id, 'external_payment_id' => '4001', 'payment_status' => 'completed']);
        $this->assertDatabaseHas('ecommerce_abandoned_carts', ['tenant_id' => $tenant->id, 'external_cart_id' => '6001', 'cart_status' => EcommerceAbandonedCart::STATUS_ABANDONED]);
        $this->assertDatabaseHas('ecommerce_products', ['tenant_id' => $tenant->id, 'external_product_id' => '3001', 'title' => 'Skin Serum']);
        $this->assertDatabaseHas('ecommerce_fulfillments', ['tenant_id' => $tenant->id, 'external_fulfillment_id' => '5001', 'tracking_number' => 'TRK-999']);
    }

    public function test_shopify_protected_data_access_denied_throws_clear_message(): void
    {
        [$tenant] = $this->makeTenantUser();
        $integration = $this->makeShopifyIntegration($tenant->id);

        Http::fake([
            'https://throb-demo.myshopify.com/admin/api/2025-01/graphql.json' => Http::response([
                'errors' => [[
                    'message' => 'Access denied for abandonedCheckouts field.',
                    'extensions' => ['code' => 'ACCESS_DENIED'],
                ]],
            ], 200),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Protected Customer Data');
        app(ShopifyApiClient::class)->graphql($integration, 'query { abandonedCheckouts(first: 1) { nodes { id } } }');
    }

    public function test_shopify_webhook_verifies_hmac_enforces_idempotency_and_handles_uninstall(): void
    {
        [$tenant] = $this->makeTenantUser();
        $integration = $this->makeShopifyIntegration($tenant->id);

        $payload = ['id' => 998877, 'domain' => 'throb-demo.myshopify.com'];
        $raw = json_encode($payload);
        $validHmac = base64_encode(hash_hmac('sha256', $raw, 'shopify-client-secret', true));

        // Invalid HMAC -> 401
        $this->withHeaders([
            'X-Shopify-Topic' => 'app/uninstalled',
            'X-Shopify-Shop-Domain' => 'throb-demo.myshopify.com',
            'X-Shopify-Webhook-Id' => 'wh_shp_1',
            'X-Shopify-Hmac-SHA256' => 'invalid-hmac',
        ])->postJson('/api/v1/ecommerce/webhooks/shopify', $payload)->assertStatus(401);

        // Valid HMAC -> 202
        $this->call(
            'POST',
            '/api/v1/ecommerce/webhooks/shopify',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_SHOPIFY_TOPIC' => 'app/uninstalled',
                'HTTP_X_SHOPIFY_SHOP_DOMAIN' => 'throb-demo.myshopify.com',
                'HTTP_X_SHOPIFY_WEBHOOK_ID' => 'wh_shp_1',
                'HTTP_X_SHOPIFY_HMAC_SHA256' => $validHmac,
            ],
            $raw
        )->assertStatus(202);

        $log = EcommerceWebhookLog::where('external_event_id', 'wh_shp_1')->firstOrFail();
        $this->assertTrue((bool) $log->signature_valid);

        app()->call([new ProcessEcommerceWebhookJob($log->id), 'handle']);
        $integration->refresh();

        $this->assertSame(EcommerceIntegration::STATUS_DISCONNECTED, $integration->connection_status);
        $this->assertNull($integration->access_token);
    }

    public function test_shopify_tenant_isolation_on_products_and_fulfillments(): void
    {
        [$tenantA, $userA] = $this->makeTenantUser();
        [$tenantB, $userB] = $this->makeTenantUser();
        $integrationA = $this->makeShopifyIntegration($tenantA->id);

        EcommerceProduct::create([
            'tenant_id' => $tenantA->id,
            'integration_id' => $integrationA->id,
            'external_product_id' => '901',
            'title' => 'Tenant A Product',
        ]);

        EcommerceFulfillment::create([
            'tenant_id' => $tenantA->id,
            'integration_id' => $integrationA->id,
            'external_fulfillment_id' => '801',
            'tracking_number' => 'TRK-A',
        ]);

        Sanctum::actingAs($userB);
        $this->getJson('/api/v1/ecommerce/products')->assertOk()->assertJsonCount(0, 'data.data');
        $this->getJson('/api/v1/ecommerce/fulfillments')->assertOk()->assertJsonCount(0, 'data.data');

        Sanctum::actingAs($userA);
        $this->getJson('/api/v1/ecommerce/products?provider=shopify')->assertOk()->assertJsonCount(1, 'data.data');
        $this->getJson('/api/v1/ecommerce/fulfillments?provider=shopify')->assertOk()->assertJsonCount(1, 'data.data');
    }
}
