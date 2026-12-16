<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\SnapchatConnection;
use App\Models\SnapchatLeadForm;
use App\Models\SnapchatLeadSubmission;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SnapchatLeadAdsTest extends TestCase
{
    private const API = '/api/v1/social/snapchat/lead-ads';
    private const WEBHOOK = '/api/v1/social/snapchat/leadgen/webhook';

    private const ORGANIZATIONS = [
        'request_status' => 'SUCCESS',
        'paging' => [],
        'organizations' => [
            ['sub_request_status' => 'SUCCESS', 'organization' => ['id' => 'org-1', 'name' => 'THROBTECH']],
        ],
    ];

    private const AD_ACCOUNTS = [
        'request_status' => 'SUCCESS',
        'paging' => [],
        'adaccounts' => [
            ['sub_request_status' => 'SUCCESS', 'adaccount' => ['id' => 'ad-1', 'name' => 'THROBTECH', 'status' => 'PENDING']],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.snapchat.ads_enabled' => true,
            'services.snapchat.client_id' => 'test-app',
            'services.snapchat.client_secret' => 'test-secret',
            'services.snapchat.redirect_uri' => 'https://api.example.test/api/v1/social/snapchat/callback',
            'services.snapchat.frontend_url' => 'https://crm.example.test',
            'app.url' => 'https://api.example.test',
        ]);
        DB::purge('sqlite');
        foreach ([
            '2026_04_04_174815_create_tenants_table.php',
            '2026_06_06_000000_create_users_table.php',
            '2026_05_06_111045_create_contacts_table.php',
            '2026_05_06_111936_create_tags_table.php',
            '2026_05_06_112102_create_contact_tag_table.php',
            '2026_11_14_130000_create_phase_one_foundation.php',
            '2026_06_30_000000_create_automation_tables.php',
            '2026_12_12_000000_create_snapchat_connections.php',
            '2026_12_12_100000_create_snapchat_lead_ads_tables.php',
        ] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }
        Http::preventStrayRequests();

        // Columns added by later, scraper-coupled migrations; the integration depends on them.
        Schema::table('contacts', function (Blueprint $table) {
            foreach (['first_name', 'last_name', 'contact_type', 'source', 'email_normalized'] as $column) {
                if (!Schema::hasColumn('contacts', $column)) {
                    $table->string($column, 191)->nullable();
                }
            }
            if (!Schema::hasColumn('contacts', 'phone_normalized')) {
                $table->string('phone_normalized', 50)->nullable();
            }
            if (!Schema::hasColumn('contacts', 'source_details')) {
                $table->json('source_details')->nullable();
            }
        });
    }

    public function test_form_sync_persists_tenant_scoped_forms_once(): void
    {
        $user = $this->user();
        $connection = $this->connection($user);
        Http::fake([
            'adsapi.snapchat.com/v1/me/organizations*' => Http::response(self::ORGANIZATIONS),
            'adsapi.snapchat.com/v1/organizations/*/adaccounts*' => Http::response(self::AD_ACCOUNTS),
            'adsapi.snapchat.com/v1/adaccounts/*/lead_generation_forms' => Http::response($this->formsResponse()),
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson(self::API . '/forms/sync', ['connection_id' => $connection->id])
            ->assertOk()
            ->assertJsonPath('data.created', 1)
            ->assertJsonPath('data.updated', 0);

        $this->actingAs($user, 'sanctum')
            ->postJson(self::API . '/forms/sync', ['connection_id' => $connection->id])
            ->assertOk()
            ->assertJsonPath('data.created', 0)
            ->assertJsonPath('data.updated', 1);

        $this->assertSame(1, SnapchatLeadForm::count());
        $form = SnapchatLeadForm::sole();
        $this->assertSame('form-1', $form->form_id);
        $this->assertSame('ad-1', $form->ad_account_id);
        $this->assertSame('email', $form->crm_mapping['email']);
        $this->assertSame('first_name', $form->crm_mapping['first_name']);

        $stranger = $this->user();
        $this->actingAs($stranger, 'sanctum')->getJson(self::API . '/forms')->assertJsonCount(0, 'data');
        $this->actingAs($stranger, 'sanctum')
            ->postJson(self::API . '/forms/sync', ['connection_id' => $connection->id])
            ->assertNotFound();
    }

    public function test_capability_report_states_webhook_only_lead_retrieval(): void
    {
        $user = $this->user();
        $this->connection($user);
        Http::fake([
            'adsapi.snapchat.com/v1/me/organizations*' => Http::response(self::ORGANIZATIONS),
            'adsapi.snapchat.com/v1/organizations/*/adaccounts*' => Http::response(self::AD_ACCOUNTS),
        ]);

        $this->actingAs($user, 'sanctum')->getJson(self::API . '/capability')
            ->assertOk()
            ->assertJsonPath('lead_retrieval', 'webhook_only')
            ->assertJsonPath('data.0.lead_form_readable', true)
            ->assertJsonPath('data.0.ad_accounts.0.status', 'PENDING')
            ->assertJsonPath('data.0.lead_forms', 0);
    }

    public function test_capability_report_reports_authentication_failure(): void
    {
        $user = $this->user();
        $this->connection($user);
        Http::fake([
            'adsapi.snapchat.com/*' => Http::response(['request_status' => 'ERROR'], 401),
            'accounts.snapchat.com/*' => Http::response(['error' => 'invalid_grant'], 400),
        ]);

        $this->actingAs($user, 'sanctum')->getJson(self::API . '/capability')
            ->assertOk()
            ->assertJsonPath('data.0.error', 'authentication_failure');
    }

    public function test_webhook_registration_stores_integration_and_encrypted_secret(): void
    {
        $user = $this->user();
        $form = $this->form($user);
        Http::fake([
            'adsapi.snapchat.com/v1/lead_gen/integrations/public_webhook' => Http::response([
                'requestStatus' => '200',
                'webhookIntegrations' => [[
                    'subRequestStatus' => '200',
                    'webhookIntegration' => [
                        'formId' => 'form-1',
                        'adAccountId' => 'ad-1',
                        'webhookUrl' => 'https://api.example.test/api/v1/social/snapchat/leadgen/webhook',
                        'integrationId' => 'integration-1',
                        'partnerType' => 'PUBLIC_WEBHOOK',
                        'hmacSecret' => 'super-secret',
                    ],
                ]],
            ]),
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson(self::API . "/forms/{$form->id}/webhook")
            ->assertOk()
            ->assertJsonPath('data.webhook_integration_id', 'integration-1')
            ->assertJsonMissingPath('data.webhook_hmac_secret');

        $stored = SnapchatLeadForm::sole();
        $this->assertSame('super-secret', $stored->webhook_hmac_secret);
        $this->assertNotSame('super-secret', $stored->getRawOriginal('webhook_hmac_secret'));
    }

    public function test_signed_webhook_creates_contact_then_ignores_replays(): void
    {
        $user = $this->user();
        $form = $this->form($user, ['webhook_hmac_secret' => 'super-secret', 'webhook_integration_id' => 'integration-1']);
        $body = json_encode($this->leadPayload());
        $headers = $this->signedHeaders($body, 'super-secret');

        $this->call('POST', self::WEBHOOK, [], [], [], $headers, $body)
            ->assertOk()
            ->assertJsonPath('status', 'processed');

        $submission = SnapchatLeadSubmission::sole();
        $this->assertSame(SnapchatLeadSubmission::STATUS_SYNCED, $submission->sync_status);
        $this->assertSame((int) $user->tenant_id, $submission->tenant_id);
        $this->assertSame('lead-1', $submission->lead_id);
        $this->assertNotNull($submission->submitted_at);

        $contact = Contact::sole();
        $this->assertSame('John Doe', $contact->name);
        $this->assertSame('john@example.com', $contact->email);
        $this->assertSame('5555555555', $contact->phone_normalized);
        $this->assertSame('Snapchat Lead Ads: THROBTECH Spring Promo', $contact->source);
        $this->assertSame('lead-1', $contact->source_details['lead_id']);
        $this->assertSame($contact->id, $submission->crm_contact_id);
        $this->assertSame(1, SnapchatLeadForm::sole()->submissions_count);

        $this->call('POST', self::WEBHOOK, [], [], [], $headers, $body)
            ->assertOk()
            ->assertJsonPath('status', 'duplicate');

        $this->assertSame(1, SnapchatLeadSubmission::count());
        $this->assertSame(1, Contact::count());
        $this->assertSame(1, SnapchatLeadForm::sole()->submissions_count);
    }

    public function test_webhook_rejects_invalid_signature_and_unknown_form(): void
    {
        $user = $this->user();
        $this->form($user, ['webhook_hmac_secret' => 'super-secret', 'webhook_integration_id' => 'integration-1']);

        $body = json_encode($this->leadPayload());
        $this->call('POST', self::WEBHOOK, [], [], [], $this->signedHeaders($body, 'wrong-secret'), $body)
            ->assertForbidden()
            ->assertJsonPath('status', 'invalid_signature');

        $unknown = json_encode(['lead_id' => 'lead-9', 'form_id' => 'missing-form'] + $this->leadPayload());
        $this->call('POST', self::WEBHOOK, [], [], [], $this->signedHeaders($unknown, 'super-secret'), $unknown)
            ->assertNotFound()
            ->assertJsonPath('status', 'unknown_form');

        $this->assertSame(0, SnapchatLeadSubmission::count());
        $this->assertSame(0, Contact::count());
    }

    public function test_paused_form_stores_submission_without_creating_contact(): void
    {
        $user = $this->user();
        $this->form($user, [
            'webhook_hmac_secret' => 'super-secret',
            'webhook_integration_id' => 'integration-1',
            'auto_sync' => false,
        ]);

        $body = json_encode($this->leadPayload());
        $this->call('POST', self::WEBHOOK, [], [], [], $this->signedHeaders($body, 'super-secret'), $body)
            ->assertOk()
            ->assertJsonPath('status', 'stored');

        $this->assertSame(SnapchatLeadSubmission::STATUS_PENDING, SnapchatLeadSubmission::sole()->sync_status);
        $this->assertSame(0, Contact::count());
    }

    public function test_existing_contact_is_updated_rather_than_duplicated(): void
    {
        $user = $this->user();
        $this->form($user, ['webhook_hmac_secret' => 'super-secret', 'webhook_integration_id' => 'integration-1']);
        $existing = Contact::create([
            'tenant_id' => $user->tenant_id,
            'name' => 'Old Name',
            'phone' => 'N/A',
            'email' => 'john@example.com',
            'email_normalized' => 'john@example.com',
        ]);

        $body = json_encode($this->leadPayload());
        $this->call('POST', self::WEBHOOK, [], [], [], $this->signedHeaders($body, 'super-secret'), $body)
            ->assertOk()
            ->assertJsonPath('status', 'processed');

        $this->assertSame(1, Contact::count());
        $this->assertSame($existing->id, SnapchatLeadSubmission::sole()->crm_contact_id);
        $this->assertSame('John Doe', $existing->fresh()->name);
    }

    private function formsResponse(): array
    {
        return [
            'request_status' => 'SUCCESS',
            'paging' => [],
            'lead_generation_forms' => [[
                'sub_request_status' => 'SUCCESS',
                'lead_generation_form' => [
                    'id' => 'form-1',
                    'ad_account_id' => 'ad-1',
                    'name' => 'THROBTECH Spring Promo',
                    'title' => 'Spring Promo',
                    'description' => 'Answer a few questions',
                    'privacy_policy_url' => 'https://throbtech.com/privacy',
                    'strategy_type' => 'MORE_VOLUME',
                    'form_fields' => [
                        ['type' => 'FIRST_NAME', 'is_required' => true],
                        ['type' => 'LAST_NAME', 'is_required' => true],
                        ['type' => 'EMAIL', 'is_required' => true],
                        ['type' => 'PHONE_NUMBER', 'is_required' => true],
                    ],
                ],
            ]],
        ];
    }

    /**
     * Shape mirrors Snap's documented webhook payload.
     */
    private function leadPayload(): array
    {
        return [
            'form_id' => 'form-1',
            'form_name' => 'THROBTECH Spring Promo',
            'ad_account_id' => 'ad-1',
            'campaign_id' => 'campaign-1',
            'campaign_name' => 'Spring Campaign',
            'ad_id' => 'ad-xyz',
            'ad_name' => 'Spring Ad',
            'ad_squad_id' => 'squad-1',
            'ad_squad_name' => 'Spring Squad',
            'lead_id' => 'lead-1',
            'create_time' => '1715990163718',
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john@example.com',
            'phone_number' => '5555555555',
        ];
    }

    private function signedHeaders(string $body, string $secret, string $timestamp = '1740506902'): array
    {
        return [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_T' => $timestamp,
            'HTTP_SIGNATURE' => hash_hmac('sha256', $timestamp . '.' . $body, $secret),
        ];
    }

    private function form(User $user, array $attributes = []): SnapchatLeadForm
    {
        $connection = $this->connection($user);

        return SnapchatLeadForm::create($attributes + [
            'tenant_id' => $user->tenant_id,
            'snapchat_connection_id' => $connection->id,
            'form_id' => 'form-1',
            'ad_account_id' => 'ad-1',
            'name' => 'THROBTECH Spring Promo',
            'crm_mapping' => ['email' => 'email', 'first_name' => 'first_name'],
            'rules' => ['duplicate_strategy' => 'update', 'auto_tags' => ['Snapchat Lead']],
            'is_active' => true,
            'auto_sync' => true,
        ]);
    }

    private function connection(User $user): SnapchatConnection
    {
        return SnapchatConnection::create([
            'tenant_id' => $user->tenant_id,
            'account_id' => 'snap-account-1',
            'name' => 'brand',
            'access_token' => 'test-access',
            'refresh_token' => 'test-refresh',
            'expires_at' => now()->addHour(),
            'status' => 'connected',
        ]);
    }

    private function user(): User
    {
        $tenant = DB::table('tenants')->insertGetId(['name' => 'Test tenant']);

        return User::factory()->create(['tenant_id' => $tenant]);
    }
}
