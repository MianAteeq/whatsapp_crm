<?php

namespace Tests\Feature;

use App\Jobs\RefreshSnapchatConnection;
use App\Models\SnapchatConnection;
use App\Models\User;
use App\Services\Social\SnapchatOAuth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SnapchatOAuthTest extends TestCase
{
    private const API = '/api/v1/social/snapchat';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.snapchat.ads_enabled' => true,
            'services.snapchat.client_id' => 'test-app',
            'services.snapchat.client_secret' => 'test-secret',
            'services.snapchat.redirect_uri' => 'https://api.example.test' . SnapchatOAuth::CALLBACK,
            'services.snapchat.frontend_url' => 'https://crm.example.test',
        ]);
        DB::purge('sqlite');
        foreach ([
            '2026_04_04_174815_create_tenants_table.php',
            '2026_06_06_000000_create_users_table.php',
            '2026_05_06_111045_create_contacts_table.php',
            '2026_11_14_130000_create_phase_one_foundation.php',
            '2026_12_12_000000_create_snapchat_connections.php',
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
            'accounts.snapchat.com/*' => Http::response(['access_token' => 'test-access', 'refresh_token' => 'test-refresh', 'expires_in' => 3600]),
            'adsapi.snapchat.com/v1/me' => Http::response(['me' => ['id' => 'snap-id', 'snapchat_username' => 'brand']]),
        ]);
        $state = $this->start($first);
        $this->get(self::API . "/callback?state=$state&code=test-code")
            ->assertRedirect('https://crm.example.test/social-planner/accounts?snapchat=connected');
        $this->get(self::API . "/callback?state=$state&code=test-code")
            ->assertRedirect('https://crm.example.test/social-planner/accounts?snapchat=invalid_state');
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->url() === 'https://accounts.snapchat.com/login/oauth2/access_token'
            && $request['redirect_uri'] === config('services.snapchat.redirect_uri'));

        $connection = SnapchatConnection::sole();
        $this->assertSame('test-access', $connection->access_token);
        $this->assertSame('test-refresh', $connection->refresh_token);
        $this->assertNotSame('test-access', $connection->getRawOriginal('access_token'));
        $this->assertNotSame('test-refresh', $connection->getRawOriginal('refresh_token'));
        $this->getJson(self::API)->assertJsonPath('accounts.0.name', 'brand')
            ->assertJsonMissingPath('accounts.0.access_token')->assertJsonMissingPath('accounts.0.refresh_token');
        $this->actingAs($second, 'sanctum')->getJson(self::API)->assertJsonCount(0, 'accounts');
        $this->deleteJson(self::API . '/' . $connection->id)->assertNotFound();
        $this->postJson(self::API . '/' . $connection->id . '/refresh')->assertNotFound();
        $this->actingAs($first, 'sanctum')->deleteJson(self::API . '/' . $connection->id)->assertNoContent();
        $this->assertDatabaseCount('snapchat_connections', 0);
    }

    public function test_denied_expired_and_disabled_flows_make_no_provider_requests(): void
    {
        Http::fake();
        $user = $this->user();
        $state = $this->start($user);
        $this->get(self::API . "/callback?state=$state&error=access_denied&error_description=private")
            ->assertRedirect('https://crm.example.test/social-planner/accounts?snapchat=denied');
        $this->get(self::API . "/callback?state=$state&code=test-code")
            ->assertRedirect('https://crm.example.test/social-planner/accounts?snapchat=invalid_state');
        $expired = $this->start($user);
        $this->travel(11)->minutes();
        $this->get(self::API . "/callback?state=$expired&code=test-code")
            ->assertRedirect('https://crm.example.test/social-planner/accounts?snapchat=invalid_state');
        config(['services.snapchat.ads_enabled' => false]);
        $this->getJson(self::API)->assertJsonPath('enabled', false);
        $this->postJson(self::API . '/connect')->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_invalid_grant_clears_credentials_and_requires_reconnect(): void
    {
        $user = $this->user();
        $connection = SnapchatConnection::create([
            'tenant_id' => $user->tenant_id, 'account_id' => 'snap-id', 'name' => 'brand',
            'access_token' => 'test-access', 'refresh_token' => 'test-refresh',
        ]);
        Http::fake(['accounts.snapchat.com/*' => Http::response(['error' => 'invalid_grant'], 400)]);
        app(SnapchatOAuth::class)->refresh($connection);
        $connection->refresh();
        $this->assertSame('reconnect_required', $connection->status);
        $this->assertNull($connection->access_token);
        $this->assertNull($connection->refresh_token);
    }

    public function test_queued_refresh_rotates_encrypted_credentials(): void
    {
        $user = $this->user();
        $connection = SnapchatConnection::create([
            'tenant_id' => $user->tenant_id, 'account_id' => 'snap-id', 'name' => 'brand',
            'access_token' => 'old-access', 'refresh_token' => 'old-refresh',
        ]);
        Queue::fake();
        Http::fake(['accounts.snapchat.com/*' => Http::response([
            'access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 3600,
        ])]);
        $this->actingAs($user, 'sanctum')->postJson(self::API . "/{$connection->id}/refresh")->assertAccepted();
        Queue::assertPushed(RefreshSnapchatConnection::class, fn ($job) =>
            $job->connectionId === $connection->id && $job->tenantId === $user->tenant_id);
        Http::assertNothingSent();
        (new RefreshSnapchatConnection($user->tenant_id, $connection->id))->handle(app(SnapchatOAuth::class));
        $connection->refresh();
        $this->assertSame('new-access', $connection->access_token);
        $this->assertSame('new-refresh', $connection->refresh_token);
        $this->assertNotSame('new-refresh', $connection->getRawOriginal('refresh_token'));
    }

    private function start(User $user): string
    {
        $url = $this->actingAs($user, 'sanctum')->postJson(self::API . '/connect')->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('snapchat-marketing-api', $query['scope']);
        $this->assertSame(config('services.snapchat.redirect_uri'), $query['redirect_uri']);
        return $query['state'];
    }

    private function user(): User
    {
        $tenant = DB::table('tenants')->insertGetId(['name' => 'Test tenant']);
        return User::factory()->create(['tenant_id' => $tenant]);
    }
}
