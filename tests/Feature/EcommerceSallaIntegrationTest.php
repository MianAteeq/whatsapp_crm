<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Tenant;
use App\Models\User;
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
use App\Modules\Ecommerce\Services\SallaOAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EcommerceSallaIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.salla.client_id', 'test-client-id');
        config()->set('services.salla.client_secret', 'test-client-secret');
        config()->set('services.salla.redirect_uri', 'https://crm.throbtech.com/api/v1/ecommerce/oauth/salla/callback');
        config()->set('services.salla.webhook_secret', 'salla-webhook-secret');
    }

    protected function makeTenantUser(string $role = 'owner'): array
    {
        $tenant = Tenant::create(['name' => 'Clinic ' . uniqid(), 'plan' => 'pro']);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => $role, 'status' => 'active']);
        return [$tenant, $user];
    }

    public function test_oauth_connect_requires_active_addon_and_enforces_store_limit(): void
    {
        [$tenant, $user] = $this->makeTenantUser();
        Sanctum::actingAs($user);

        // Without active add-on -> 422
        $this->postJson('/api/v1/ecommerce/oauth/salla/connect')->assertStatus(422);

        // Activate add-on with store_limit = 1
        TenantAddonSubscription::create([
            'tenant_id' => $tenant->id,
            'addon_key' => TenantAddonSubscription::ADDON_ECOMMERCE,
            'status' => TenantAddonSubscription::STATUS_ACTIVE,
            'store_limit' => 1,
        ]);

        $res = $this->postJson('/api/v1/ecommerce/oauth/salla/connect')->assertOk();
        $this->assertStringContainsString('accounts.salla.sa/oauth2/auth', $res->json('authorization_url'));

        // Connect 1 store -> next connect attempt hits store limit
        EcommerceIntegration::create([
            'tenant_id' => $tenant->id,
            'provider' => 'salla',
            'store_id' => 'store_1',
            'store_name' => 'Store 1',
            'access_token' => 'tok_1',
            'connection_status' => EcommerceIntegration::STATUS_CONNECTED,
        ]);

        $this->postJson('/api/v1/ecommerce/oauth/salla/connect')->assertStatus(422);
    }

    public function test_oauth_callback_encrypts_tokens_and_rejects_invalid_state(): void
    {
        [$tenant, $user] = $this->makeTenantUser();
        TenantAddonSubscription::create([
            'tenant_id' => $tenant->id,
            'addon_key' => TenantAddonSubscription::ADDON_ECOMMERCE,
            'status' => TenantAddonSubscription::STATUS_ACTIVE,
            'store_limit' => 2,
        ]);

        $oauth = app(SallaOAuthService::class);
        $authUrl = $oauth->createAuthorizationUrl($tenant->id, $user->id);
        parse_str((string) parse_url($authUrl, PHP_URL_QUERY), $query);

        try {
            $oauth->handleCallback('code_123', 'tampered-state');
            $this->fail('Expected RuntimeException for invalid OAuth state.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('state', strtolower($e->getMessage()));
        }

        Http::fake([
            'https://accounts.salla.sa/oauth2/token' => Http::response([
                'access_token' => 'secret-access-token',
                'refresh_token' => 'secret-refresh-token',
                'expires_in' => 1209600,
                'scope' => 'offline_access',
            ], 200),
            'https://api.salla.dev/admin/v2/store/info' => Http::response([
                'data' => [
                    'id' => 98765,
                    'name' => 'ThrobTech Demo Store',
                    'domain' => 'https://demo.salla.sa',
                    'currency' => 'SAR',
                ],
            ], 200),
        ]);

        $integration = $oauth->handleCallback('auth-code', $query['state']);
        $this->assertSame('98765', $integration->store_id);
        $this->assertSame('secret-access-token', $integration->access_token);
        $this->assertArrayNotHasKey('access_token', $integration->toArray());

        $rawRow = DB::table('ecommerce_integrations')->where('id', $integration->id)->first();
        $this->assertNotSame('secret-access-token', $rawRow->access_token);
    }

    public function test_customer_order_payment_and_cart_sync_with_crm_matching(): void
    {
        [$tenant] = $this->makeTenantUser();
        $existingContact = Contact::create([
            'tenant_id' => $tenant->id,
            'name' => 'Sara Ali',
            'phone' => '966501234567',
            'phone_normalized' => '+966501234567',
            'email' => 'sara@example.com',
            'email_normalized' => 'sara@example.com',
        ]);

        $integration = EcommerceIntegration::create([
            'tenant_id' => $tenant->id,
            'provider' => 'salla',
            'store_id' => '555',
            'store_name' => 'Riyadh Clinic Store',
            'access_token' => 'valid-token',
            'token_expires_at' => now()->addDays(10),
            'connection_status' => EcommerceIntegration::STATUS_CONNECTED,
        ]);

        Http::fake([
            'https://api.salla.dev/admin/v2/customers*' => Http::response([
                'data' => [[
                    'id' => 101,
                    'first_name' => 'Sara',
                    'last_name' => 'Ali',
                    'email' => 'sara@example.com',
                    'mobile_code' => '+966',
                    'mobile' => '501234567',
                    'city' => 'Riyadh',
                ]],
                'pagination' => ['totalPages' => 1],
            ]),
            'https://api.salla.dev/admin/v2/orders*' => Http::response([
                'data' => [[
                    'id' => 202,
                    'reference_id' => 'ORD-202',
                    'status' => ['slug' => 'completed'],
                    'payment_status' => 'paid',
                    'amounts' => ['total' => ['amount' => 450, 'currency' => 'SAR']],
                    'customer' => ['id' => 101, 'first_name' => 'Sara', 'last_name' => 'Ali', 'email' => 'sara@example.com', 'mobile_code' => '+966', 'mobile' => '501234567'],
                    'items' => [['id' => 1, 'name' => 'Skin Care Kit', 'quantity' => 1, 'price' => ['amount' => 450]]],
                ]],
                'pagination' => ['totalPages' => 1],
            ]),
            'https://api.salla.dev/admin/v2/transactions*' => Http::response([
                'data' => [[
                    'id' => 'TX-900',
                    'order_id' => 202,
                    'payment_method' => 'mada',
                    'status' => 'completed',
                    'amount' => ['amount' => 450, 'currency' => 'SAR'],
                ]],
                'pagination' => ['totalPages' => 1],
            ]),
            'https://api.salla.dev/admin/v2/carts/abandoned*' => Http::response([
                'data' => [[
                    'id' => 'CART-77',
                    'total' => ['amount' => 199, 'currency' => 'SAR'],
                    'checkout_url' => 'https://demo.salla.sa/cart/recover/CART-77',
                    'customer_email' => 'guest@example.com',
                ]],
                'pagination' => ['totalPages' => 1],
            ]),
        ]);

        app(CustomerSyncService::class)->syncAll($integration);
        app(OrderSyncService::class)->syncAll($integration);
        app(PaymentSyncService::class)->syncAll($integration);
        app(AbandonedCartSyncService::class)->syncAll($integration);

        $this->assertDatabaseHas('ecommerce_customers', [
            'integration_id' => $integration->id,
            'external_customer_id' => '101',
            'contact_id' => $existingContact->id,
        ]);
        $this->assertSame(1, EcommerceOrder::where('integration_id', $integration->id)->count());
        $this->assertSame(1, EcommercePayment::where('integration_id', $integration->id)->count());
        $this->assertSame(1, EcommerceAbandonedCart::where('integration_id', $integration->id)->count());
    }

    public function test_webhook_verifies_hmac_signature_and_enforces_idempotency(): void
    {
        [$tenant] = $this->makeTenantUser();
        EcommerceIntegration::create([
            'tenant_id' => $tenant->id,
            'provider' => 'salla',
            'store_id' => '777',
            'connection_status' => EcommerceIntegration::STATUS_CONNECTED,
        ]);

        $body = json_encode(['event' => 'order.created', 'merchant' => '777', 'data' => ['id' => 999]]);
        $validSig = hash_hmac('sha256', $body, 'salla-webhook-secret');

        // Invalid signature -> 401
        $this->call('POST', '/api/webhooks/ecommerce/salla', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SALLA_SIGNATURE' => 'bad-sig',
        ], $body)->assertStatus(401);

        // Valid signature -> 200 & queued
        $this->call('POST', '/api/webhooks/ecommerce/salla', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SALLA_SIGNATURE' => $validSig,
            'HTTP_X_SALLA_EVENT_ID' => 'evt-1',
        ], $body)->assertOk()->assertJson(['success' => true, 'queued' => true]);

        // Duplicate event ID -> idempotent skip
        $this->call('POST', '/api/webhooks/ecommerce/salla', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SALLA_SIGNATURE' => $validSig,
            'HTTP_X_SALLA_EVENT_ID' => 'evt-1',
        ], $body)->assertOk()->assertJson(['success' => true, 'duplicate' => true]);

        $this->assertSame(1, EcommerceWebhookLog::where('external_event_id', 'evt-1')->count());
    }

    public function test_tenant_isolation_and_disconnect(): void
    {
        [$tenantA, $userA] = $this->makeTenantUser();
        [$tenantB] = $this->makeTenantUser();

        $storeB = EcommerceIntegration::create([
            'tenant_id' => $tenantB->id,
            'provider' => 'salla',
            'store_id' => 'store_b',
            'access_token' => 'secret_b',
            'connection_status' => EcommerceIntegration::STATUS_CONNECTED,
        ]);

        Sanctum::actingAs($userA);
        $this->deleteJson("/api/v1/ecommerce/integrations/{$storeB->id}")->assertStatus(404);

        $storeA = EcommerceIntegration::create([
            'tenant_id' => $tenantA->id,
            'provider' => 'salla',
            'store_id' => 'store_a',
            'access_token' => 'secret_a',
            'connection_status' => EcommerceIntegration::STATUS_CONNECTED,
        ]);

        $this->deleteJson("/api/v1/ecommerce/integrations/{$storeA->id}")->assertOk();
        $storeA->refresh();
        $this->assertSame(EcommerceIntegration::STATUS_DISCONNECTED, $storeA->connection_status);
        $this->assertNull($storeA->access_token);
    }
}
