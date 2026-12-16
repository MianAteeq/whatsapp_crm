<?php

namespace Tests\Feature;

use App\Jobs\RefreshTikTokConnection;
use App\Jobs\ProcessTikTokPost;
use App\Models\TikTokConnection;
use App\Models\TikTokPost;
use App\Models\User;
use App\Services\Social\TikTokOAuth;
use App\Services\Social\TikTokPosting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Process;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class TikTokOAuthTest extends TestCase
{
    private const API = '/api/v1/social/tiktok';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.tiktok.enabled' => true,
            'services.tiktok.sandbox' => false,
            'services.tiktok.sandbox_direct_post' => false,
            'services.tiktok.sandbox_draft_upload' => false,
            'services.tiktok.client_key' => 'test-app',
            'services.tiktok.client_secret' => 'test-secret',
            'services.tiktok.redirect_uri' => 'https://api.example.test' . TikTokOAuth::CALLBACK,
            'services.tiktok.frontend_url' => 'https://crm.example.test',
        ]);
        DB::purge('sqlite');
        foreach ([
            '2026_04_04_174815_create_tenants_table.php',
            '2026_06_06_000000_create_users_table.php',
            '2026_05_06_111045_create_contacts_table.php',
            '2026_11_14_130000_create_phase_one_foundation.php',
            '2026_12_12_010000_create_tiktok_connections.php',
            '2026_12_13_000000_add_granted_scopes_to_tiktok_connections.php',
            '2026_12_13_010000_create_tiktok_posts.php',
        ] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }
        Http::preventStrayRequests();
    }

    public function test_oauth_state_is_single_use_and_connection_is_private_to_its_tenant(): void
    {
        $first = $this->user();
        $second = $this->user();
        Http::fake([
            'open.tiktokapis.com/v2/oauth/revoke/' => Http::response([], 200),
            'open.tiktokapis.com/v2/oauth/token/' => Http::response(['access_token' => 'test-access', 'refresh_token' => 'test-refresh', 'expires_in' => 3600, 'open_id' => 'tiktok-id', 'scope' => 'user.info.basic']),
            'open.tiktokapis.com/v2/user/info/*' => Http::response(['data' => ['user' => ['open_id' => 'tiktok-id', 'display_name' => 'brand']], 'error' => ['code' => 'ok']]),
        ]);
        $state = $this->start($first);
        $callback = $this->get(self::API . "/callback?state=$state&code=test-code")->assertRedirect();
        $location = $callback->headers->get('Location');
        $this->assertStringStartsWith('https://crm.example.test/social-planner/accounts?tiktok=confirm#', $location);
        $this->assertStringNotContainsString('test-code', $location);
        parse_str(parse_url($location, PHP_URL_FRAGMENT), $fragment);
        $receipt = ['receipt' => $fragment['tiktok_receipt']];
        $this->get(self::API . "/callback?state=$state&code=test-code")
            ->assertRedirect('https://crm.example.test/social-planner/accounts?tiktok=invalid_state');
        $this->actingAs($second, 'sanctum')->postJson(self::API . '/confirm', $receipt)->assertUnprocessable();
        Http::assertNothingSent();
        $this->actingAs($first, 'sanctum')->postJson(self::API . '/confirm', $receipt)
            ->assertOk()->assertExactJson(['status' => 'connected']);
        $this->postJson(self::API . '/confirm', $receipt)->assertUnprocessable();
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->url() === 'https://open.tiktokapis.com/v2/oauth/token/'
            && $request['redirect_uri'] === config('services.tiktok.redirect_uri'));

        $connection = TikTokConnection::sole();
        $this->assertSame('test-access', $connection->access_token);
        $this->assertSame('test-refresh', $connection->refresh_token);
        $this->assertNotSame('test-access', $connection->getRawOriginal('access_token'));
        $this->assertNotSame('test-refresh', $connection->getRawOriginal('refresh_token'));
        $this->getJson(self::API)->assertJsonPath('accounts.0.name', 'brand')
            ->assertJsonMissingPath('accounts.0.access_token')->assertJsonMissingPath('accounts.0.refresh_token');
        $this->actingAs($second, 'sanctum')->getJson(self::API)->assertJsonCount(0, 'accounts');
        $this->deleteJson(self::API . '/' . $connection->id)->assertNotFound();
        $this->postJson(self::API . '/' . $connection->id . '/refresh')->assertNotFound();
        $this->actingAs($first, 'sanctum')->deleteJson(self::API . '/' . $connection->id)->assertOk()->assertJsonPath('revoked', true);
        $this->assertDatabaseCount('tiktok_connections', 0);
    }

    public function test_denied_expired_and_disabled_flows_make_no_provider_requests(): void
    {
        Http::fake();
        $user = $this->user();
        $state = $this->start($user);
        $this->get(self::API . "/callback?state=$state&error=access_denied&error_description=private")
            ->assertRedirect('https://crm.example.test/social-planner/accounts?tiktok=denied');
        $this->get(self::API . "/callback?state=$state&code=test-code")
            ->assertRedirect('https://crm.example.test/social-planner/accounts?tiktok=invalid_state');
        $expired = $this->start($user);
        $this->travel(11)->minutes();
        $this->get(self::API . "/callback?state=$expired&code=test-code")
            ->assertRedirect('https://crm.example.test/social-planner/accounts?tiktok=invalid_state');
        config(['services.tiktok.enabled' => false]);
        $this->getJson(self::API)->assertJsonPath('enabled', false);
        $this->postJson(self::API . '/connect')->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_invalid_grant_clears_credentials_and_requires_reconnect(): void
    {
        $user = $this->user();
        $connection = TikTokConnection::create([
            'tenant_id' => $user->tenant_id, 'account_id' => 'tiktok-id', 'name' => 'brand',
            'access_token' => 'test-access', 'refresh_token' => 'test-refresh',
        ]);
        Http::fake(['open.tiktokapis.com/v2/oauth/token/' => Http::response(['error' => 'invalid_grant'], 400)]);
        app(TikTokOAuth::class)->refresh($connection);
        $connection->refresh();
        $this->assertSame('reconnect_required', $connection->status);
        $this->assertNull($connection->access_token);
        $this->assertNull($connection->refresh_token);
    }

    public function test_queued_refresh_rotates_encrypted_credentials(): void
    {
        $user = $this->user();
        $connection = TikTokConnection::create([
            'tenant_id' => $user->tenant_id, 'account_id' => 'tiktok-id', 'name' => 'brand',
            'access_token' => 'old-access', 'refresh_token' => 'old-refresh',
        ]);
        Queue::fake();
        Http::fake(['open.tiktokapis.com/v2/oauth/token/' => Http::response([
            'access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 3600, 'open_id' => 'tiktok-id', 'scope' => 'user.info.basic',
        ])]);
        $this->actingAs($user, 'sanctum')->postJson(self::API . "/{$connection->id}/refresh")->assertAccepted();
        Queue::assertPushed(RefreshTikTokConnection::class, fn ($job) =>
            $job->connectionId === $connection->id && $job->tenantId === $user->tenant_id);
        Http::assertNothingSent();
        (new RefreshTikTokConnection($user->tenant_id, $connection->id))->handle(app(TikTokOAuth::class));
        $connection->refresh();
        $this->assertSame('new-access', $connection->access_token);
        $this->assertSame('new-refresh', $connection->refresh_token);
        $this->assertSame(['user.info.basic'], $connection->granted_scopes);
        $this->assertNotSame('new-refresh', $connection->getRawOriginal('refresh_token'));
    }

    public function test_token_with_unexpected_scopes_is_not_stored(): void
    {
        $user = $this->user();
        Http::fake([
            'open.tiktokapis.com/v2/oauth/token/' => Http::response([
                'access_token' => 'test-access', 'refresh_token' => 'test-refresh',
                'expires_in' => 3600, 'open_id' => 'tiktok-id', 'scope' => 'user.info.basic,video.publish',
            ]),
        ]);
        $state = $this->start($user);
        $response = $this->get(self::API . "/callback?state=$state&code=test-code")->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_FRAGMENT), $fragment);
        $this->postJson(self::API . '/confirm', ['receipt' => $fragment['tiktok_receipt']])
            ->assertOk()->assertExactJson(['status' => 'failed']);
        $this->assertDatabaseCount('tiktok_connections', 0);
        Http::assertSentCount(1);
    }

    public function test_unapproved_features_are_not_published_or_requested(): void
    {
        Http::fake();
        $this->actingAs($this->user(), 'sanctum')->getJson(self::API)
            ->assertJsonPath('features.publishing', 'pending_approval')
            ->assertJsonPath('features.accounts_api', 'pending_approval');
        $this->postJson(self::API . '/publish', ['caption' => 'Test'])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_sandbox_requests_both_but_enables_only_the_granted_workflow(): void
    {
        $this->postingEnabled();
        $user = $this->user();
        $url = $this->actingAs($user, 'sanctum')->postJson(self::API . '/connect')->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('user.info.basic,video.publish,video.upload', $query['scope']);
        Http::fake([
            'open.tiktokapis.com/v2/oauth/token/' => Http::response([
                'access_token' => 'access', 'refresh_token' => 'refresh', 'expires_in' => 3600,
                'open_id' => 'tiktok-id', 'scope' => 'video.upload, user.info.basic',
            ]),
            'open.tiktokapis.com/v2/user/info/*' => Http::response([
                'data' => ['user' => ['open_id' => 'tiktok-id', 'display_name' => 'Example']],
                'error' => ['code' => 'ok'],
            ]),
        ]);
        $location = $this->get(self::API . "/callback?state={$query['state']}&code=test-code")
            ->assertRedirect()->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_FRAGMENT), $fragment);
        $this->postJson(self::API . '/confirm', ['receipt' => $fragment['tiktok_receipt']])
            ->assertExactJson(['status' => 'connected']);
        $this->getJson(self::API)
            ->assertJsonPath('accounts.0.direct_post', 'reconnect_for_permission')
            ->assertJsonPath('accounts.0.draft_upload', 'available');
        $id = TikTokConnection::sole()->id;
        $this->getJson(self::API . "/$id/creator")->assertForbidden();
        $this->actingAs($this->user(), 'sanctum')->getJson(self::API . "/$id/creator")->assertNotFound();
        config(['services.tiktok.sandbox' => false]);
        $this->assertSame(['user.info.basic'], app(TikTokOAuth::class)->requestedScopes());
    }

    public function test_direct_post_uses_current_creator_settings_and_tiktok_confirmation(): void
    {
        [$account, $post] = $this->postingFixture('direct');
        Http::fake([
            'open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response([
                'data' => ['privacy_level_options' => ['PUBLIC_TO_EVERYONE', 'SELF_ONLY'], 'max_video_post_duration_sec' => 60],
                'error' => ['code' => 'ok'],
            ]),
            'open.tiktokapis.com/v2/post/publish/video/init/' => $this->uploadSession(),
            'open-upload.tiktokapis.com/*' => Http::response('', 201),
            'open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::response([
                'data' => ['status' => 'PUBLISH_COMPLETE'], 'error' => ['code' => 'ok'],
            ]),
        ]);
        $job = (new ProcessTikTokPost($account->tenant_id, $post->id))->withFakeQueueInteractions();
        $job->handle(app(TikTokPosting::class));
        $job->assertReleased(15);
        $this->assertSame('processing', $post->fresh()->status);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/video/init/')
            && $request['post_info']['privacy_level'] === 'SELF_ONLY'
            && $request['source_info']['total_chunk_count'] === 1);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && $request->hasHeader('Content-Range', 'bytes 0-3/4')
            && !$request->hasHeader('Authorization'));
        $job->handle(app(TikTokPosting::class));
        $this->assertSame('published', $post->fresh()->status);
        Storage::disk('local')->assertMissing($post->video_path);
        $job->handle(app(TikTokPosting::class));
        Http::assertSentCount(4);
    }

    public function test_draft_rate_limit_retries_and_inbox_delivery_is_not_published(): void
    {
        [$account, $post] = $this->postingFixture('draft');
        Http::fake([
            'open.tiktokapis.com/v2/post/publish/inbox/video/init/' => Http::sequence()
                ->push(['error' => ['code' => 'rate_limit_exceeded']], 429)
                ->pushResponse($this->uploadSession()),
            'open-upload.tiktokapis.com/*' => Http::response('', 201),
            'open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::response([
                'data' => ['status' => 'SEND_TO_USER_INBOX'], 'error' => ['code' => 'ok'],
            ]),
        ]);
        $job = (new ProcessTikTokPost($account->tenant_id, $post->id))->withFakeQueueInteractions();
        $job->handle(app(TikTokPosting::class));
        $job->assertReleased(60);
        $this->assertSame('queued', $post->fresh()->status);
        $job->handle(app(TikTokPosting::class));
        $job->handle(app(TikTokPosting::class));
        $this->assertSame('draft_delivered', $post->fresh()->status);
        $this->assertStringContainsString('inbox', $post->fresh()->message);
        $this->actingAs($this->user(), 'sanctum')->getJson(self::API . '/posts')->assertExactJson([]);
    }

    public function test_submit_requires_confirmation_and_deduplicates_the_same_request(): void
    {
        [$account] = $this->postingFixture('draft');
        $user = User::where('tenant_id', $account->tenant_id)->sole();
        $this->actingAs($user, 'sanctum');
        config(['queue.default' => 'database']);
        Queue::fake();
        Process::fake(['*' => Process::result(output: json_encode([
            'format' => ['duration' => '5'],
            'streams' => [['codec_type' => 'video', 'codec_name' => 'h264',
                'width' => 720, 'height' => 1280, 'avg_frame_rate' => '30/1']],
        ]))]);
        $endpoint = self::API . "/{$account->id}/posts";
        $id = (string) Str::uuid();
        $body = fn () => ['request_id' => $id, 'workflow' => 'draft', 'confirmed' => '1',
            'video' => UploadedFile::fake()->create('example.mp4', 8, 'video/mp4')];
        $this->post($endpoint, array_replace($body(), ['confirmed' => '0']), ['Accept' => 'application/json'])
            ->assertUnprocessable();
        $first = $this->post($endpoint, $body(), ['Accept' => 'application/json'])->assertAccepted()->json('id');
        $this->post($endpoint, $body(), ['Accept' => 'application/json'])->assertAccepted()->assertJsonPath('id', $first);
        Queue::assertPushed(ProcessTikTokPost::class, 1);
    }

    public function test_provider_denial_disables_only_the_denied_workflow(): void
    {
        [$account, $post] = $this->postingFixture('draft');
        Http::fake(['open.tiktokapis.com/*' => Http::response(['error' => ['code' => 'scope_not_authorized']], 401)]);
        $job = new ProcessTikTokPost($account->tenant_id, $post->id);
        $job->handle(app(TikTokPosting::class));
        $this->assertSame('failed', $post->fresh()->status);
        $this->assertSame(['user.info.basic', 'video.publish'], $account->fresh()->granted_scopes);
        Storage::disk('local')->assertMissing($post->video_path);
    }

    private function postingEnabled(): void
    {
        config([
            'services.tiktok.sandbox' => true,
            'services.tiktok.sandbox_direct_post' => true,
            'services.tiktok.sandbox_draft_upload' => true,
        ]);
    }

    private function postingFixture(string $workflow): array
    {
        $this->postingEnabled();
        Storage::fake('local')->put('tiktok/test.mp4', 'test');
        $user = $this->user();
        $account = TikTokConnection::create([
            'tenant_id' => $user->tenant_id, 'account_id' => 'posting-id', 'name' => 'Creator',
            'access_token' => 'access', 'refresh_token' => 'refresh', 'expires_at' => now()->addHour(),
            'posting_app' => app(TikTokOAuth::class)->postingApp(),
            'granted_scopes' => ['user.info.basic', 'video.publish', 'video.upload'],
        ]);
        $post = TikTokPost::create([
            'tenant_id' => $user->tenant_id, 'connection_id' => $account->id, 'workflow' => $workflow,
            'request_id' => Str::uuid(), 'status' => 'queued', 'video_path' => 'tiktok/test.mp4', 'video_size' => 4,
            'settings' => ['caption' => 'Example', 'privacy' => 'SELF_ONLY', 'duration' => 5, 'comment' => false,
                'duet' => false, 'stitch' => false, 'own_brand' => false, 'branded' => false],
        ]);

        return [$account, $post];
    }

    private function uploadSession()
    {
        return Http::response([
            'data' => ['publish_id' => 'test-publish-id', 'upload_url' => 'https://open-upload.tiktokapis.com/video/?upload_token=test'],
            'error' => ['code' => 'ok'],
        ]);
    }

    private function start(User $user): string
    {
        $url = $this->actingAs($user, 'sanctum')->postJson(self::API . '/connect')->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('user.info.basic', $query['scope']);
        $this->assertSame(config('services.tiktok.redirect_uri'), $query['redirect_uri']);
        return $query['state'];
    }

    public function test_verify_refreshes_expired_token_updates_profile_and_reports_sandbox_capabilities(): void
    {
        $this->postingEnabled();
        $user = $this->user();
        $other = $this->user();
        $connection = TikTokConnection::create([
            'tenant_id' => $user->tenant_id,
            'account_id' => 'open-123',
            'name' => 'Old Name',
            'access_token' => 'expired-access',
            'refresh_token' => 'valid-refresh',
            'expires_at' => now()->subHour(),
            'status' => 'connected',
            'posting_app' => app(TikTokOAuth::class)->postingApp(),
            'granted_scopes' => ['user.info.basic', 'video.publish'],
        ]);

        Http::fake([
            'open.tiktokapis.com/v2/oauth/token/' => Http::response([
                'access_token' => 'new-access',
                'refresh_token' => 'new-refresh',
                'expires_in' => 7200,
                'open_id' => 'open-123',
                'scope' => 'user.info.basic,video.publish',
            ]),
            'open.tiktokapis.com/v2/user/info/*' => Http::response([
                'data' => ['user' => ['open_id' => 'open-123', 'display_name' => 'Updated Sandbox Name']],
                'error' => ['code' => 'ok'],
            ]),
        ]);

        $this->actingAs($other, 'sanctum')->postJson(self::API . '/' . $connection->id . '/verify')->assertNotFound();

        $this->actingAs($user, 'sanctum')->postJson(self::API . '/verify')
            ->assertOk()
            ->assertJsonPath('verified', true)
            ->assertJsonPath('features.publishing', 'sandbox_restricted')
            ->assertJsonPath('features.accounts_api', 'pending_approval')
            ->assertJsonPath('business.status', 'pending_app_approval')
            ->assertJsonPath('accounts.0.name', 'Updated Sandbox Name')
            ->assertJsonPath('accounts.0.connection_state', 'connected')
            ->assertJsonPath('accounts.0.capabilities.direct_post', 'sandbox_restricted')
            ->assertJsonPath('accounts.0.capabilities.draft_upload', 'permission_missing')
            ->assertJsonPath('accounts.0.capabilities.public_posting', 'sandbox_restricted')
            ->assertJsonPath('accounts.0.capabilities.business_accounts_api', 'api_unsupported');

        $connection->refresh();
        $this->assertSame('new-access', $connection->access_token);
        $this->assertSame('Updated Sandbox Name', $connection->name);
        $this->assertSame('connected', $connection->status);
    }

    public function test_verify_marks_reconnect_required_on_revoked_refresh_grant(): void
    {
        $this->postingEnabled();
        $user = $this->user();
        $connection = TikTokConnection::create([
            'tenant_id' => $user->tenant_id,
            'account_id' => 'open-456',
            'name' => 'Revoked User',
            'access_token' => 'expired-access',
            'refresh_token' => 'revoked-refresh',
            'expires_at' => now()->subMinute(),
            'status' => 'connected',
            'posting_app' => app(TikTokOAuth::class)->postingApp(),
            'granted_scopes' => ['user.info.basic'],
        ]);

        Http::fake([
            'open.tiktokapis.com/v2/oauth/token/' => Http::response(['error' => 'invalid_grant'], 400),
        ]);

        $this->actingAs($user, 'sanctum')->postJson(self::API . '/verify')
            ->assertOk()
            ->assertJsonPath('verified', false)
            ->assertJsonPath('accounts.0.status', 'reconnect_required')
            ->assertJsonPath('accounts.0.connection_state', 'permission_missing');
    }

    private function user(): User
    {
        $tenant = DB::table('tenants')->insertGetId(['name' => 'Test tenant']);
        return User::factory()->create(['tenant_id' => $tenant]);
    }
}
