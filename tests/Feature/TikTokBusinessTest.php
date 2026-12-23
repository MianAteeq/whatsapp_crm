<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\SocialAccount;
use App\Models\SocialAnalytic;
use App\Models\SocialComment;
use App\Models\SocialConversation;
use App\Models\SocialMessage;
use App\Models\SocialPost;
use App\Models\SocialPostTarget;
use App\Models\TikTokBusinessConnection;
use App\Models\TikTokConnection;
use App\Models\TikTokPost;
use App\Models\TikTokLeadForm;
use App\Models\TikTokLeadSubmission;
use App\Models\User;
use App\Services\Social\TikTokBusinessOAuth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TikTokBusinessTest extends TestCase
{
    private const API = '/api/v1/social/tiktok-business';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.tiktok_business.enabled' => true,
            'services.tiktok_business.sandbox' => true,
            'services.tiktok_business.app_id' => 'biz-app-123',
            'services.tiktok_business.app_secret' => 'biz-secret-456',
            'services.tiktok_business.advertiser_redirect_uri' => 'https://api.example.test' . TikTokBusinessOAuth::ADVERTISER_CALLBACK,
            'services.tiktok_business.messaging_redirect_uri' => 'https://api.example.test' . TikTokBusinessOAuth::MESSAGING_CALLBACK,
            'services.tiktok_business.accounts_redirect_uri' => 'https://api.example.test' . TikTokBusinessOAuth::ACCOUNTS_CALLBACK,
            'services.tiktok_business.accounts_approved' => true,
            'services.tiktok_business.webhook_secret' => 'wh-secret',
            'services.tiktok_business.frontend_url' => 'https://crm.example.test',
        ]);
        DB::purge('sqlite');
        foreach ([
            '2026_04_04_174815_create_tenants_table.php',
            '2026_06_06_000000_create_users_table.php',
            '2026_05_06_111045_create_contacts_table.php',
            '2026_05_06_111936_create_tags_table.php',
            '2026_05_06_112102_create_contact_tag_table.php',
            '2026_06_30_000000_create_automation_tables.php',
            '2026_11_02_180000_create_social_media_planner_tables.php',
            '2026_11_04_150000_create_unified_social_inbox_tables.php',
            '2026_11_14_130000_create_phase_one_foundation.php',
            '2026_12_12_010000_create_tiktok_connections.php',
            '2026_12_13_000000_add_granted_scopes_to_tiktok_connections.php',
            '2026_12_13_010000_create_tiktok_posts.php',
            '2026_12_15_000000_create_tiktok_business_tables.php',
            '2026_12_15_000001_make_social_account_id_nullable_on_inbox_tables.php',
            '2026_12_15_000002_support_tiktok_accounts_api_in_social_tables.php',
            '2026_12_15_000003_add_metadata_to_social_post_targets.php',
            '2026_12_21_000001_create_tiktok_business_url_properties_table.php',
            '2026_12_23_000001_enhance_tiktok_lead_management_tables.php',
            '2026_12_23_000002_add_library_and_region_to_tiktok_lead_forms.php',
        ] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }
        if (!Schema::hasColumn('contacts', 'email_normalized')) {
            Schema::table('contacts', fn ($t) => $t->string('email_normalized', 191)->nullable());
        }
        if (!Schema::hasColumn('tags', 'tenant_id')) {
            Schema::table('tags', fn ($t) => $t->unsignedBigInteger('tenant_id')->nullable());
        }
        Http::preventStrayRequests();
    }

    public function test_advertiser_oauth_connects_stores_encrypted_token_and_isolates_tenants(): void
    {
        $tenantA = $this->user();
        $tenantB = $this->user();

        Http::fake([
            'business-api.tiktok.com/open_api/v1.3/oauth2/access_token/' => Http::response([
                'code' => 0,
                'data' => ['access_token' => 'adv-token-secret', 'advertiser_ids' => ['adv-100'], 'scope' => [1, 2]],
            ]),
            'business-api.tiktok.com/open_api/v1.3/oauth2/advertiser/get/*' => Http::response([
                'code' => 0,
                'data' => ['list' => [['advertiser_id' => 'adv-100', 'advertiser_name' => 'ThrobTech Sandbox Ads']]],
            ]),
        ]);

        $url = $this->actingAs($tenantA, 'sanctum')->postJson(self::API . '/advertiser/connect')->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $callback = $this->get(self::API . '/advertiser/callback?state=' . $query['state'] . '&auth_code=adv-code-1')->assertRedirect();
        parse_str(parse_url($callback->headers->get('Location'), PHP_URL_FRAGMENT), $fragment);

        $this->actingAs($tenantB, 'sanctum')->postJson(self::API . '/advertiser/confirm', ['receipt' => $fragment['tt_biz_receipt']])
            ->assertUnprocessable();

        $this->actingAs($tenantA, 'sanctum')->postJson(self::API . '/advertiser/confirm', ['receipt' => $fragment['tt_biz_receipt']])
            ->assertOk()
            ->assertJsonPath('status', 'connected')
            ->assertJsonMissingPath('connection.access_token');

        $conn = TikTokBusinessConnection::sole();
        $this->assertSame('adv-token-secret', $conn->access_token);
        $this->assertNotSame('adv-token-secret', $conn->getRawOriginal('access_token'));
        $this->assertSame(['adv-100'], $conn->advertiser_ids);

        $this->actingAs($tenantB, 'sanctum')->getJson(self::API)
            ->assertOk()
            ->assertJsonPath('leads.status', 'advertiser_authorization_required')
            ->assertJsonCount(0, 'leads.accounts');
    }

    public function test_messaging_oauth_token_refresh_verify_and_unified_inbox_sync_and_webhook(): void
    {
        $user = $this->user();

        Http::fake([
            'business-api.tiktok.com/open_api/v1.3/tt_user/oauth2/token/' => Http::sequence()
                ->push(['code' => 0, 'data' => [
                    'access_token' => 'msg-access-1',
                    'refresh_token' => 'msg-refresh-1',
                    'expires_in' => 3600,
                    'open_id' => 'biz-open-1',
                    'scope' => 'user.info.basic,im.message.read,im.message.send',
                ]])
                ->push(['code' => 0, 'data' => [
                    'access_token' => 'msg-access-2',
                    'refresh_token' => 'msg-refresh-2',
                    'expires_in' => 3600,
                ]]),
            'open.tiktokapis.com/v2/user/info/*' => Http::response([
                'data' => ['user' => ['open_id' => 'biz-open-1', 'display_name' => 'ThrobTech Biz']],
                'error' => ['code' => 'ok'],
            ]),
            'business-api.tiktok.com/open_api/v1.3/business/message/conversation/list/*' => Http::response([
                'code' => 0,
                'data' => ['conversations' => [[
                    'conversation_id' => 'conv-99',
                    'participant' => ['open_id' => 'cust-1', 'display_name' => 'Nadia'],
                ]]],
            ]),
            'business-api.tiktok.com/open_api/v1.3/business/message/list/*' => Http::response([
                'code' => 0,
                'data' => ['messages' => [[
                    'message_id' => 'm-1',
                    'from_user' => ['open_id' => 'cust-1'],
                    'text' => ['body' => 'Hello from TikTok'],
                    'create_time' => now()->timestamp,
                ]]],
            ]),
            'business-api.tiktok.com/open_api/v1.3/business/message/send/' => Http::response([
                'code' => 0,
                'data' => ['message_id' => 'm-out-1'],
            ]),
        ]);

        $url = $this->actingAs($user, 'sanctum')->postJson(self::API . '/messaging/connect')->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $callback = $this->get(self::API . '/messaging/callback?state=' . $query['state'] . '&code=msg-code-1')->assertRedirect();
        parse_str(parse_url($callback->headers->get('Location'), PHP_URL_FRAGMENT), $fragment);

        $res = $this->actingAs($user, 'sanctum')->postJson(self::API . '/messaging/confirm', ['receipt' => $fragment['tt_biz_receipt']]);
        $this->assertSame(200, $res->status(), $res->getContent());

        $conn = TikTokBusinessConnection::sole();
        $conn->update(['expires_at' => now()->subMinute()]);

        // Verify should auto-refresh expired token and report available_for_testing in sandbox
        $this->actingAs($user, 'sanctum')->postJson(self::API . '/verify')
            ->assertOk()
            ->assertJsonPath('verified', true)
            ->assertJsonPath('messaging.status', 'available_for_testing');

        $res = $this->actingAs($user, 'sanctum')->postJson(self::API . '/messaging/' . $conn->id . '/sync');
        $this->assertSame(200, $res->status(), $res->getContent());
        $res->assertJsonPath('conversations', 1)
            ->assertJsonPath('messages', 1);

        $this->assertDatabaseHas('social_conversations', [
            'tenant_id' => $user->tenant_id,
            'platform' => 'tiktok_business',
            'platform_conversation_id' => 'conv-99',
        ]);

        $this->actingAs($user, 'sanctum')->postJson(self::API . '/messaging/' . $conn->id . '/send', [
            'conversation_id' => 'conv-99',
            'text' => 'Hi Nadia!',
        ])->assertOk()->assertJsonPath('message_id', 'm-out-1');

        // Incoming webhook with valid HMAC signature
        $webhookBody = json_encode([
            'user_openid' => 'biz-open-1',
            'conversation_id' => 'conv-99',
            'message_id' => 'm-in-2',
            'from_user' => ['open_id' => 'cust-1', 'display_name' => 'Nadia'],
            'text' => ['body' => 'Thanks!'],
        ]);
        $sig = hash_hmac('sha256', $webhookBody, 'wh-secret');

        $this->postJson(self::API . '/webhook/messaging', json_decode($webhookBody, true), ['X-TikTok-Signature' => $sig])
            ->assertOk()
            ->assertJsonPath('processed', true);

        $this->assertSame(3, SocialMessage::count());
    }

    public function test_lead_gen_forms_test_leads_and_webhook_deduplication(): void
    {
        $user = $this->user();
        $conn = TikTokBusinessConnection::create([
            'tenant_id' => $user->tenant_id,
            'connection_type' => 'advertiser',
            'account_id' => 'adv-200',
            'name' => 'Sandbox Advertiser',
            'access_token' => 'adv-token',
            'advertiser_ids' => ['adv-200'],
            'status' => 'connected',
        ]);

        \App\Models\TikTokBusinessUrlProperty::create([
            'tenant_id' => $user->tenant_id,
            'tiktok_business_connection_id' => $conn->id,
            'business_id' => $conn->account_id,
            'host' => 'cdn.example.test',
            'property_type' => 1,
            'status' => 'verified',
            'verified_at' => now(),
        ]);

        Http::fake([
            'business-api.tiktok.com/open_api/v1.3/page/get/*' => Http::response([
                'code' => 0,
                'data' => ['list' => [['page_id' => 'form-1', 'title' => 'Demo Request Form', 'status' => 'ACTIVE']]],
            ]),
            'business-api.tiktok.com/open_api/v1.3/page/lead/mock/create/' => Http::response([
                'code' => 0,
                'data' => [
                    'lead_id' => 'lead-test-1',
                    'field_data' => [
                        ['field_name' => 'full_name', 'field_value' => 'Sara Test'],
                        ['field_name' => 'email', 'field_value' => 'sara@example.com'],
                    ],
                ],
            ]),
            'business-api.tiktok.com/open_api/v1.3/page/lead/mock/get/*' => Http::response([
                'code' => 0,
                'data' => ['list' => [[
                    'lead_id' => 'lead-test-1',
                    'field_data' => [['field_name' => 'email', 'field_value' => 'sara@example.com']],
                ]]],
            ]),
        ]);

        $res = $this->actingAs($user, 'sanctum')->postJson(self::API . '/leads/' . $conn->id . '/forms/sync');
        $this->assertSame(200, $res->status(), $res->getContent());
        $res->assertJsonPath('synced', 1);

        $form = TikTokLeadForm::sole();

        $res = $this->actingAs($user, 'sanctum')->postJson(self::API . '/leads/forms/' . $form->id . '/test-lead', ['lead_data' => []]);
        $this->assertSame(200, $res->status(), $res->getContent());
        $res->assertJsonPath('created', true);

        // Pulling same lead again deduplicates
        $this->actingAs($user, 'sanctum')->postJson(self::API . '/leads/forms/' . $form->id . '/sync')
            ->assertOk()->assertJsonPath('duplicates', 1)->assertJsonPath('created', 0);

        $this->assertSame(1, TikTokLeadSubmission::count());
        $this->assertSame(1, Contact::where('tenant_id', $user->tenant_id)->where('email', 'sara@example.com')->count());
    }

    public function test_accounts_api_oauth_profile_refresh_verify_and_tenant_isolation(): void
    {
        $tenantA = $this->user();
        $tenantB = $this->user();

        Http::fake([
            'business-api.tiktok.com/open_api/v1.3/tt_user/oauth2/token/' => Http::sequence()
                ->push(['code' => 0, 'data' => [
                    'access_token' => 'acc-token-1',
                    'refresh_token' => 'acc-refresh-1',
                    'expires_in' => 3600,
                    'open_id' => 'tt-biz-open-1',
                    'scope' => 'user.info.basic,user.info.profile,user.info.stats,video.list,comment.list,comment.list.manage,video.publish',
                ]])
                ->push(['code' => 0, 'data' => [
                    'access_token' => 'acc-token-2',
                    'refresh_token' => 'acc-refresh-2',
                    'expires_in' => 3600,
                ]]),
            'business-api.tiktok.com/open_api/v1.3/business/get/*' => Http::response([
                'code' => 0,
                'data' => [
                    'display_name' => 'ThrobTech Official',
                    'username' => 'throbtech_hq',
                    'profile_image' => 'https://cdn.example.test/avatar.jpg',
                    'followers_count' => 1240,
                ],
            ]),
        ]);

        $url = $this->actingAs($tenantA, 'sanctum')->postJson(self::API . '/accounts/connect')->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $callback = $this->get(self::API . '/accounts/callback?state=' . $query['state'] . '&code=acc-code-1')->assertRedirect();
        parse_str(parse_url($callback->headers->get('Location'), PHP_URL_FRAGMENT), $fragment);

        $this->actingAs($tenantA, 'sanctum')->postJson(self::API . '/accounts/confirm', ['receipt' => $fragment['tt_biz_receipt']])
            ->assertOk()
            ->assertJsonPath('connection.name', 'ThrobTech Official')
            ->assertJsonPath('connection.username', 'throbtech_hq')
            ->assertJsonPath('connection.avatar_url', 'https://cdn.example.test/avatar.jpg');

        $conn = TikTokBusinessConnection::where('connection_type', 'accounts_api')->sole();
        $this->assertSame('acc-token-1', $conn->access_token);
        $this->assertNotSame('acc-token-1', $conn->getRawOriginal('access_token'));

        // Tenant B cannot access Tenant A's connection
        $this->actingAs($tenantB, 'sanctum')->getJson(self::API . '/accounts/' . $conn->id . '/insights')
            ->assertNotFound();

        // Expired token auto-refreshes during verify
        $conn->update(['expires_at' => now()->subMinute()]);
        $this->actingAs($tenantA, 'sanctum')->postJson(self::API . '/verify')
            ->assertOk()
            ->assertJsonPath('accounts_api.status', 'connected');

        $this->assertSame('acc-token-2', $conn->fresh()->access_token);
    }

    public function test_accounts_api_insights_videos_comments_and_moderation(): void
    {
        $user = $this->user();
        $conn = TikTokBusinessConnection::create([
            'tenant_id' => $user->tenant_id,
            'connection_type' => 'accounts_api',
            'account_id' => 'tt-biz-open-2',
            'name' => 'ThrobTech Studio',
            'username' => 'throbstudio',
            'access_token' => 'acc-live-token',
            'refresh_token' => 'acc-live-refresh',
            'expires_at' => now()->addHour(),
            'granted_scopes' => ['user.info.stats', 'video.list', 'comment.list', 'comment.list.manage', 'video.publish'],
            'status' => 'connected',
        ]);

        \App\Models\TikTokBusinessUrlProperty::create([
            'tenant_id' => $user->tenant_id,
            'tiktok_business_connection_id' => $conn->id,
            'business_id' => $conn->account_id,
            'host' => 'cdn.example.test',
            'property_type' => 1,
            'status' => 'verified',
            'verified_at' => now(),
        ]);

        Http::fake([
            'business-api.tiktok.com/open_api/v1.3/business/get/*' => Http::response([
                'code' => 0,
                'data' => [
                    'display_name' => 'ThrobTech Studio',
                    'username' => 'throbstudio',
                    'followers_count' => 850,
                    'metrics' => [[
                        'date' => now()->toDateString(),
                        'video_views' => 4200,
                        'likes' => 310,
                        'comments' => 24,
                        'shares' => 15,
                        'profile_views' => 190,
                    ]],
                ],
            ]),
            'business-api.tiktok.com/open_api/v1.3/business/video/list/*' => Http::response([
                'code' => 0,
                'data' => [
                    'videos' => [[
                        'item_id' => 'vid-101',
                        'caption' => 'Launch Day',
                        'video_views' => 4200,
                        'likes' => 310,
                        'comments' => 24,
                        'shares' => 15,
                    ]],
                    'cursor' => 'next-1',
                    'has_more' => true,
                ],
            ]),
            'business-api.tiktok.com/open_api/v1.3/business/comment/list/*' => Http::response([
                'code' => 0,
                'data' => [
                    'comments' => [[
                        'comment_id' => 'c-501',
                        'user_id' => 'u-9',
                        'display_name' => 'Lina',
                        'text' => 'Looks awesome!',
                        'create_time' => now()->timestamp,
                    ]],
                    'has_more' => false,
                ],
            ]),
            'business-api.tiktok.com/open_api/v1.3/business/comment/reply/create/' => Http::response([
                'code' => 0,
                'data' => ['comment_id' => 'c-reply-1'],
            ]),
            'business-api.tiktok.com/open_api/v1.3/business/comment/hide/' => Http::response([
                'code' => 0,
                'data' => [],
            ]),
        ]);

        $this->actingAs($user, 'sanctum')->getJson(self::API . '/accounts/' . $conn->id . '/insights')
            ->assertOk()
            ->assertJsonPath('profile.followers_count', 850);

        $this->actingAs($user, 'sanctum')->getJson(self::API . '/accounts/' . $conn->id . '/videos')
            ->assertOk()
            ->assertJsonPath('videos.0.item_id', 'vid-101')
            ->assertJsonPath('has_more', true);

        $this->actingAs($user, 'sanctum')->postJson(self::API . '/accounts/' . $conn->id . '/analytics/sync')
            ->assertOk()
            ->assertJsonPath('synced_days', 1);

        $this->assertSame(1, SocialAnalytic::where('tenant_id', $user->tenant_id)->where('platform', 'tiktok_business')->count());

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/social/analytics?platform=tiktok_business')
            ->assertOk()
            ->assertJsonPath('data.platforms.tiktok.views', 4200);

        $this->actingAs($user, 'sanctum')->postJson(self::API . '/accounts/' . $conn->id . '/comments/sync', ['video_id' => 'vid-101'])
            ->assertOk()
            ->assertJsonPath('synced', 1);

        $comment = SocialComment::where('tenant_id', $user->tenant_id)->where('comment_id', 'c-501')->sole();

        // Reply + duplicate reply guard
        $this->actingAs($user, 'sanctum')->postJson(self::API . '/accounts/comments/' . $comment->id . '/reply', ['text' => 'Thank you!'])
            ->assertOk()
            ->assertJsonPath('duplicate', false);
        $this->actingAs($user, 'sanctum')->postJson(self::API . '/accounts/comments/' . $comment->id . '/reply', ['text' => 'Thank you!'])
            ->assertOk()
            ->assertJsonPath('duplicate', true);

        // Hide comment moderation
        $this->actingAs($user, 'sanctum')->postJson(self::API . '/accounts/comments/' . $comment->id . '/moderate', ['action' => 'hide'])
            ->assertOk()
            ->assertJsonPath('status', 'HIDDEN');
    }

    public function test_accounts_api_video_publishing_and_calendar_integration(): void
    {
        $user = $this->user();
        $conn = TikTokBusinessConnection::create([
            'tenant_id' => $user->tenant_id,
            'connection_type' => 'accounts_api',
            'account_id' => 'tt-biz-open-3',
            'name' => 'ThrobTech Publisher',
            'username' => 'throbpub',
            'access_token' => 'acc-pub-token',
            'expires_at' => now()->addHour(),
            'granted_scopes' => ['video.publish'],
            'status' => 'connected',
        ]);

        \App\Models\TikTokBusinessUrlProperty::create([
            'tenant_id' => $user->tenant_id,
            'tiktok_business_connection_id' => $conn->id,
            'business_id' => $conn->account_id,
            'host' => 'cdn.example.test',
            'property_type' => 1,
            'status' => 'verified',
            'verified_at' => now(),
        ]);

        Http::fake([
            'business-api.tiktok.com/open_api/v1.3/business/video/publish/' => Http::response([
                'code' => 0,
                'data' => ['item_id' => 'tt-item-777', 'share_id' => 'tt-share-777'],
            ]),
        ]);

        // Missing video must be rejected with 422
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/social/posts', [
            'content' => 'Caption only',
            'account_ids' => [],
            'tiktok_business_connection_ids' => [$conn->id],
        ])->assertStatus(422);

        // Publish now with video executes SocialPublishService via sync queue
        $res = $this->actingAs($user, 'sanctum')->postJson('/api/v1/social/posts', [
            'content' => 'Scheduled TikTok Launch #throbtech',
            'account_ids' => [],
            'tiktok_business_connection_ids' => [$conn->id],
            'publish_now' => true,
            'media' => [[
                'url' => 'https://cdn.example.test/launch.mp4',
                'filename' => 'launch.mp4',
                'media_type' => 'video',
                'mime_type' => 'video/mp4',
                'file_size' => 1024000,
            ]],
        ])->assertStatus(201);

        $target = SocialPostTarget::where('tenant_id', $user->tenant_id)->where('platform', 'tiktok_business')->sole();
        $this->assertSame('published', $target->status);
        $this->assertSame('tt-item-777', $target->platform_post_id);

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/social/posts/calendar?platform=tiktok_business&start_date=' . now()->subDay()->toDateString() . '&end_date=' . now()->addDay()->toDateString())
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_tiktok_posts_overview_merges_local_and_api_posts_with_tenant_isolation_and_refresh(): void
    {
        $tenantA = $this->user();
        $tenantB = $this->user();

        $loginConn = TikTokConnection::create([
            'tenant_id' => $tenantA->tenant_id,
            'account_id' => 'open-a',
            'name' => 'Creator A',
            'access_token' => 'tok-a',
            'expires_at' => now()->addHour(),
            'granted_scopes' => ['user.info.basic', 'video.upload', 'video.publish'],
            'status' => 'connected',
        ]);

        TikTokPost::create([
            'tenant_id' => $tenantA->tenant_id,
            'connection_id' => $loginConn->id,
            'request_id' => '11111111-1111-4111-8111-111111111111',
            'workflow' => 'direct',
            'status' => 'published',
            'video_size' => 1024,
            'publish_id' => 'pub-1',
            'settings' => ['caption' => 'Coffee Shop Promotion', 'privacy' => 'SELF_ONLY', 'duration' => 24],
        ]);
        TikTokPost::create([
            'tenant_id' => $tenantA->tenant_id,
            'connection_id' => $loginConn->id,
            'request_id' => '22222222-2222-4222-8222-222222222222',
            'workflow' => 'draft',
            'status' => 'draft_delivered',
            'video_size' => 2048,
            'settings' => ['caption' => 'Business Intro Draft'],
        ]);
        TikTokPost::create([
            'tenant_id' => $tenantA->tenant_id,
            'connection_id' => $loginConn->id,
            'request_id' => '33333333-3333-4333-8333-333333333333',
            'workflow' => 'direct',
            'status' => 'failed',
            'video_size' => 512,
            'message' => 'TikTok denied access.',
            'settings' => ['caption' => 'Product Demo'],
        ]);

        $scheduledPost = SocialPost::create([
            'tenant_id' => $tenantA->tenant_id,
            'user_id' => $tenantA->id,
            'content' => 'Travel Vlog Scheduled',
            'status' => 'scheduled',
            'scheduled_at' => now()->addDay(),
        ]);
        SocialPostTarget::create([
            'tenant_id' => $tenantA->tenant_id,
            'post_id' => $scheduledPost->id,
            'social_account_id' => null,
            'platform' => 'tiktok',
            'status' => 'pending',
            'metadata' => ['tiktok_connection_id' => $loginConn->id, 'account_name' => 'Creator A'],
        ]);

        TikTokBusinessConnection::create([
            'tenant_id' => $tenantA->tenant_id,
            'connection_type' => 'accounts_api',
            'account_id' => 'biz-open-a',
            'name' => 'Biz A',
            'username' => 'biza_official',
            'access_token' => 'biz-tok-a',
            'expires_at' => now()->addHour(),
            'granted_scopes' => ['video.list'],
            'status' => 'connected',
        ]);

        Http::fake([
            'business-api.tiktok.com/open_api/v1.3/business/video/list/*' => Http::response([
                'code' => 0,
                'data' => [
                    'videos' => [[
                        'item_id' => 'api-vid-99',
                        'caption' => 'Fitness Tips from API',
                        'thumbnail_url' => 'https://cdn.example.test/thumb.jpg',
                        'video_views' => 8942,
                        'likes' => 821,
                        'comments' => 76,
                        'shares' => 43,
                        'create_time' => now()->timestamp,
                    ]],
                ],
            ]),
        ]);

        $this->actingAs($tenantA, 'sanctum')->getJson('/api/v1/social/tiktok/posts/overview')
            ->assertOk()
            ->assertJsonPath('summary.total', 5)
            ->assertJsonPath('summary.published_via_throbtech', 1)
            ->assertJsonPath('summary.drafts', 1)
            ->assertJsonPath('summary.scheduled', 1)
            ->assertJsonPath('summary.failed', 1)
            ->assertJsonPath('api_status.available', true)
            ->assertJsonCount(5, 'posts');

        // Filter by source & search
        $this->actingAs($tenantA, 'sanctum')->getJson('/api/v1/social/tiktok/posts/overview?source=tiktok_api&search=Fitness')
            ->assertOk()
            ->assertJsonCount(1, 'posts')
            ->assertJsonPath('posts.0.metrics.views', 8942);

        // Tenant B isolation
        $this->actingAs($tenantB, 'sanctum')->getJson('/api/v1/social/tiktok/posts/overview')
            ->assertOk()
            ->assertJsonPath('summary.total', 0)
            ->assertJsonCount(0, 'posts');

        // Refresh endpoint clears cache and returns updated overview
        $this->actingAs($tenantA, 'sanctum')->postJson('/api/v1/social/tiktok/posts/refresh')
            ->assertOk()
            ->assertJsonPath('summary.total', 5);
    }

    public function test_unified_social_posts_overview_supports_all_platforms_filters_deduplication_and_tenant_isolation(): void
    {
        $tenantA = $this->user();
        $tenantB = $this->user();

        $fbAcc = SocialAccount::create([
            'tenant_id' => $tenantA->tenant_id,
            'platform' => 'facebook',
            'account_id' => 'fb-page-1',
            'name' => 'ThrobTech FB',
            'access_token' => 'fb-tok-1',
            'is_active' => true,
        ]);
        $igAcc = SocialAccount::create([
            'tenant_id' => $tenantA->tenant_id,
            'platform' => 'instagram',
            'account_id' => 'ig-acc-1',
            'name' => 'ThrobTech IG',
            'access_token' => 'ig-tok-1',
            'is_active' => true,
        ]);
        $ttAcc = TikTokConnection::create([
            'tenant_id' => $tenantA->tenant_id,
            'account_id' => 'tt-open-u1',
            'name' => 'ThrobTech TT',
            'access_token' => 'tt-tok-u1',
            'expires_at' => now()->addHour(),
            'granted_scopes' => ['user.info.basic', 'video.upload'],
            'status' => 'connected',
        ]);

        // Local published FB post (same ID returned by Meta API -> must deduplicate!)
        $fbPost = SocialPost::create([
            'tenant_id' => $tenantA->tenant_id,
            'user_id' => $tenantA->id,
            'content' => 'Meta Launch Post',
            'status' => 'published',
            'published_at' => now(),
        ]);
        SocialPostTarget::create([
            'tenant_id' => $tenantA->tenant_id,
            'post_id' => $fbPost->id,
            'social_account_id' => $fbAcc->id,
            'platform' => 'facebook',
            'status' => 'published',
            'platform_post_id' => 'fb-post-1',
            'published_at' => now(),
            'metrics' => ['likes' => 15, 'comments' => 3, 'shares' => 2],
        ]);

        // Local IG draft
        $igDraft = SocialPost::create([
            'tenant_id' => $tenantA->tenant_id,
            'user_id' => $tenantA->id,
            'content' => 'IG Carousel Draft',
            'status' => 'draft',
        ]);
        SocialPostTarget::create([
            'tenant_id' => $tenantA->tenant_id,
            'post_id' => $igDraft->id,
            'social_account_id' => $igAcc->id,
            'platform' => 'instagram',
            'status' => 'pending',
        ]);

        // Local TikTok draft
        TikTokPost::create([
            'tenant_id' => $tenantA->tenant_id,
            'connection_id' => $ttAcc->id,
            'request_id' => '44444444-4444-4444-8444-444444444444',
            'workflow' => 'draft',
            'status' => 'draft_delivered',
            'video_size' => 1024,
            'settings' => ['caption' => 'TikTok Unified Draft'],
        ]);

        Http::fake([
            'graph.facebook.com/v21.0/fb-page-1/posts*' => Http::response([
                'data' => [
                    ['id' => 'fb-post-1', 'message' => 'Meta Launch Post', 'created_time' => now()->toIso8601String()],
                    ['id' => 'fb-post-2', 'message' => 'Older FB API Post', 'created_time' => now()->subDay()->toIso8601String()],
                ],
            ]),
            'graph.facebook.com/v21.0/ig-acc-1/media*' => Http::response([
                'data' => [
                    ['id' => 'ig-media-1', 'caption' => 'IG Reel from API', 'media_type' => 'VIDEO', 'timestamp' => now()->toIso8601String(), 'like_count' => 44, 'comments_count' => 5],
                ],
            ]),
        ]);

        // Total = 1 FB local + 1 FB API (fb-post-1 deduplicated!) + 1 IG draft + 1 IG API + 1 TT draft = 5
        $this->actingAs($tenantA, 'sanctum')->getJson('/api/v1/social/posts/overview')
            ->assertOk()
            ->assertJsonPath('platform_counts.all', 5)
            ->assertJsonPath('platform_counts.facebook', 2)
            ->assertJsonPath('platform_counts.instagram', 2)
            ->assertJsonPath('platform_counts.tiktok', 1)
            ->assertJsonPath('summary.published', 3)
            ->assertJsonPath('summary.drafts', 2);

        // Platform + status + pagination filters
        $this->actingAs($tenantA, 'sanctum')->getJson('/api/v1/social/posts/overview?platform=instagram&status=published&per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('posts.0.platform_post_id', 'ig-media-1')
            ->assertJsonPath('posts.0.metrics.likes', 44);

        // Tenant B isolation
        $this->actingAs($tenantB, 'sanctum')->getJson('/api/v1/social/posts/overview')
            ->assertOk()
            ->assertJsonPath('platform_counts.all', 0)
            ->assertJsonCount(0, 'posts');
    }

    public function test_accounts_api_publish_validates_https_url_and_logs_pull_from_url_error_without_leaking_token(): void
    {
        $user = $this->user();
        $secretToken = 'super-secret-tt-access-token-123';

        $conn = TikTokBusinessConnection::create([
            'tenant_id' => $user->tenant_id,
            'connection_type' => 'accounts_api',
            'account_id' => 'tt-biz-pub-1',
            'name' => 'ThrobTech',
            'access_token' => $secretToken,
            'granted_scopes' => ['video.publish'],
            'status' => 'connected',
        ]);

        \App\Models\TikTokBusinessUrlProperty::create([
            'tenant_id' => $user->tenant_id,
            'tiktok_business_connection_id' => $conn->id,
            'business_id' => $conn->account_id,
            'host' => 'cdn.example.test',
            'property_type' => 1,
            'status' => 'verified',
            'verified_at' => now(),
        ]);

        // Rejects non-HTTPS or localhost media URLs before calling TikTok
        $this->actingAs($user, 'sanctum')->postJson(self::API . '/accounts/' . $conn->id . '/publish/video', [
            'video_url' => 'http://localhost/storage/social/test.mp4',
            'caption' => 'Test',
        ])->assertStatus(422);

        \App\Models\TikTokBusinessUrlProperty::create([
            'tenant_id' => $user->tenant_id,
            'tiktok_business_connection_id' => $conn->id,
            'business_id' => $conn->account_id,
            'host' => 'crm.throbtech.com',
            'property_type' => 1,
            'status' => 'verified',
            'verified_at' => now(),
        ]);

        Http::fake([
            'business-api.tiktok.com/open_api/v1.3/business/video/publish/*' => Http::response([
                'code' => 40002,
                'message' => 'Please review our URL ownership verification rules at https://developers.tiktok.com/doc/content-posting-api-media-transfer-guide/#pull_from_url.',
                'request_id' => '20261221173000ABCDEF',
            ], 400),
        ]);

        \Illuminate\Support\Facades\Log::spy();

        $res = $this->actingAs($user, 'sanctum')->postJson(self::API . '/accounts/' . $conn->id . '/publish/video', [
            'video_url' => 'https://crm.throbtech.com/storage/social/1/2026/12/demo.mp4',
            'caption' => 'Launch video',
        ]);

        $res->assertStatus(400);
        $this->assertStringContainsString('crm.throbtech.com', $res->json('message'));

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(function (string $msg, array $ctx) use ($secretToken): bool {
                $serialized = json_encode($ctx);
                return $msg === '[TikTokAccountsApi] API error'
                    && ($ctx['transfer_method'] ?? null) === 'PULL_FROM_URL'
                    && ($ctx['media_host'] ?? null) === 'crm.throbtech.com'
                    && ($ctx['request_id'] ?? null) === '20261221173000ABCDEF'
                    && ($ctx['tiktok_code'] ?? null) === 40002
                    && !str_contains((string) $serialized, $secretToken);
            });
    }

    public function test_url_property_add_verify_list_and_per_account_publish_guard(): void
    {
        $userA = $this->user();
        $userB = $this->user();

        $connA = TikTokBusinessConnection::create([
            'tenant_id' => $userA->tenant_id,
            'connection_type' => 'accounts_api',
            'account_id' => 'tt-biz-a',
            'name' => 'Account A',
            'access_token' => 'token-a',
            'granted_scopes' => ['video.publish'],
            'status' => 'connected',
        ]);

        $connB = TikTokBusinessConnection::create([
            'tenant_id' => $userB->tenant_id,
            'connection_type' => 'accounts_api',
            'account_id' => 'tt-biz-b',
            'name' => 'Account B',
            'access_token' => 'token-b',
            'granted_scopes' => ['video.publish'],
            'status' => 'connected',
        ]);

        // Unverified account A is blocked before calling /business/video/publish/
        $this->actingAs($userA, 'sanctum')->postJson(self::API . '/accounts/' . $connA->id . '/publish/video', [
            'video_url' => 'https://crm.throbtech.com/storage/social/1/demo.mp4',
            'caption' => 'Blocked until verified',
        ])->assertStatus(422);

        Http::fake([
            'business-api.tiktok.com/open_api/v1.3/business/property/add/*' => Http::response([
                'code' => 0,
                'request_id' => 'req-add-1',
                'data' => [
                    'property_id' => 'prop-123',
                    'url' => 'crm.throbtech.com',
                    'property_type' => 1,
                    'property_status' => 0,
                    'signature' => 'tiktok-developers-site-verification=abc123xyz',
                ],
            ]),
            'business-api.tiktok.com/open_api/v1.3/business/property/verify/*' => Http::sequence()
                ->push([
                    'code' => 0,
                    'request_id' => 'req-verify-fail',
                    'data' => [
                        'property_id' => 'prop-123',
                        'url' => 'crm.throbtech.com',
                        'property_status' => 2,
                        'fail_reason' => 'DNS TXT record not found yet.',
                    ],
                ])
                ->push([
                    'code' => 0,
                    'request_id' => 'req-verify-ok',
                    'data' => [
                        'property_id' => 'prop-123',
                        'url' => 'crm.throbtech.com',
                        'property_status' => 1,
                    ],
                ]),
            'business-api.tiktok.com/open_api/v1.3/business/property/list/*' => Http::response([
                'code' => 0,
                'request_id' => 'req-list-1',
                'data' => [
                    'url_properties' => [[
                        'property_id' => 'prop-123',
                        'property_type' => 1,
                        'url' => 'crm.throbtech.com',
                        'property_status' => 1,
                    ]],
                ],
            ]),
            'business-api.tiktok.com/open_api/v1.3/business/video/publish/*' => Http::response([
                'code' => 0,
                'data' => ['share_id' => 'pub-ok-1'],
            ]),
        ]);

        // 1. Add property -> pending + signature encrypted at rest
        $addRes = $this->actingAs($userA, 'sanctum')
            ->postJson(self::API . '/accounts/' . $connA->id . '/url-properties/add', ['host' => 'crm.throbtech.com'])
            ->assertOk()
            ->assertJsonPath('property.status', 'pending')
            ->assertJsonPath('property.dns_record.value', 'tiktok-developers-site-verification=abc123xyz');

        $propModel = \App\Models\TikTokBusinessUrlProperty::sole();
        $this->assertNotSame('tiktok-developers-site-verification=abc123xyz', $propModel->getRawOriginal('signature'));

        // 2. Verify fails first (DNS not propagated)
        $this->actingAs($userA, 'sanctum')
            ->postJson(self::API . '/accounts/' . $connA->id . '/url-properties/verify', ['host' => 'crm.throbtech.com'])
            ->assertOk()
            ->assertJsonPath('property.status', 'failed');

        // 3. Verify succeeds after DNS propagates
        $this->actingAs($userA, 'sanctum')
            ->postJson(self::API . '/accounts/' . $connA->id . '/url-properties/verify', ['host' => 'crm.throbtech.com'])
            ->assertOk()
            ->assertJsonPath('property.status', 'verified');

        // 4. List sync returns verified property
        $this->actingAs($userA, 'sanctum')
            ->getJson(self::API . '/accounts/' . $connA->id . '/url-properties?sync=1')
            ->assertOk()
            ->assertJsonPath('properties.0.status', 'verified');

        // 5. Account A can now publish to crm.throbtech.com, but NOT to an unverified host
        $this->actingAs($userA, 'sanctum')->postJson(self::API . '/accounts/' . $connA->id . '/publish/video', [
            'video_url' => 'https://crm.throbtech.com/storage/social/1/demo.mp4',
            'caption' => 'Allowed now',
        ])->assertOk()->assertJsonPath('data.share_id', 'pub-ok-1');

        $this->actingAs($userA, 'sanctum')->postJson(self::API . '/accounts/' . $connA->id . '/publish/video', [
            'video_url' => 'https://other-cdn.example.com/demo.mp4',
            'caption' => 'Unverified host',
        ])->assertStatus(422);

        // 6. Account B (different tenant/account) is STILL blocked because verification is per-account
        $this->actingAs($userB, 'sanctum')->postJson(self::API . '/accounts/' . $connB->id . '/publish/video', [
            'video_url' => 'https://crm.throbtech.com/storage/social/2/demo.mp4',
            'caption' => 'Must not inherit Account A verification',
        ])->assertStatus(422);
    }

    public function test_unified_tiktok_lead_deduplication_attribution_dm_comment_ai_and_dashboard(): void
    {
        $userA = $this->user();
        $userB = $this->user();

        $advConn = TikTokBusinessConnection::create([
            'tenant_id' => $userA->tenant_id,
            'connection_type' => 'advertiser',
            'account_id' => 'adv-101',
            'name' => 'ThrobTech Ads',
            'access_token' => 'adv-tok',
            'advertiser_ids' => ['adv-101'],
            'granted_scopes' => ['18000000', '12000000', '6'],
            'status' => 'connected',
        ]);

        $msgConn = TikTokBusinessConnection::create([
            'tenant_id' => $userA->tenant_id,
            'connection_type' => 'messaging_account',
            'account_id' => 'biz-msg-1',
            'name' => 'ThrobTech Messaging',
            'access_token' => 'msg-tok',
            'granted_scopes' => ['user.info.basic', 'im.message.read', 'im.message.send'],
            'status' => 'connected',
        ]);

        $form = TikTokLeadForm::create([
            'tenant_id' => $userA->tenant_id,
            'tiktok_business_connection_id' => $advConn->id,
            'advertiser_id' => 'adv-101',
            'page_id' => 'page-999',
            'name' => 'CRM Demo Form',
            'status' => 'active',
        ]);

        config(['services.tiktok_business.sandbox' => false]);

        Http::fake([
            'business-api.tiktok.com/open_api/v1.3/lead/get/*' => Http::response([
                'code' => 0,
                'data' => [
                    'list' => [[
                        'lead_id' => 'tt-lead-form-1',
                        'campaign_id' => 'camp-1',
                        'campaign_name' => 'Q4 Lead Gen',
                        'adgroup_id' => 'ag-1',
                        'ad_id' => 'ad-1',
                        'ad_name' => 'CRM Video Ad',
                        'field_data' => [
                            ['field_name' => 'full_name', 'field_value' => 'Amina Ali'],
                            ['field_name' => 'email', 'field_value' => 'Amina@Example.com'],
                            ['field_name' => 'phone_number', 'field_value' => '+966 50 123 4567'],
                            ['field_name' => 'city', 'field_value' => 'Riyadh'],
                            ['field_name' => 'company_size', 'field_value' => '25-50'],
                        ],
                    ]],
                    'page_info' => ['total_page' => 1],
                ],
            ]),
        ]);

        // 1. Paginated Instant Form sync + AI qualification + attribution
        $this->actingAs($userA, 'sanctum')
            ->postJson(self::API . '/leads/forms/' . $form->id . '/sync')
            ->assertOk()
            ->assertJsonPath('created', 1);

        $formLead = TikTokLeadSubmission::where('lead_id', 'tt-lead-form-1')->sole();
        $this->assertSame('TikTok → Instant Form', $formLead->lead_source);
        $this->assertSame('Q4 Lead Gen', $formLead->campaign_name);
        $this->assertSame('Riyadh', $formLead->city);
        $this->assertSame('25-50', $formLead->custom_fields['company_size'] ?? null);
        $this->assertGreaterThanOrEqual(70, (int) $formLead->ai_score);

        // 2. Messaging Ad DM webhook -> captures lead & links to existing Contact by normalized phone
        $dmPayload = [
            'user_openid' => 'biz-msg-1',
            'content' => [
                'conversation_id' => 'conv-ad-1',
                'message_id' => 'msg-ad-1',
                'from_user' => ['open_id' => 'tt-user-55', 'display_name' => 'Amina Ali'],
                'text' => ['body' => 'Hi, interested in pricing for +966 50 123 4567'],
                'referral' => ['source' => 'AD', 'ad_id' => 'ad-88', 'campaign_id' => 'camp-88', 'campaign_name' => 'TikTok Msg Ads'],
            ],
        ];
        $dmRaw = json_encode($dmPayload);
        $dmSig = hash_hmac('sha256', $dmRaw, 'wh-secret');

        $this->postJson('/api/v1/social/tiktok-business/webhook/messaging', $dmPayload, ['X-TikTok-Signature' => $dmSig])
            ->assertOk()
            ->assertJsonPath('processed', true);

        // Replay is ignored
        $this->postJson('/api/v1/social/tiktok-business/webhook/messaging', $dmPayload, ['X-TikTok-Signature' => $dmSig])
            ->assertOk()
            ->assertJsonPath('duplicate', true);

        $msgLead = TikTokLeadSubmission::where('source_type', 'messaging_ad')->sole();
        $this->assertSame('TikTok Ads → Messaging Ads', $msgLead->lead_source);
        $this->assertSame($formLead->contact_id, $msgLead->contact_id); // Deduplicated to same Contact via phone

        // 3. Comment-to-Lead promotion
        $bizConn = TikTokBusinessConnection::create([
            'tenant_id' => $userA->tenant_id,
            'connection_type' => 'accounts_api',
            'account_id' => 'tt-acc-1',
            'name' => 'ThrobTech',
            'username' => 'throbtech',
            'access_token' => 'acc-tok',
            'granted_scopes' => ['comment.list'],
            'status' => 'connected',
        ]);
        $comment = SocialComment::create([
            'tenant_id' => $userA->tenant_id,
            'platform' => 'tiktok_business',
            'post_id' => 'vid-55',
            'comment_id' => 'cmt-900',
            'commenter_id' => 'tt-commenter-9',
            'commenter_name' => 'Omar',
            'message' => 'Please email me pricing at omar@company.sa',
            'metadata' => ['tiktok_business_connection_id' => $bizConn->id],
        ]);

        $this->actingAs($userA, 'sanctum')
            ->postJson(self::API . '/accounts/comments/' . $comment->id . '/promote-lead')
            ->assertOk()
            ->assertJsonPath('duplicate', false);

        // 4. Dashboard metrics, status/agent update, filtering, and tenant isolation
        $this->actingAs($userA, 'sanctum')
            ->getJson(self::API . '/leads/dashboard')
            ->assertOk()
            ->assertJsonPath('metrics.total', 3)
            ->assertJsonPath('metrics.instant_form', 1)
            ->assertJsonPath('metrics.messaging_ad', 1)
            ->assertJsonPath('metrics.organic', 1);

        $this->actingAs($userA, 'sanctum')
            ->patchJson(self::API . '/leads/submissions/' . $msgLead->id, [
                'lead_status' => 'converted',
                'assigned_user_id' => $userA->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.lead_status', 'converted')
            ->assertJsonPath('data.assigned_user_id', $userA->id);

        $this->actingAs($userA, 'sanctum')
            ->getJson(self::API . '/leads/submissions?source_type=messaging_ad&lead_status=converted')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');

        // Tenant B cannot view or delete Tenant A's lead
        $this->actingAs($userB, 'sanctum')
            ->deleteJson(self::API . '/leads/submissions/' . $msgLead->id)
            ->assertNotFound();

        $this->actingAs($userA, 'sanctum')
            ->deleteJson(self::API . '/leads/submissions/' . $msgLead->id)
            ->assertOk();
    }

    public function test_live_capability_diagnostics_distinguishes_zero_data_missing_permission_and_pending_approval(): void
    {
        $user = $this->user();

        $advConn = TikTokBusinessConnection::create([
            'tenant_id' => $user->tenant_id,
            'connection_type' => 'advertiser',
            'account_id' => 'adv-777',
            'name' => 'Advertiser 777',
            'access_token' => 'adv-token-777',
            'advertiser_ids' => ['adv-777'],
            'granted_scopes' => ['18000000', '12000000', '6'],
            'status' => 'connected',
        ]);

        TikTokBusinessConnection::create([
            'tenant_id' => $user->tenant_id,
            'connection_type' => 'accounts_api',
            'account_id' => 'acc-777',
            'name' => 'THROBTECH',
            'username' => 'throbtech',
            'access_token' => 'acc-token-777',
            'granted_scopes' => ['user.info.basic', 'comment.list'],
            'status' => 'connected',
        ]);

        Http::fake([
            'business-api.tiktok.com/open_api/v1.3/page/get/*' => Http::response([
                'code' => 0,
                'request_id' => 'req-page-zero',
                'data' => [
                    'list' => [],
                    'page_info' => ['total_number' => 0, 'total_page' => 1],
                ],
            ]),
            'business-api.tiktok.com/open_api/v1.3/business/video/list/*' => Http::response([
                'code' => 40001,
                'message' => 'The user did not authorize the scope required for completing this request.',
                'request_id' => 'req-vid-40001',
            ], 403),
        ]);

        $res = $this->actingAs($user, 'sanctum')
            ->getJson(self::API . '/leads/dashboard?live=1')
            ->assertOk();

        $caps = collect($res->json('capabilities'))->keyBy('feature');
        $this->assertSame('zero_available_data', $caps['Instant Lead Generation Forms']['api_access']);
        $this->assertSame('req-page-zero', $caps['Instant Lead Generation Forms']['request_id']);
        $this->assertSame('pending_app_approval', $caps['TikTok Direct Messages & Messaging Ads']['api_access']);
        $this->assertSame('permission_missing', $caps['Comment-to-Lead Inquiry Capture']['api_access']);
        $this->assertSame(40001, $caps['Comment-to-Lead Inquiry Capture']['api_code']);
        $this->assertSame('req-vid-40001', $caps['Comment-to-Lead Inquiry Capture']['request_id']);

        $this->actingAs($user, 'sanctum')
            ->postJson(self::API . '/leads/' . $advConn->id . '/forms/sync')
            ->assertOk()
            ->assertJsonPath('synced', 0)
            ->assertJsonPath('status', 'zero_available_data');
    }

    public function test_lead_pipeline_diagnostics_discovers_library_forms_region_header_and_logs_safely(): void
    {
        $user = $this->user();
        $secretToken = 'secret-adv-token-xyz';

        $advConn = TikTokBusinessConnection::create([
            'tenant_id' => $user->tenant_id,
            'connection_type' => 'advertiser',
            'account_id' => 'adv-eu-1',
            'name' => 'EU Advertiser',
            'access_token' => $secretToken,
            'advertiser_ids' => ['adv-eu-1'],
            'granted_scopes' => ['18000000', '12000000', '6'],
            'status' => 'connected',
        ]);

        config(['services.tiktok_business.sandbox' => false]);

        Http::fake([
            'business-api.tiktok.com/open_api/v1.3/oauth2/advertiser/get/*' => Http::response([
                'code' => 0,
                'data' => ['list' => [['advertiser_id' => 'adv-eu-1', 'advertiser_name' => 'EU Advertiser']]],
            ]),
            'business-api.tiktok.com/open_api/v1.3/advertiser/info/*' => Http::response([
                'code' => 0,
                'data' => ['list' => [['advertiser_id' => 'adv-eu-1', 'role' => 'ADMIN', 'country' => 'DE']]],
            ]),
            'business-api.tiktok.com/open_api/v1.3/page/library/get/*' => Http::response([
                'code' => 0,
                'data' => ['list' => [['library_id' => 'lib-900', 'name' => 'BC Lead Library']]],
            ]),
            'business-api.tiktok.com/open_api/v1.3/page/get/*' => function (\Illuminate\Http\Client\Request $request) {
                if (($request->data()['library_id'] ?? null) === 'lib-900' && !isset($request->data()['advertiser_id'])) {
                    return Http::response([
                        'code' => 0,
                        'data' => ['list' => [['page_id' => 'form-eu-1', 'title' => 'EU Instant Form']]],
                    ]);
                }
                return Http::response(['code' => 0, 'data' => ['list' => []]]);
            },
            'business-api.tiktok.com/open_api/v1.3/lead/field/get/*' => Http::response([
                'code' => 0,
                'data' => ['list' => [['field_name' => 'email']]],
            ]),
            'business-api.tiktok.com/open_api/v1.3/lead/get/*' => Http::response([
                'code' => 0,
                'data' => [
                    'list' => [[
                        'lead_id' => 'eu-lead-1',
                        'field_data' => [
                            ['field_name' => 'full_name', 'field_value' => 'Lukas Weber'],
                            ['field_name' => 'email', 'field_value' => 'lukas@example.de'],
                        ],
                    ]],
                    'page_info' => ['page' => 1, 'page_size' => 100, 'total_page' => 1, 'total_number' => 1],
                ],
            ]),
            'business-api.tiktok.com/open_api/v1.3/page/lead/task/*' => Http::response([
                'code' => 0,
                'data' => ['list' => []],
            ]),
        ]);

        \Illuminate\Support\Facades\Log::spy();

        $diag = $this->actingAs($user, 'sanctum')
            ->getJson(self::API . '/leads/diagnose?connection_id=' . $advConn->id)
            ->assertOk()
            ->assertJsonPath('diagnostics.ok', true)
            ->assertJsonPath('diagnostics.role', 'ADMIN')
            ->assertJsonPath('diagnostics.region', 'EU')
            ->assertJsonPath('diagnostics.discovered_forms.0.library_id', 'lib-900');

        // Verify Sync Forms discovers the library form, stores library_id + region, and syncs the real EU lead
        $this->actingAs($user, 'sanctum')
            ->postJson(self::API . '/leads/' . $advConn->id . '/forms/sync')
            ->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('leads_synced', 1);

        $form = TikTokLeadForm::where('page_id', 'form-eu-1')->sole();
        $this->assertSame('lib-900', $form->library_id);
        $this->assertSame('EU', $form->region);
        $this->assertSame(1, TikTokLeadSubmission::where('lead_id', 'eu-lead-1')->count());

        Http::assertSent(fn ($req) => str_contains($req->url(), '/lead/get/') && $req->header('x-lead-region') === ['EU']);

        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')
            ->atLeast()
            ->once()
            ->withArgs(function (string $msg, array $ctx) use ($secretToken): bool {
                $serialized = (string) json_encode($ctx);
                return $msg === '[TikTokLeadGen] API request'
                    && !str_contains($serialized, $secretToken)
                    && !str_contains($serialized, 'lukas@example.de');
            });
    }

    public function test_sync_leads_falls_back_when_library_id_and_advertiser_id_fail_together(): void
    {
        $user = $this->user();

        $advConn = TikTokBusinessConnection::create([
            'tenant_id' => $user->tenant_id,
            'connection_type' => 'advertiser',
            'account_id' => '7404096356295557121',
            'name' => 'drhealthclinic',
            'access_token' => 'adv-token-lib-fallback',
            'advertiser_ids' => ['7404096356295557121'],
            'granted_scopes' => ['18000000', '12000000', '6'],
            'status' => 'connected',
        ]);

        $form = TikTokLeadForm::create([
            'tenant_id' => $user->tenant_id,
            'tiktok_business_connection_id' => $advConn->id,
            'advertiser_id' => '7404096356295557121',
            'library_id' => '7721041110919790869',
            'page_id' => 'form-skin-1',
            'name' => 'قسم البشرة',
            'status' => 'active',
        ]);

        config(['services.tiktok_business.sandbox' => false]);

        Http::fake([
            'business-api.tiktok.com/open_api/v1.3/advertiser/info/*' => Http::response([
                'code' => 0,
                'data' => ['list' => [['advertiser_id' => '7404096356295557121', 'role' => 'ADMIN', 'country' => 'SA']]],
            ]),
            'business-api.tiktok.com/open_api/v1.3/lead/get/*' => function (\Illuminate\Http\Client\Request $request) {
                $data = $request->data();
                if (!empty($data['advertiser_id']) && !empty($data['library_id'])) {
                    return Http::response([
                        'code' => 40002,
                        'message' => 'The value:{library_id} is invalid for the associated parameter {advertiser_id}.',
                    ]);
                }

                if (!empty($data['advertiser_id']) && empty($data['library_id'])) {
                    return Http::response([
                        'code' => 0,
                        'data' => [
                            'list' => [[
                                'lead_id' => 'sa-lead-101',
                                'field_data' => [
                                    ['field_name' => 'full_name', 'field_value' => 'محمد'],
                                    ['field_name' => 'phone_number', 'field_value' => '+966500000101'],
                                ],
                            ]],
                            'page_info' => ['page' => 1, 'page_size' => 100, 'total_page' => 1, 'total_number' => 1],
                        ],
                    ]);
                }

                return Http::response(['code' => 0, 'data' => ['list' => []]]);
            },
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson(self::API . '/leads/forms/' . $form->id . '/sync')
            ->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('total', 1);

        $this->assertSame(1, TikTokLeadSubmission::where('lead_id', 'sa-lead-101')->count());
    }

    public function test_sync_leads_falls_back_to_async_lead_task_when_lead_get_returns_empty(): void
    {
        $user = $this->user();

        $advConn = TikTokBusinessConnection::create([
            'tenant_id' => $user->tenant_id,
            'connection_type' => 'advertiser',
            'account_id' => '7404096356295557121',
            'name' => 'drhealthclinic',
            'access_token' => 'adv-token-task-fallback',
            'advertiser_ids' => ['7404096356295557121'],
            'granted_scopes' => ['18000000', '12000000', '6'],
            'status' => 'connected',
        ]);

        $form = TikTokLeadForm::create([
            'tenant_id' => $user->tenant_id,
            'tiktok_business_connection_id' => $advConn->id,
            'advertiser_id' => '7404096356295557121',
            'page_id' => 'form-skin-2',
            'name' => 'قسم البشرة',
            'status' => 'active',
        ]);

        config(['services.tiktok_business.sandbox' => false]);

        $csv = "lead_id,Full Name,Phone Number,Campaign Name\n"
            . "task-lead-555,محمد,+966500000555,Skin Campaign\n";

        Http::fake([
            'business-api.tiktok.com/open_api/v1.3/advertiser/info/*' => Http::response([
                'code' => 0,
                'data' => ['list' => [['advertiser_id' => '7404096356295557121', 'role' => 'ADMIN', 'country' => 'SA']]],
            ]),
            'business-api.tiktok.com/open_api/v1.3/lead/get/*' => Http::response([
                'code' => 0,
                'data' => ['list' => []],
            ]),
            'business-api.tiktok.com/open_api/v1.3/page/lead/task/download/*' => Http::response($csv, 200, [
                'Content-Type' => 'text/csv',
            ]),
            'business-api.tiktok.com/open_api/v1.3/page/lead/task/*' => function (\Illuminate\Http\Client\Request $request) {
                if ($request->method() === 'POST') {
                    return Http::response([
                        'code' => 0,
                        'data' => ['task_id' => 'task-999', 'status' => 'QUEUED'],
                    ]);
                }
                return Http::response([
                    'code' => 0,
                    'data' => ['task_id' => 'task-999', 'status' => 'SUCCEED'],
                ]);
            },
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson(self::API . '/leads/forms/' . $form->id . '/sync')
            ->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('total', 1);

        $lead = TikTokLeadSubmission::where('lead_id', 'task-lead-555')->sole();
        $this->assertSame('محمد', $lead->full_name);
        $this->assertSame('+966500000555', $lead->phone);
        $this->assertSame('Skin Campaign', $lead->campaign_name);
    }

    public function test_import_lead_csv_parses_arabic_tiktok_ads_manager_headers(): void
    {
        $user = $this->user();

        $advConn = TikTokBusinessConnection::create([
            'tenant_id' => $user->tenant_id,
            'connection_type' => 'advertiser',
            'account_id' => '7404096356295557121',
            'name' => 'drhealthclinic',
            'access_token' => 'adv-token-csv',
            'advertiser_ids' => ['7404096356295557121'],
            'granted_scopes' => ['18000000'],
            'status' => 'connected',
        ]);

        $form = TikTokLeadForm::create([
            'tenant_id' => $user->tenant_id,
            'tiktok_business_connection_id' => $advConn->id,
            'advertiser_id' => '7404096356295557121',
            'page_id' => '7721401565902340372',
            'name' => 'قسم البشرة',
            'status' => 'active',
        ]);

        $csv = "\xEF\xBB\xBF"
            . "lead_id,created_time,ad_id,ad_name,adgroup_id,adgroup_name,campaign_id,campaign_name,form_id,form_name,حساب إعلانات,الاسم,رقم الهاتف,اختر الخدمة المطلوبة\n"
            . "7722527870446256390,2026-12-23 18:53:47(UTC+03:00),1885107662229633,Ad name,1885107634785441,خدمات قسم البشرة,1883833455553586,النسخة 1 من Leads. 5 Nov,7721401565902340372,قسم البشرة,7404096356295557121,Khaled,+966 56 909 9717,جهاز المورفيوس\n";

        $this->actingAs($user, 'sanctum')
            ->postJson(self::API . '/leads/forms/' . $form->id . '/import-csv', ['csv' => $csv])
            ->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('total', 1);

        $lead = TikTokLeadSubmission::where('lead_id', '7722527870446256390')->sole();
        $this->assertSame('Khaled', $lead->full_name);
        $this->assertSame('+966 56 909 9717', $lead->phone);
        $this->assertSame('7404096356295557121', $lead->platform_account_id);
    }

    private function user(): User
    {
        $tenant = DB::table('tenants')->insertGetId(['name' => 'Test Tenant']);
        return User::factory()->create(['tenant_id' => $tenant]);
    }
}
