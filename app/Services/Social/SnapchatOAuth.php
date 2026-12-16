<?php

namespace App\Services\Social;

use App\Models\SnapchatConnection;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SnapchatOAuth
{
    public const CALLBACK = '/api/v1/social/snapchat/callback';
    public const INVALID_GRANT = 1001;
    private const OAUTH = 'https://accounts.snapchat.com/login/oauth2/';
    private const SCOPE = 'snapchat-marketing-api';

    public function enabled(): bool
    {
        $url = config('services.snapchat.redirect_uri');
        return config('services.snapchat.ads_enabled')
            && filled(config('services.snapchat.client_id'))
            && filled(config('services.snapchat.client_secret'))
            && is_string($url)
            && filter_var($url, FILTER_VALIDATE_URL)
            && parse_url($url, PHP_URL_SCHEME) === 'https'
            && parse_url($url, PHP_URL_PATH) === self::CALLBACK
            && !strpbrk($url, '?#');
    }

    public function authorizationUrl(string $state): string
    {
        return self::OAUTH . 'authorize?' . http_build_query([
            'client_id' => config('services.snapchat.client_id'),
            'redirect_uri' => config('services.snapchat.redirect_uri'),
            'response_type' => 'code',
            'scope' => self::SCOPE,
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(int $tenant, #[\SensitiveParameter] string $code, ?int $connectionId = null): void
    {
        $tokens = $this->tokens(['grant_type' => 'authorization_code', 'code' => $code]);
        $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(10)
            ->withToken($tokens['access_token'])->get('https://adsapi.snapchat.com/v1/me');
        $profile = $response->json('me');
        if ($response->status() === 429) {
            throw new RuntimeException('Snapchat rate limit reached.', 429);
        }
        if (!$response->successful() || !is_array($profile) || !is_string($profile['id'] ?? null)
            || $profile['id'] === '' || empty($tokens['refresh_token'])) {
            throw new RuntimeException('Snapchat account verification failed.');
        }

        $identity = ['tenant_id' => $tenant, 'account_id' => $profile['id']];
        $attributes = $tokens + ['name' => mb_substr($profile['snapchat_username'] ?? $profile['display_name'] ?? 'Snapchat', 0, 255)];
        if ($connectionId !== null) {
            $connection = SnapchatConnection::where($identity)->findOrFail($connectionId);
            $connection->update($attributes);
        } else {
            SnapchatConnection::updateOrCreate($identity, $attributes);
        }
    }

    public function refresh(SnapchatConnection $connection): void
    {
        if (!$connection->refresh_token || !$this->enabled()) {
            return;
        }

        $current = SnapchatConnection::whereKey($connection->id)
            ->where('access_token', $connection->getRawOriginal('access_token'));
        try {
            $tokens = $this->tokens(['grant_type' => 'refresh_token', 'refresh_token' => $connection->refresh_token]);
        } catch (RuntimeException $error) {
            if ($error->getCode() === self::INVALID_GRANT) {
                $current->update(['access_token' => null, 'refresh_token' => null, 'expires_at' => null, 'status' => 'reconnect_required']);
                return;
            }
            throw $error;
        }

        $connection->fill($tokens);
        $current->update($connection->getDirty());
    }

    private function tokens(#[\SensitiveParameter] array $grant): array
    {
        $response = Http::asForm()->acceptJson()->withOptions(['allow_redirects' => false])->timeout(10)
            ->post(self::OAUTH . 'access_token', $grant + [
                'client_id' => config('services.snapchat.client_id'),
                'client_secret' => config('services.snapchat.client_secret'),
                'redirect_uri' => config('services.snapchat.redirect_uri'),
            ]);

        $access = $response->json('access_token');
        $expiry = filter_var($response->json('expires_in'), FILTER_VALIDATE_INT);
        if (!$response->successful() || !is_string($access) || $access === '' || $expiry < 1) {
            $status = $response->json('error') === 'invalid_grant' ? self::INVALID_GRANT : $response->status();
            throw new RuntimeException('Snapchat token request failed.', $status);
        }

        $tokens = ['access_token' => $access, 'expires_at' => now()->addSeconds($expiry), 'status' => 'connected'];
        $refresh = $response->json('refresh_token');
        if (is_string($refresh) && $refresh !== '') {
            $tokens['refresh_token'] = $refresh;
        }

        return $tokens;
    }
}
