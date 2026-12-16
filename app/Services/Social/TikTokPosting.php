<?php

namespace App\Services\Social;

use App\Models\TikTokConnection;
use App\Models\TikTokPost;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class TikTokPosting
{
    public const MAX_KIB = 32768;

    public function __construct(private TikTokOAuth $oauth) {}

    public function availability(TikTokConnection $account, string $workflow): string
    {
        $scope = $workflow === 'direct' ? 'video.publish' : 'video.upload';
        if (!$this->oauth->enabled() || !in_array($scope, $this->oauth->requestedScopes(), true)) {
            return 'pending_approval';
        }
        if ($account->posting_app !== $this->oauth->postingApp()
            || !in_array($scope, $account->granted_scopes ?? [], true)) {
            return 'reconnect_for_permission';
        }
        if ($account->status !== 'connected' || !$account->expires_at || $account->expires_at->isPast()) {
            return 'refresh_required';
        }

        return 'available';
    }

    public function capabilities(TikTokConnection $account): array
    {
        $sandbox = (bool) config('services.tiktok.sandbox');
        $mapStatus = function (string $workflow) use ($account, $sandbox): string {
            $availability = $this->availability($account, $workflow);
            if ($availability === 'pending_approval') {
                return 'pending_app_approval';
            }
            if ($availability === 'reconnect_for_permission') {
                return 'permission_missing';
            }
            if ($availability === 'refresh_required') {
                return $account->refresh_token ? 'token_refresh_required' : 'token_expired';
            }

            return $sandbox ? 'sandbox_restricted' : 'available';
        };

        return [
            'direct_post' => $mapStatus('direct'),
            'draft_upload' => $mapStatus('draft'),
            'public_posting' => $sandbox ? 'sandbox_restricted' : $mapStatus('direct'),
            'business_accounts_api' => 'api_unsupported',
        ];
    }

    public function connectionState(TikTokConnection $account): string
    {
        if ($account->status === 'reconnect_required') {
            return 'permission_missing';
        }
        if ($account->status === 'token_expired') {
            return 'token_expired';
        }
        if ($account->status !== 'connected' || !$account->expires_at || $account->expires_at->isPast()) {
            return $account->refresh_token ? 'token_refresh_required' : 'token_expired';
        }

        return 'connected';
    }

    public function creator(TikTokConnection $account): array
    {
        $data = $this->api($account, '/creator_info/query/');
        // Sandbox supports private test posts only.
        $privacy = array_values(array_intersect(['SELF_ONLY'], (array) ($data['privacy_level_options'] ?? [])));

        return [
            'nickname' => $data['creator_nickname'] ?? $account->name,
            'privacy' => $privacy,
            'max_duration' => (int) ($data['max_video_post_duration_sec'] ?? 0),
            'comment' => ($data['comment_disabled'] ?? true) === false,
            'duet' => ($data['duet_disabled'] ?? true) === false,
            'stitch' => ($data['stitch_disabled'] ?? true) === false,
        ];
    }

    public function start(TikTokPost $post, TikTokConnection $account): array
    {
        $payload = ['source_info' => [
            'source' => 'FILE_UPLOAD',
            'video_size' => $post->video_size,
            'chunk_size' => $post->video_size,
            'total_chunk_count' => 1,
        ]];
        if ($post->workflow === 'direct') {
            $settings = $post->settings;
            $creator = $this->creator($account);
            if (!in_array($settings['privacy'], $creator['privacy'], true)
                || $settings['duration'] > $creator['max_duration']
                || ($settings['comment'] && !$creator['comment'])
                || ($settings['duet'] && !$creator['duet'])
                || ($settings['stitch'] && !$creator['stitch'])) {
                throw new RuntimeException('TikTok creator settings changed. Review the post again.', 422);
            }

            $payload['post_info'] = [
                'title' => $settings['caption'],
                'privacy_level' => $settings['privacy'],
                'disable_comment' => !$settings['comment'],
                'disable_duet' => !$settings['duet'],
                'disable_stitch' => !$settings['stitch'],
                'brand_organic_toggle' => $settings['own_brand'],
                'brand_content_toggle' => $settings['branded'],
            ];
        }

        return $this->api($account, $post->workflow === 'direct' ? '/video/init/' : '/inbox/video/init/', $payload);
    }

    public function upload(TikTokPost $post, #[\SensitiveParameter] string $url): void
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $validTikTokHost = $host !== '' && (
            $host === 'open-upload.tiktokapis.com'
            || str_ends_with($host, '.tiktokapis.com')
            || str_ends_with($host, '.tiktokv.com')
            || str_ends_with($host, '.tiktokcdn.com')
        );
        if (($parts['scheme'] ?? null) !== 'https' || !$validTikTokHost
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])) {
            Log::warning('TikTok returned unexpected upload host', ['post_id' => $post->id, 'host' => $host]);
            throw new RuntimeException('TikTok returned an invalid upload destination.', 422);
        }

        $contents = Storage::disk('local')->get($post->video_path);
        if (!is_string($contents) || $contents === '') {
            throw new RuntimeException('The staged video could not be read.', 422);
        }

        $size = strlen($contents);
        $response = Http::withOptions(['allow_redirects' => false])
            ->timeout(60)->withHeaders([
                'Content-Length' => (string) $size,
                'Content-Range' => 'bytes 0-' . ($size - 1) . '/' . $size,
            ])->withBody($contents, 'video/mp4')->put($url);
        Log::info('TikTok video upload response', [
            'post_id' => $post->id,
            'status' => $response->status(),
            'size' => $size,
        ]);
        if (!in_array($response->status(), [200, 201], true)) {
            throw new RuntimeException('TikTok did not confirm the video transfer (' . $response->status() . ').', $response->status());
        }
    }

    public function status(TikTokPost $post, TikTokConnection $account): array
    {
        return $this->api($account, '/status/fetch/', ['publish_id' => $post->publish_id]);
    }

    private function api(TikTokConnection $account, string $path, array $payload = []): array
    {
        if ($account->expires_at && $account->expires_at->isPast() && $account->refresh_token) {
            try {
                $this->oauth->refresh($account);
            } catch (\Throwable) {
                throw new RuntimeException('TikTok access expired. Refresh or reconnect the account.', 401);
            }
        }

        try {
            $response = Http::acceptJson()->withOptions(['allow_redirects' => false])
                ->withToken($account->access_token)->timeout(12)
                ->post('https://open.tiktokapis.com/v2/post/publish' . $path, $payload ?: new \stdClass());
        } catch (\Throwable) {
            throw new RuntimeException('TikTok did not respond. Check the posting status before retrying.', 503);
        }
        $error = $response->json('error.code');
        if (!$response->successful() || $error !== 'ok') {
            Log::warning('TikTok Content Posting API error', [
                'path' => $path,
                'status' => $response->status(),
                'error_code' => $error,
                'error_message' => $response->json('error.message'),
            ]);
            if ($error === 'scope_not_authorized') {
                $scope = match ($path) {
                    '/creator_info/query/', '/video/init/' => 'video.publish',
                    '/inbox/video/init/' => 'video.upload',
                    default => null,
                };
                if ($scope !== null) {
                    $account->granted_scopes = array_values(array_diff($account->granted_scopes ?? [], [$scope]));
                    TikTokConnection::whereKey($account->id)
                        ->where('access_token', $account->getRawOriginal('access_token'))
                        ->update($account->getDirty());
                }
            }
            $code = $response->status();
            $message = match (true) {
                $error === 'unaudited_client_can_only_post_to_private_accounts' => 'Unaudited/Sandbox apps can only Direct Post to a private TikTok account. Set your TikTok account to Private or use Send to TikTok Draft.',
                $code === 429 || $error === 'rate_limit_exceeded' => 'TikTok is rate limiting requests. Try again later.',
                $code === 401 || $error === 'access_token_invalid' => 'TikTok access expired. Refresh or reconnect the account.',
                $error === 'scope_not_authorized' || $code === 403 => 'TikTok denied access. Check app approval and reconnect.',
                $error === 'spam_risk_too_many_posts' || $error === 'spam_risk_too_many_pending_share' => 'TikTok reached its posting limit. Try again later.',
                default => 'TikTok rejected the request. Check account settings and try again.',
            };
            throw new RuntimeException($message, match ($error) {
                'rate_limit_exceeded' => 429,
                'scope_not_authorized' => 403,
                'access_token_invalid' => 401,
                default => $code === 200 ? 422 : $code,
            });
        }

        return (array) $response->json('data', []);
    }
}
