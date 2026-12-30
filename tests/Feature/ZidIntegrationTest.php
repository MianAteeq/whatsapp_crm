<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Ecommerce\Jobs\ProcessEcommerceWebhookJob;
use App\Modules\Ecommerce\Models\EcommerceAbandonedCart;
use App\Modules\Ecommerce\Models\EcommerceCustomer;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Models\EcommerceOrder;
use App\Modules\Ecommerce\Models\EcommercePayment;
use App\Modules\Ecommerce\Models\EcommerceWebhookLog;
use App\Modules\Ecommerce\Models\TenantAddonSubscription;
use App\Modules\Ecommerce\Services\AbandonedCartSyncService;
use App\Modules\Ecommerce\Services\CustomerSyncService;
use App\Modules\Ecommerce\Services\OrderSyncService;
use App\Modules\Ecommerce\Services\PaymentSyncService;
use App\Modules\Ecommerce\Services\Zid\ZidApiClient;
use App\Modules\Ecommerce\Services\Zid\ZidOAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class ZidIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.zid.client_id', 'zid-client-id');
        config()->set('services.zid.client_secret', 'zid-client-secret');
        config()->set('services.zid.redirect_uri', 'https://crm.throbtech.com/api/v1/ecommerce/oauth/zid/callback');
        config()->set('services.zid.oauth_url', 'https://oauth.zid.sa');
        config()->set('services.zid.api_base_url', 'https://api.zid.sa');
    }

    protected function makeTenantUser(string $role = 'owner'): array
    {
        $tenant = Tenant::create(['name' => 'Clinic ' . uniqid(), 'plan' => 'pro']);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => $role, 'status' => 'active']);
        return [$tenant, $user];
    }

    protected function activateEcommerceAddon(int $tenantId, int $storeLimit = 2): TenantAddonSubscription
    {
        return TenantAddonSubscription::create([
            'tenant_id' => $tenantId,
            'addon_key' => TenantAddonSubscription::ADDON_ECOMMERCE,
            'status' => TenantAddonSubscription::STATUS_ACTIVE,
            'store_limit' => $storeLimit,
        ]);
    }

    protected function makeZidIntegration(int $tenantId, array $overrides = []): EcommerceIntegration
    {
        return EcommerceIntegration::create(array_merge([
            'tenant_id' => $tenantId,
            'provider' => 'zid',
            'store_id' => '987654',
            'store_name' => 'Zid Test Store',
            'store_domain' => 'https://zid-test.zid.store',
            'authorization_token' => 'bearer-auth-token-plain',
            'access_token' => 'manager-access-token-plain',
            'refresh_token' => 'zid-refresh-token-plain',
            'token_expires_at' => now()->addDays(30),
            'connection_status' => EcommerceIntegration::STATUS_CONNECTED,
            'webhook_username' => 'throb_zid_user',
            'webhook_password' => 'throb_zid_pass_secret',
        ], $overrides));
    }

    public function test_zid_oauth_connect_requires_active_addon_and_enforces_store_limit(): void
    {
        [$tenant, $user] = $this->makeTenantUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/ecommerce/oauth/zid/connect')->assertStatus(422);

        $this->activateEcommerceAddon($tenant->id, 1);

        $res = $this->postJson('/api/v1/ecommerce/oauth/zid/connect')->assertOk();
        $this->assertStringContainsString('oauth.zid.sa/oauth/authorize', $res->json('authorization_url'));
        $this->assertStringContainsString('client_id=zid-client-id', $res->json('authorization_url'));

        $this->makeZidIntegration($tenant->id, ['store_id' => '111222']);

        $this->postJson('/api/v1/ecommerce/oauth/zid/connect')->assertStatus(422);
    }

    public function test_zid_oauth_callback_stores_dual_encrypted_tokens_and_rejects_invalid_state(): void
    {
        [$tenant, $user] = $this->makeTenantUser();
        $this->activateEcommerceAddon($tenant->id, 2);

        $oauth = app(ZidOAuthService::class);
        $authUrl = $oauth->createAuthorizationUrl($tenant->id, $user->id);
        parse_str((string) parse_url($authUrl, PHP_URL_QUERY), $query);

        try {
            $oauth->handleCallback('zid_code_1', 'invalid-state');
            $this->fail('Expected RuntimeException for invalid OAuth state.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('state', strtolower($e->getMessage()));
        }

        Http::fake([
            'https://oauth.zid.sa/oauth/token' => Http::response([
                'authorization' => 'zid_bearer_secret_123',
                'access_token' => 'zid_manager_secret_456',
                'refresh_token' => 'zid_refresh_secret_789',
                'expires_in' => 31536000,
                'scope' => 'read_orders read_customers',
            ], 200),
            'https://api.zid.sa/v1/managers/account/profile' => Http::response([
                'user' => [
                    'store' => [
                        'id' => 554433,
                        'title' => 'Throb Zid Store',
                        'url' => 'https://throb.zid.store',
                    ],
                ],
            ], 200),
        ]);

        $integration = $oauth->handleCallback('zid_code_1', $query['state']);

        $this->assertSame('zid', $integration->provider);
        $this->assertSame('554433', $integration->store_id);
        $this->assertSame('Throb Zid Store', $integration->store_name);
        $this->assertSame('zid_bearer_secret_123', $integration->authorization_token);
        $this->assertSame('zid_manager_secret_456', $integration->access_token);

        $raw = DB::table('ecommerce_integrations')->where('id', $integration->id)->first();
        $this->assertNotSame('zid_bearer_secret_123', $raw->authorization_token);
        $this->assertNotSame('zid_manager_secret_456', $raw->access_token);
        $this->assertNotSame('zid_refresh_secret_789', $raw->refresh_token);
    }

    public function test_zid_api_client_sends_dual_token_headers_and_refreshes_on_401(): void
    {
        [$tenant] = $this->makeTenantUser();
        $integration = $this->makeZidIntegration($tenant->id);

        $callCount = 0;
        Http::fake(function ($request) use (&$callCount) {
            if ($request->url() === 'https://oauth.zid.sa/oauth/token') {
                return Http::response([
                    'authorization' => 'refreshed_bearer_token',
                    'access_token' => 'refreshed_manager_token',
                    'refresh_token' => 'refreshed_refresh_token',
                    'expires_in' => 31536000,
                ], 200);
            }

            $callCount++;
            if ($callCount === 1) {
                $this->assertSame('Bearer bearer-auth-token-plain', $request->header('Authorization')[0] ?? null);
                $this->assertSame('manager-access-token-plain', $request->header('X-Manager-Token')[0] ?? null);
                $this->assertSame('987654', $request->header('Store-Id')[0] ?? null);
                $this->assertSame('Manager', $request->header('Role')[0] ?? null);
                return Http::response(['message' => 'Unauthorized'], 401);
            }

            $this->assertSame('Bearer refreshed_bearer_token', $request->header('Authorization')[0] ?? null);
            $this->assertSame('refreshed_manager_token', $request->header('X-Manager-Token')[0] ?? null);
            return Http::response(['customers' => []], 200);
        });

        $client = app(ZidApiClient::class);
        $result = $client->request($integration, 'GET', '/v1/managers/store/customers/', [], ['language' => 'ar']);

        $this->assertSame(['customers' => []], $result);
        $integration->refresh();
        $this->assertSame('refreshed_bearer_token', $integration->authorization_token);
        $this->assertSame('refreshed_manager_token', $integration->access_token);
    }

    public function test_zid_api_client_enforces_60_requests_per_minute_per_store(): void
    {
        [$tenant] = $this->makeTenantUser();
        $integration = $this->makeZidIntegration($tenant->id, ['store_id' => '777888']);
        $rateKey = 'zid_api_store:777888';
        RateLimiter::clear($rateKey);

        for ($i = 0; $i < 60; $i++) {
            RateLimiter::hit($rateKey, 60);
        }

        $client = app(ZidApiClient::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('60 req/min per store');
        $client->request($integration, 'GET', '/v1/managers/store/customers/', [], [], 3);
    }

    public function test_zid_sync_services_persist_customers_orders_payments_and_abandoned_carts(): void
    {
        [$tenant] = $this->makeTenantUser();
        $integration = $this->makeZidIntegration($tenant->id);

        Http::fake([
            'https://api.zid.sa/v1/managers/store/customers/*' => Http::response([
                'customers' => [
                    [
                        'id' => 101,
                        'name' => 'Sara Al-Qahtani',
                        'email' => 'sara@example.com',
                        'mobile' => '0551234567',
                        'city' => ['name' => 'Riyadh'],
                        'country' => ['name' => 'Saudi Arabia'],
                    ],
                ],
                'pagination' => ['last_page' => 1],
            ], 200),
            'https://api.zid.sa/v1/managers/store/orders*' => Http::response([
                'orders' => [
                    [
                        'id' => 5001,
                        'code' => 'ZID-5001',
                        'order_status' => ['code' => 'preparing', 'name' => 'Preparing'],
                        'payment_status' => 'paid',
                        'order_total' => '250.00',
                        'currency_code' => 'SAR',
                        'created_at' => '2026-12-30T10:00:00Z',
                        'customer' => [
                            'id' => 101,
                            'name' => 'Sara Al-Qahtani',
                            'email' => 'sara@example.com',
                            'mobile' => '0551234567',
                        ],
                        'payment' => [
                            'method' => ['name' => 'Mada'],
                            'invoice_id' => 'INV-5001',
                        ],
                        'products' => [
                            [
                                'id' => 'P-1',
                                'name' => 'Facial Cream',
                                'sku' => 'FC-01',
                                'quantity' => 2,
                                'price' => '125.00',
                                'total' => '250.00',
                            ],
                        ],
                    ],
                ],
                'pagination' => ['last_page' => 1],
            ], 200),
            'https://api.zid.sa/v1/managers/store/abandoned-carts*' => Http::response([
                'abandoned_carts' => [
                    [
                        'id' => 'CART-99',
                        'total' => '180.00',
                        'currency' => 'SAR',
                        'checkout_url' => 'https://zid-test.zid.store/cart/recover/99',
                        'created_at' => '2026-12-30T09:00:00Z',
                        'customer' => [
                            'id' => 101,
                            'name' => 'Sara Al-Qahtani',
                            'email' => 'sara@example.com',
                            'mobile' => '0551234567',
                        ],
                    ],
                ],
                'pagination' => ['last_page' => 1],
            ], 200),
        ]);

        app(CustomerSyncService::class)->sync($integration);
        app(OrderSyncService::class)->sync($integration);
        app(PaymentSyncService::class)->sync($integration);
        app(AbandonedCartSyncService::class)->sync($integration);

        $this->assertDatabaseHas('ecommerce_customers', [
            'tenant_id' => $tenant->id,
            'integration_id' => $integration->id,
            'external_customer_id' => '101',
            'name' => 'Sara Al-Qahtani',
        ]);

        $this->assertDatabaseHas('ecommerce_orders', [
            'tenant_id' => $tenant->id,
            'integration_id' => $integration->id,
            'external_order_id' => '5001',
            'order_number' => 'ZID-5001',
            'payment_status' => 'paid',
        ]);

        $this->assertDatabaseHas('ecommerce_payments', [
            'tenant_id' => $tenant->id,
            'integration_id' => $integration->id,
            'payment_status' => 'completed',
        ]);

        $this->assertDatabaseHas('ecommerce_abandoned_carts', [
            'tenant_id' => $tenant->id,
            'integration_id' => $integration->id,
            'external_cart_id' => 'CART-99',
            'cart_status' => EcommerceAbandonedCart::STATUS_ABANDONED,
        ]);
    }

    public function test_zid_webhook_verifies_basic_auth_enforces_idempotency_and_processes_events(): void
    {
        [$tenant] = $this->makeTenantUser();
        $integration = $this->makeZidIntegration($tenant->id);

        $payload = [
            'event' => 'order.create',
            'store_id' => '987654',
            'event_id' => 'zid_evt_1001',
            'data' => [
                'id' => 7001,
                'code' => 'ZID-7001',
                'order_status' => ['code' => 'new', 'name' => 'New'],
                'payment_status' => 'pending',
                'order_total' => '99.00',
                'currency_code' => 'SAR',
                'customer' => [
                    'id' => 202,
                    'name' => 'Khalid',
                    'mobile' => '0500001111',
                ],
                'products' => [],
            ],
        ];

        // Missing or invalid Basic Auth -> 401
        $this->postJson('/api/v1/ecommerce/webhooks/zid', $payload)->assertStatus(401);

        $validAuth = 'Basic ' . base64_encode('throb_zid_user:throb_zid_pass_secret');
        $this->withHeaders(['Authorization' => $validAuth])
            ->postJson('/api/v1/ecommerce/webhooks/zid', $payload)
            ->assertStatus(202)
            ->assertJson(['success' => true, 'queued' => true]);

        // Duplicate event_id -> 200 duplicate
        $this->withHeaders(['Authorization' => $validAuth])
            ->postJson('/api/v1/ecommerce/webhooks/zid', $payload)
            ->assertOk()
            ->assertJson(['success' => true, 'duplicate' => true]);

        $log = EcommerceWebhookLog::where('external_event_id', 'zid_evt_1001')->firstOrFail();
        $this->assertTrue((bool) $log->signature_valid);

        // Run job synchronously
        app()->call([new ProcessEcommerceWebhookJob($log->id), 'handle']);
        $log->refresh();

        $this->assertSame(EcommerceWebhookLog::STATUS_PROCESSED, $log->processing_status);
        $this->assertDatabaseHas('ecommerce_orders', [
            'tenant_id' => $tenant->id,
            'integration_id' => $integration->id,
            'external_order_id' => '7001',
        ]);
    }

    public function test_zid_webhook_health_recover_disconnect_and_tenant_isolation(): void
    {
        [$tenantA, $userA] = $this->makeTenantUser();
        [$tenantB, $userB] = $this->makeTenantUser();
        $integrationA = $this->makeZidIntegration($tenantA->id, ['store_id' => '333444']);

        Http::fake([
            'https://api.zid.sa/v1/managers/webhooks' => Http::response(['webhooks' => [['id' => 1, 'event' => 'order.create']]], 200),
            'https://api.zid.sa/v1/managers/webhooks/broken' => Http::response(['webhooks' => [['id' => 2, 'event' => 'payment.failed']]], 200),
            'https://api.zid.sa/v1/managers/webhooks/recover' => Http::response(['recovered' => true], 200),
            'https://api.zid.sa/v1/managers/webhooks/1' => Http::response(['deleted' => true], 200),
        ]);

        // Tenant B cannot access Tenant A's Zid integration
        Sanctum::actingAs($userB);
        $this->getJson("/api/v1/ecommerce/integrations/{$integrationA->id}/webhooks/health")->assertStatus(404);
        $this->postJson("/api/v1/ecommerce/integrations/{$integrationA->id}/webhooks/recover")->assertStatus(404);
        $this->deleteJson("/api/v1/ecommerce/integrations/{$integrationA->id}")->assertStatus(404);

        // Tenant A can inspect health, recover, and disconnect
        Sanctum::actingAs($userA);
        $this->getJson("/api/v1/ecommerce/integrations/{$integrationA->id}/webhooks/health")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->postJson("/api/v1/ecommerce/integrations/{$integrationA->id}/webhooks/recover")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->deleteJson("/api/v1/ecommerce/integrations/{$integrationA->id}")
            ->assertOk()
            ->assertJsonPath('success', true);

        $integrationA->refresh();
        $this->assertSame(EcommerceIntegration::STATUS_DISCONNECTED, $integrationA->connection_status);
        $this->assertNull($integrationA->access_token);
        $this->assertNull($integrationA->authorization_token);
    }
}
