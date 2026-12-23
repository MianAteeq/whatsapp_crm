<?php

namespace App\Services\Social;

use App\Models\SocialAnalytic;
use App\Models\SocialComment;
use App\Models\TikTokBusinessConnection;
use App\Models\TikTokBusinessUrlProperty;
use Carbon\Carbon;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class TikTokAccountsApiService
{
    private const BUSINESS_API = 'https://business-api.tiktok.com/open_api/v1.3';

    public function __construct(private TikTokBusinessOAuth $oauth) {}

    public function capabilities(TikTokBusinessConnection $connection): array
    {
        $scopes = array_map('strtolower', (array) ($connection->granted_scopes ?? []));
        $sandbox = (bool) config('services.tiktok_business.sandbox');
        $approved = (bool) config('services.tiktok_business.accounts_approved');

        $resolve = function (array $requiredScopes) use ($connection, $scopes, $sandbox, $approved): string {
            if (!$connection->access_token) {
                return 'authorization_required';
            }
            if ($connection->status === 'token_expired' || ($connection->expires_at && $connection->expires_at->isPast() && !$connection->refresh_token)) {
                return 'token_expired';
            }
            if (in_array($connection->status, ['pending_app_approval', 'sandbox_restricted'], true)) {
                return $connection->status;
            }
            if (!empty($scopes) && !array_intersect($requiredScopes, $scopes)) {
                return 'permission_missing';
            }
            if (!$approved && $connection->status !== 'connected') {
                return $sandbox ? 'available_for_testing' : 'pending_app_approval';
            }
            return 'connected';
        };

        return [
            'insights' => $resolve(['user.info.stats', 'user.info.profile']),
            'videos' => $resolve(['video.list']),
            'comments' => $resolve(['comment.list', 'comment.list.manage']),
            'publishing' => $resolve(['video.publish']),
            'account_management' => $resolve(['user.info.stats', 'user.info.profile']),
            'account_media' => $resolve(['video.list']),
            'comment_management' => $resolve(['comment.list', 'comment.list.manage']),
            'video_publishing' => $resolve(['video.publish']),
            'photo_publishing' => $resolve(['video.publish', 'photo.publish']),
            'post_authorization' => $resolve(['video.publish', 'post.authorize']),
            'lead_retrieval' => config('services.tiktok_business.leads_approved') ? 'available' : 'pending_app_approval',
        ];
    }

    public function getAccountInsights(TikTokBusinessConnection $connection, string $startDate, string $endDate): array
    {
        $this->ensureValidToken($connection);

        $maxEnd = Carbon::yesterday('UTC')->toDateString();
        if ($endDate > $maxEnd) {
            $endDate = $maxEnd;
        }
        if ($startDate > $endDate) {
            $startDate = Carbon::parse($endDate)->subDays(29)->toDateString();
        }

        $cacheKey = sprintf('tt_accounts_insights:%d:%d:%s:%s', $connection->tenant_id, $connection->id, $startDate, $endDate);

        return Cache::remember($cacheKey, now()->addMinutes(5), function () use ($connection, $startDate, $endDate) {
            $response = $this->request('get', '/business/get/', $connection->access_token, [
                'business_id' => $connection->account_id,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'fields' => json_encode([
                    'display_name',
                    'username',
                    'profile_image',
                    'followers_count',
                    'following_count',
                    'total_likes',
                    'videos_count',
                    'video_views',
                    'likes',
                    'comments',
                    'shares',
                    'profile_views',
                ]),
            ]);

            if ($response->status() === 403 || in_array($response->json('code'), [40001, 40002, 40130, 40301], true)) {
                $response = $this->request('get', '/business/get/', $connection->access_token, [
                    'business_id' => $connection->account_id,
                    'fields' => json_encode([
                        'display_name',
                        'username',
                        'profile_image',
                        'followers_count',
                    ]),
                ]);
                if ($response->status() === 403 || in_array($response->json('code'), [40001, 40002, 40130, 40301], true)) {
                    $response = $this->request('get', '/business/get/', $connection->access_token, [
                        'business_id' => $connection->account_id,
                        'fields' => json_encode([
                            'display_name',
                            'username',
                            'profile_image',
                        ]),
                    ]);
                }
            }

            $this->assertOk($response, 'Failed to retrieve TikTok account insights.');

            $data = (array) ($response->json('data') ?? []);
            return [
                'profile' => [
                    'account_id' => $connection->account_id,
                    'display_name' => $data['display_name'] ?? $connection->name,
                    'username' => $data['username'] ?? $connection->username,
                    'avatar_url' => $data['profile_image'] ?? $data['avatar_url'] ?? $connection->avatar_url,
                    'followers_count' => isset($data['followers_count']) ? (int) $data['followers_count'] : null,
                    'following_count' => isset($data['following_count']) ? (int) $data['following_count'] : null,
                    'total_likes' => isset($data['total_likes']) ? (int) $data['total_likes'] : null,
                    'videos_count' => isset($data['videos_count']) ? (int) $data['videos_count'] : null,
                ],
                'metrics' => (array) ($data['metrics'] ?? []),
                'start_date' => $startDate,
                'end_date' => $endDate,
            ];
        });
    }

    public function listVideos(TikTokBusinessConnection $connection, ?string $cursor = null, int $maxCount = 20): array
    {
        $this->ensureValidToken($connection);

        $query = [
            'business_id' => $connection->account_id,
            'max_count' => max(1, min(20, $maxCount)),
            'fields' => json_encode([
                'item_id',
                'caption',
                'create_time',
                'share_url',
                'thumbnail_url',
                'video_views',
                'reach',
                'likes',
                'comments',
                'shares',
                'favorites',
                'average_time_watched',
                'total_time_watched',
            ]),
        ];
        if ($cursor !== null && $cursor !== '') {
            $query['cursor'] = $cursor;
        }

        $response = $this->request('get', '/business/video/list/', $connection->access_token, $query);

        // If extended analytics fields (reach/watch_time) are rejected, first retry with core engagement metrics, then basic video fields
        if ($response->status() === 403 || in_array($response->json('code'), [40001, 40002, 40130, 40301], true)) {
            $query['fields'] = json_encode([
                'item_id',
                'caption',
                'create_time',
                'share_url',
                'thumbnail_url',
                'video_views',
                'likes',
                'comments',
                'shares',
            ]);
            $response = $this->request('get', '/business/video/list/', $connection->access_token, $query);
        }

        if ($response->status() === 403 || in_array($response->json('code'), [40001, 40002, 40130, 40301], true)) {
            $query['fields'] = json_encode([
                'item_id',
                'caption',
                'create_time',
                'share_url',
                'thumbnail_url',
            ]);
            $response = $this->request('get', '/business/video/list/', $connection->access_token, $query);
        }

        $this->assertOk($response, 'Failed to retrieve TikTok videos.');

        $data = (array) ($response->json('data') ?? []);
        return [
            'videos' => (array) ($data['videos'] ?? $data['list'] ?? []),
            'cursor' => $data['cursor'] ?? null,
            'has_more' => (bool) ($data['has_more'] ?? false),
        ];
    }

    public function syncAccountAnalytics(int $tenantId, TikTokBusinessConnection $connection, int $days = 30): array
    {
        $endCarbon = Carbon::yesterday('UTC');
        $end = $endCarbon->toDateString();
        $start = $endCarbon->copy()->subDays(max(1, min(60, $days)) - 1)->toDateString();

        $insights = $this->getAccountInsights($connection, $start, $end);
        $followers = (int) ($insights['profile']['followers_count'] ?? 0);
        $syncedDays = 0;

        foreach ((array) ($insights['metrics'] ?? []) as $row) {
            if (!is_array($row) || empty($row['date'])) {
                continue;
            }
            $date = Carbon::parse((string) $row['date'])->toDateString();
            $views = (int) ($row['video_views'] ?? $row['impressions'] ?? 0);
            $likes = (int) ($row['likes'] ?? 0);
            $comments = (int) ($row['comments'] ?? 0);
            $shares = (int) ($row['shares'] ?? 0);
            $reach = (int) ($row['reach'] ?? $row['profile_views'] ?? 0);

            SocialAnalytic::updateOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'platform' => 'tiktok_business',
                    'date' => $date,
                    'social_account_id' => null,
                ],
                [
                    'reach' => $reach,
                    'impressions' => $views,
                    'engagement' => $likes + $comments + $shares,
                    'likes' => $likes,
                    'comments' => $comments,
                    'shares' => $shares,
                    'followers_count' => isset($row['followers_count']) ? (int) $row['followers_count'] : $followers,
                    'metadata' => [
                        'tiktok_business_connection_id' => $connection->id,
                        'business_id' => $connection->account_id,
                        'profile_views' => (int) ($row['profile_views'] ?? 0),
                    ],
                ]
            );
            $syncedDays++;
        }

        return ['synced_days' => $syncedDays, 'profile' => $insights['profile']];
    }

    public function syncVideoComments(int $tenantId, TikTokBusinessConnection $connection, string $videoId, ?string $cursor = null): array
    {
        $this->ensureValidToken($connection);

        $query = [
            'business_id' => $connection->account_id,
            'video_id' => $videoId,
            'include_replies' => 'true',
            'max_count' => 30,
        ];
        if ($cursor !== null && $cursor !== '') {
            $query['cursor'] = $cursor;
        }

        $response = $this->request('get', '/business/comment/list/', $connection->access_token, $query);
        $this->assertOk($response, 'Failed to retrieve TikTok video comments.');

        $comments = (array) ($response->json('data.comments') ?? $response->json('data.list') ?? []);
        $synced = 0;

        foreach ($comments as $item) {
            $commentId = (string) ($item['comment_id'] ?? '');
            if ($commentId === '') {
                continue;
            }

            SocialComment::updateOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'platform' => 'tiktok_business',
                    'comment_id' => $commentId,
                ],
                [
                    'social_account_id' => null,
                    'post_id' => $videoId,
                    'parent_comment_id' => $item['parent_comment_id'] ?? null,
                    'commenter_id' => (string) ($item['user_id'] ?? $item['unique_identifier'] ?? ''),
                    'commenter_name' => (string) ($item['display_name'] ?? $item['username'] ?? 'TikTok User'),
                    'commenter_avatar_url' => $item['profile_image'] ?? null,
                    'message' => (string) ($item['text'] ?? ''),
                    'created_time' => isset($item['create_time']) ? Carbon::createFromTimestamp((int) $item['create_time']) : now(),
                    'metadata' => [
                        'tiktok_business_connection_id' => $connection->id,
                        'business_id' => $connection->account_id,
                        'likes' => (int) ($item['likes'] ?? 0),
                        'status' => $item['status'] ?? 'PUBLIC',
                        'replies' => (int) ($item['replies'] ?? 0),
                    ],
                ]
            );
            $synced++;
        }

        return [
            'synced' => $synced,
            'cursor' => $response->json('data.cursor'),
            'has_more' => (bool) ($response->json('data.has_more') ?? false),
        ];
    }

    public function replyToComment(int $tenantId, TikTokBusinessConnection $connection, SocialComment $comment, string $text): array
    {
        $this->ensureValidToken($connection);

        $trimmed = trim($text);
        if ($trimmed === '') {
            throw new RuntimeException('Reply text cannot be empty.', 422);
        }

        // Duplicate reply guard
        if ($comment->is_answered && $comment->reply_message === $trimmed) {
            return ['duplicate' => true, 'comment' => $comment];
        }

        $response = $this->request('post', '/business/comment/reply/create/', $connection->access_token, [
            'business_id' => $connection->account_id,
            'video_id' => $comment->post_id,
            'comment_id' => $comment->comment_id,
            'text' => $trimmed,
        ]);

        $this->assertOk($response, 'TikTok rejected the comment reply.');

        $replyData = (array) ($response->json('data') ?? []);
        $comment->update([
            'is_answered' => true,
            'is_handled' => true,
            'reply_message' => $trimmed,
            'replied_at' => now(),
            'metadata' => array_merge($comment->metadata ?? [], ['last_reply_id' => $replyData['comment_id'] ?? null]),
        ]);

        return ['duplicate' => false, 'reply_id' => $replyData['comment_id'] ?? null, 'comment' => $comment->fresh()];
    }

    public function moderateComment(int $tenantId, TikTokBusinessConnection $connection, SocialComment $comment, string $action): array
    {
        $this->ensureValidToken($connection);

        if (!in_array($action, ['hide', 'unhide', 'delete'], true)) {
            throw new RuntimeException('Unsupported TikTok comment moderation action.', 422);
        }

        if ($action === 'delete') {
            $response = $this->request('post', '/business/comment/delete/', $connection->access_token, [
                'business_id' => $connection->account_id,
                'video_id' => $comment->post_id,
                'comment_id' => $comment->comment_id,
            ]);
            $this->assertOk($response, 'TikTok rejected comment deletion.');
            $comment->delete();
            return ['deleted' => true];
        }

        $response = $this->request('post', '/business/comment/hide/', $connection->access_token, [
            'business_id' => $connection->account_id,
            'video_id' => $comment->post_id,
            'comment_id' => $comment->comment_id,
            'action' => $action === 'hide' ? 'HIDE' : 'UNHIDE',
        ]);
        $this->assertOk($response, 'TikTok rejected comment moderation.');

        $comment->update([
            'is_handled' => true,
            'metadata' => array_merge($comment->metadata ?? [], ['status' => $action === 'hide' ? 'HIDDEN' : 'PUBLIC']),
        ]);

        return ['status' => $action === 'hide' ? 'HIDDEN' : 'PUBLIC', 'comment' => $comment->fresh()];
    }

    public function publishVideo(TikTokBusinessConnection $connection, string $videoUrl, string $caption, array $options = []): array
    {
        $this->ensureValidToken($connection);
        $this->validatePublicMediaUrl($videoUrl, 'video');
        $this->assertMediaHostVerifiedForConnection($connection, $videoUrl);
        $mediaHost = (string) (parse_url($videoUrl, PHP_URL_HOST) ?? '');

        $cleanCaption = mb_substr(trim($caption), 0, 2200);
        $postInfo = [
            'caption' => $cleanCaption,
            'disable_comment' => !empty($options['disable_comment']),
            'disable_duet' => !empty($options['disable_duet']),
            'disable_stitch' => !empty($options['disable_stitch']),
            'is_brand_organic' => !empty($options['is_brand_organic']),
            'is_branded_content' => !empty($options['is_branded_content']),
        ];

        $response = $this->request('post', '/business/video/publish/', $connection->access_token, [
            'business_id' => $connection->account_id,
            'video_url' => $videoUrl,
            'post_info' => $postInfo,
        ]);

        $this->assertOk($response, 'TikTok Accounts API rejected video publishing.', [
            'endpoint' => '/business/video/publish/',
            'transfer_method' => 'PULL_FROM_URL',
            'media_host' => $mediaHost,
        ]);

        $data = (array) ($response->json('data') ?? []);
        return [
            'share_id' => $data['share_id'] ?? $data['item_id'] ?? null,
            'item_id' => $data['item_id'] ?? null,
            'data' => $data,
        ];
    }

    public function publishPhoto(TikTokBusinessConnection $connection, array $photoUrls, string $caption, array $options = []): array
    {
        $this->ensureValidToken($connection);

        $validUrls = array_values(array_filter($photoUrls, fn ($u) => is_string($u) && trim($u) !== ''));
        if (empty($validUrls)) {
            throw new RuntimeException('Photo publishing requires at least one valid publicly accessible photo URL.', 422);
        }
        foreach ($validUrls as $photoUrl) {
            $this->validatePublicMediaUrl($photoUrl, 'photo');
            $this->assertMediaHostVerifiedForConnection($connection, $photoUrl);
        }
        $mediaHost = (string) (parse_url($validUrls[0], PHP_URL_HOST) ?? '');

        $response = $this->request('post', '/business/photo/publish/', $connection->access_token, [
            'business_id' => $connection->account_id,
            'photo_images' => $validUrls,
            'photo_cover_index' => (int) ($options['cover_index'] ?? 0),
            'post_info' => [
                'caption' => mb_substr(trim($caption), 0, 2200),
                'disable_comment' => !empty($options['disable_comment']),
                'auto_add_music' => !empty($options['auto_add_music']),
                'privacy_level' => (string) ($options['privacy_level'] ?? 'PUBLIC_TO_EVERYONE'),
                'is_brand_organic' => !empty($options['is_brand_organic']),
                'is_branded_content' => !empty($options['is_branded_content']),
            ],
        ]);

        $this->assertOk($response, 'TikTok Accounts API rejected photo publishing.', [
            'endpoint' => '/business/photo/publish/',
            'transfer_method' => 'PULL_FROM_URL',
            'media_host' => $mediaHost,
        ]);

        $data = (array) ($response->json('data') ?? []);
        return [
            'share_id' => $data['share_id'] ?? $data['item_id'] ?? null,
            'item_id' => $data['item_id'] ?? null,
            'data' => $data,
        ];
    }

    public function getPublishStatus(TikTokBusinessConnection $connection, string $publishId): array
    {
        $this->ensureValidToken($connection);

        $response = $this->request('get', '/business/publish/status/', $connection->access_token, [
            'business_id' => $connection->account_id,
            'publish_id' => $publishId,
        ]);

        $this->assertOk($response, 'Failed to check TikTok publish status.');
        return (array) ($response->json('data') ?? []);
    }

    public function getVideoSettings(TikTokBusinessConnection $connection): array
    {
        $this->ensureValidToken($connection);

        $response = $this->request('get', '/business/video/settings/', $connection->access_token, [
            'business_id' => $connection->account_id,
        ]);

        $this->assertOk($response, 'Failed to retrieve TikTok video publishing settings.');
        return (array) ($response->json('data') ?? []);
    }

    public function searchLocations(TikTokBusinessConnection $connection, string $keyword): array
    {
        $this->ensureValidToken($connection);

        $response = $this->request('get', '/business/publish/location/', $connection->access_token, [
            'business_id' => $connection->account_id,
            'keyword' => trim($keyword),
        ]);

        $this->assertOk($response, 'Failed to retrieve TikTok publishing locations.');
        return (array) ($response->json('data.locations') ?? $response->json('data.list') ?? $response->json('data') ?? []);
    }

    public function getHashtagSuggestions(TikTokBusinessConnection $connection, string $keyword): array
    {
        $this->ensureValidToken($connection);

        $response = $this->request('get', '/business/hashtag/suggestion/', $connection->access_token, [
            'business_id' => $connection->account_id,
            'keyword' => trim($keyword),
        ]);

        $this->assertOk($response, 'Failed to retrieve TikTok hashtag suggestions.');
        return (array) ($response->json('data.hashtags') ?? $response->json('data.list') ?? $response->json('data') ?? []);
    }

    public function authorizePost(TikTokBusinessConnection $connection, string $itemId, array $options = []): array
    {
        $this->ensureValidToken($connection);

        $response = $this->request('post', '/business/post/authorize/', $connection->access_token, [
            'business_id' => $connection->account_id,
            'item_id' => $itemId,
        ] + $options);

        $this->assertOk($response, 'Failed to authorize TikTok post.');
        return (array) ($response->json('data') ?? []);
    }

    public function getPostAuthorizationStatus(TikTokBusinessConnection $connection, string $itemId): array
    {
        $this->ensureValidToken($connection);

        $response = $this->request('get', '/business/post/authorize/status/', $connection->access_token, [
            'business_id' => $connection->account_id,
            'item_id' => $itemId,
        ]);

        $this->assertOk($response, 'Failed to retrieve post authorization status.');
        return (array) ($response->json('data') ?? []);
    }

    public function deletePostAuthorization(TikTokBusinessConnection $connection, string $itemId): array
    {
        $this->ensureValidToken($connection);

        $response = $this->request('post', '/business/post/authorize/delete/', $connection->access_token, [
            'business_id' => $connection->account_id,
            'item_id' => $itemId,
        ]);

        $this->assertOk($response, 'Failed to delete post authorization.');
        return (array) ($response->json('data') ?? []);
    }

    public function updatePostAuthorizationSetting(TikTokBusinessConnection $connection, string $itemId, array $settings): array
    {
        $this->ensureValidToken($connection);

        $response = $this->request('post', '/business/post/authorize/setting/', $connection->access_token, [
            'business_id' => $connection->account_id,
            'item_id' => $itemId,
        ] + $settings);

        $this->assertOk($response, 'Failed to update post authorization settings.');
        return (array) ($response->json('data') ?? []);
    }

    public function listCommentReplies(TikTokBusinessConnection $connection, string $videoId, string $commentId, ?string $cursor = null): array
    {
        $this->ensureValidToken($connection);

        $query = [
            'business_id' => $connection->account_id,
            'video_id' => $videoId,
            'comment_id' => $commentId,
            'max_count' => 30,
        ];
        if ($cursor !== null && $cursor !== '') {
            $query['cursor'] = $cursor;
        }

        $response = $this->request('get', '/business/comment/reply/list/', $connection->access_token, $query);
        $this->assertOk($response, 'Failed to retrieve TikTok comment replies.');

        $data = (array) ($response->json('data') ?? []);
        return [
            'replies' => (array) ($data['comments'] ?? $data['replies'] ?? $data['list'] ?? []),
            'cursor' => $data['cursor'] ?? null,
            'has_more' => (bool) ($data['has_more'] ?? false),
        ];
    }

    public function createComment(int $tenantId, TikTokBusinessConnection $connection, string $videoId, string $text): array
    {
        $this->ensureValidToken($connection);

        $trimmed = trim($text);
        if ($trimmed === '') {
            throw new RuntimeException('Comment text cannot be empty.', 422);
        }

        $response = $this->request('post', '/business/comment/create/', $connection->access_token, [
            'business_id' => $connection->account_id,
            'video_id' => $videoId,
            'text' => $trimmed,
        ]);

        $this->assertOk($response, 'TikTok rejected comment creation.');
        return (array) ($response->json('data') ?? []);
    }

    public function likeComment(TikTokBusinessConnection $connection, string $videoId, string $commentId, string $action = 'LIKE'): array
    {
        $this->ensureValidToken($connection);

        $response = $this->request('post', '/business/comment/like/', $connection->access_token, [
            'business_id' => $connection->account_id,
            'video_id' => $videoId,
            'comment_id' => $commentId,
            'action' => strtoupper($action) === 'UNLIKE' ? 'UNLIKE' : 'LIKE',
        ]);

        $this->assertOk($response, 'TikTok rejected comment like action.');
        return (array) ($response->json('data') ?? []);
    }

    public function pinComment(TikTokBusinessConnection $connection, string $videoId, string $commentId, string $action = 'PIN'): array
    {
        $this->ensureValidToken($connection);

        $response = $this->request('post', '/business/comment/pin/', $connection->access_token, [
            'business_id' => $connection->account_id,
            'video_id' => $videoId,
            'comment_id' => $commentId,
            'action' => strtoupper($action) === 'UNPIN' ? 'UNPIN' : 'PIN',
        ]);

        $this->assertOk($response, 'TikTok rejected comment pin action.');
        return (array) ($response->json('data') ?? []);
    }

    public function diagnoseAccountsToken(TikTokBusinessConnection $connection): array
    {
        $this->ensureValidToken($connection);
        $appId = (string) config('services.tiktok_business.app_id');
        $token = (string) $connection->access_token;
        $last3 = strlen($token) >= 3 ? substr($token, -3) : $token;
        $utcTime = now('UTC')->toIso8601String();

        $tokenInfoRes = Http::asJson()->acceptJson()->withOptions(['allow_redirects' => false])->timeout(12)
            ->post(self::BUSINESS_API . '/tt_user/token_info/get/', [
                'app_id' => $appId,
                'access_token' => $token,
            ]);

        $videoFields = json_encode(['item_id', 'caption', 'create_time']);
        $videoRes = $this->request('get', '/business/video/list/', $token, [
            'business_id' => $connection->account_id,
            'max_count' => 5,
            'fields' => $videoFields,
        ]);

        $profileFields = json_encode(['display_name', 'username', 'profile_image', 'followers_count']);
        $profileRes = $this->request('get', '/business/get/', $token, [
            'business_id' => $connection->account_id,
            'fields' => $profileFields,
        ]);

        return [
            'app_id' => $appId,
            'connection_id' => $connection->id,
            'business_id' => $connection->account_id,
            'username' => $connection->username ? ('@' . ltrim($connection->username, '@')) : null,
            'stored_granted_scopes' => $connection->granted_scopes,
            'access_token_last_3' => $last3,
            'utc_time' => $utcTime,
            'token_info' => [
                'endpoint' => '/open_api/v1.3/tt_user/token_info/get/',
                'http_status' => $tokenInfoRes->status(),
                'request_id' => $tokenInfoRes->json('request_id') ?: $tokenInfoRes->header('x-tt-logid'),
                'body' => $tokenInfoRes->json(),
            ],
            'video_list' => [
                'endpoint' => '/open_api/v1.3/business/video/list/',
                'http_status' => $videoRes->status(),
                'request_id' => $videoRes->json('request_id') ?: $videoRes->header('x-tt-logid'),
                'body' => $videoRes->json(),
                'masked_curl' => sprintf(
                    "curl -G 'https://business-api.tiktok.com/open_api/v1.3/business/video/list/' --header 'Access-Token: ***%s' --data-urlencode 'business_id=%s' --data-urlencode 'max_count=5' --data-urlencode 'fields=%s'",
                    $last3,
                    $connection->account_id,
                    $videoFields
                ),
            ],
            'business_get' => [
                'endpoint' => '/open_api/v1.3/business/get/',
                'http_status' => $profileRes->status(),
                'request_id' => $profileRes->json('request_id') ?: $profileRes->header('x-tt-logid'),
                'body' => $profileRes->json(),
            ],
        ];
    }

    public function defaultMediaHost(): string
    {
        $appUrl = (string) config('app.url', '');
        $host = strtolower((string) parse_url($appUrl, PHP_URL_HOST));
        if ($host !== '' && !in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return $host;
        }
        return 'crm.throbtech.com';
    }

    public function normalizeHost(string $hostOrUrl): string
    {
        $trimmed = trim($hostOrUrl);
        if ($trimmed === '') {
            throw new RuntimeException('Media domain host is required.', 422);
        }
        $candidate = str_contains($trimmed, '://') ? $trimmed : ('https://' . $trimmed);
        $host = strtolower((string) parse_url($candidate, PHP_URL_HOST));
        if ($host === '' || in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            throw new RuntimeException('Enter a valid public domain host (e.g. crm.throbtech.com).', 422);
        }
        return $host;
    }

    public function hostMatchesProperty(string $mediaHost, string $propertyHost): bool
    {
        $mediaHost = strtolower(trim($mediaHost));
        $propertyHost = strtolower(trim($propertyHost));
        if ($mediaHost === '' || $propertyHost === '') {
            return false;
        }
        return $mediaHost === $propertyHost || str_ends_with($mediaHost, '.' . $propertyHost);
    }

    public function assertMediaHostVerifiedForConnection(TikTokBusinessConnection $connection, string $mediaUrl): void
    {
        $mediaHost = strtolower((string) (parse_url($mediaUrl, PHP_URL_HOST) ?? ''));
        $verified = TikTokBusinessUrlProperty::where('tiktok_business_connection_id', $connection->id)
            ->where('status', 'verified')
            ->get();

        foreach ($verified as $prop) {
            if ($this->hostMatchesProperty($mediaHost, (string) $prop->host)) {
                return;
            }
        }

        // Auto-sync & auto-verify the shared ThrobTech media domain for newly connected customer accounts
        $detail = '';
        if ($mediaHost !== '' && $this->hostMatchesProperty($mediaHost, $this->defaultMediaHost())) {
            try {
                foreach ($this->listUrlProperties($connection) as $synced) {
                    if ($synced->status === 'verified' && $this->hostMatchesProperty($mediaHost, (string) $synced->host)) {
                        return;
                    }
                }
            } catch (RuntimeException $e) {
                $detail = $e->getMessage();
            }

            try {
                $existing = TikTokBusinessUrlProperty::where('tiktok_business_connection_id', $connection->id)
                    ->where('host', $mediaHost)
                    ->first();
                if (!$existing) {
                    $existing = $this->addUrlProperty($connection, $mediaHost);
                }
                if ($existing->status !== 'verified') {
                    $existing = $this->verifyUrlProperty($connection, $mediaHost);
                }
                if ($existing->status === 'verified') {
                    return;
                }
                $sigNote = $existing->signature ? " (DNS TXT: {$existing->signature})" : '';
                $detail = ($existing->last_error ?: "Status: {$existing->status}") . $sigNote;
            } catch (RuntimeException $e) {
                $detail = $e->getMessage();
            }
        }

        throw new RuntimeException(
            "Media domain \"{$mediaHost}\" is not verified for TikTok account \"{$connection->name}\"." . ($detail !== '' ? " {$detail}" : ' Register and verify the URL property for this account before publishing.'),
            422
        );
    }

    public function listUrlProperties(TikTokBusinessConnection $connection, int $pageSize = 50): array
    {
        $this->ensureValidToken($connection);

        $params = array_merge($this->propertyCredentialsPayload($connection), [
            'page_size' => max(1, min(100, $pageSize)),
        ]);

        $response = $this->request('get', '/business/property/list/', $connection->access_token, $params);
        $this->assertOk($response, 'Failed to list TikTok URL properties. If TikTok rejects /business/property/list/, escalate to TikTok Business API Support with this request_id.', [
            'endpoint' => '/business/property/list/',
        ]);

        $requestId = $response->json('request_id') ?: $response->header('x-tt-logid') ?: null;
        $items = (array) ($response->json('data.url_properties') ?? $response->json('data.list') ?? []);
        $synced = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $rawUrl = (string) ($item['url'] ?? $item['property_url'] ?? '');
            if ($rawUrl === '') {
                continue;
            }
            $host = $this->normalizeHost($rawUrl);
            $status = $this->mapPropertyStatus($item['property_status'] ?? $item['status'] ?? null);
            $existing = TikTokBusinessUrlProperty::where('tiktok_business_connection_id', $connection->id)
                ->where('host', $host)
                ->first();

            $attrs = [
                'tenant_id' => $connection->tenant_id,
                'business_id' => $connection->account_id,
                'property_type' => (int) ($item['property_type'] ?? 1),
                'property_id' => isset($item['property_id']) ? (string) $item['property_id'] : $existing?->property_id,
                'status' => $status,
                'last_request_id' => $requestId,
                'last_checked_at' => now(),
                'last_error' => $status === 'verified' ? null : ($item['fail_reason'] ?? $existing?->last_error),
            ];
            if (!empty($item['signature'])) {
                $attrs['signature'] = (string) $item['signature'];
            }
            if ($status === 'verified' && !$existing?->verified_at) {
                $attrs['verified_at'] = now();
            }

            $record = TikTokBusinessUrlProperty::updateOrCreate(
                ['tiktok_business_connection_id' => $connection->id, 'host' => $host],
                $attrs
            );
            $synced[] = $record;
        }

        return $synced;
    }

    public function addUrlProperty(TikTokBusinessConnection $connection, ?string $hostOrUrl = null): TikTokBusinessUrlProperty
    {
        $this->ensureValidToken($connection);
        $host = $this->normalizeHost($hostOrUrl ?: $this->defaultMediaHost());

        $payload = array_merge($this->propertyCredentialsPayload($connection), [
            'url_property_meta' => [
                'property_type' => 1,
                'url' => $host,
            ],
        ]);

        $response = $this->request('post', '/business/property/add/', $connection->access_token, $payload);
        $this->assertOk($response, 'Failed to register TikTok URL property. If /business/property/add/ is unavailable for your app, contact TikTok Business API Support with this request_id.', [
            'endpoint' => '/business/property/add/',
            'media_host' => $host,
        ]);

        $requestId = $response->json('request_id') ?: $response->header('x-tt-logid') ?: null;
        $data = (array) ($response->json('data') ?? []);
        $info = (array) ($data['url_property_info'] ?? $data);
        $status = $this->mapPropertyStatus($info['property_status'] ?? $info['status'] ?? 0);

        return TikTokBusinessUrlProperty::updateOrCreate(
            ['tiktok_business_connection_id' => $connection->id, 'host' => $host],
            [
                'tenant_id' => $connection->tenant_id,
                'business_id' => $connection->account_id,
                'property_type' => (int) ($info['property_type'] ?? 1),
                'property_id' => isset($info['property_id']) ? (string) $info['property_id'] : null,
                'signature' => isset($info['signature']) ? (string) $info['signature'] : null,
                'status' => $status,
                'last_error' => null,
                'last_request_id' => $requestId,
                'verified_at' => $status === 'verified' ? now() : null,
                'last_checked_at' => now(),
            ]
        );
    }

    public function verifyUrlProperty(TikTokBusinessConnection $connection, ?string $hostOrUrl = null): TikTokBusinessUrlProperty
    {
        $this->ensureValidToken($connection);
        $host = $this->normalizeHost($hostOrUrl ?: $this->defaultMediaHost());

        $existing = TikTokBusinessUrlProperty::where('tiktok_business_connection_id', $connection->id)
            ->where('host', $host)
            ->first();

        $payload = array_merge($this->propertyCredentialsPayload($connection), array_filter([
            'property_id' => $existing?->property_id,
            'url' => $host,
            'url_property_meta' => [
                'property_type' => $existing?->property_type ?? 1,
                'url' => $host,
            ],
        ], fn ($v) => $v !== null && $v !== ''));

        $response = $this->request('post', '/business/property/verify/', $connection->access_token, $payload);
        $this->assertOk($response, 'Failed to verify TikTok URL property.', [
            'endpoint' => '/business/property/verify/',
            'media_host' => $host,
        ]);

        $requestId = $response->json('request_id') ?: $response->header('x-tt-logid') ?: null;
        $data = (array) ($response->json('data') ?? []);
        $info = (array) ($data['url_property_info'] ?? $data);
        $status = $this->mapPropertyStatus($info['property_status'] ?? $info['status'] ?? 0);
        $failReason = $status === 'verified'
            ? null
            : (string) ($info['fail_reason'] ?? $info['message'] ?? ($status === 'failed' ? 'DNS TXT record verification failed. Confirm the TXT record has propagated and retry.' : 'DNS TXT record verification is pending propagation.'));

        return TikTokBusinessUrlProperty::updateOrCreate(
            ['tiktok_business_connection_id' => $connection->id, 'host' => $host],
            [
                'tenant_id' => $connection->tenant_id,
                'business_id' => $connection->account_id,
                'property_type' => (int) ($info['property_type'] ?? $existing?->property_type ?? 1),
                'property_id' => isset($info['property_id']) ? (string) $info['property_id'] : $existing?->property_id,
                'signature' => isset($info['signature']) ? (string) $info['signature'] : $existing?->signature,
                'status' => $status,
                'last_error' => $failReason,
                'last_request_id' => $requestId,
                'verified_at' => $status === 'verified' ? ($existing?->verified_at ?? now()) : null,
                'last_checked_at' => now(),
            ]
        );
    }

    private function propertyCredentialsPayload(TikTokBusinessConnection $connection): array
    {
        return array_filter([
            'business_id' => $connection->account_id,
            'app_id' => config('services.tiktok_business.app_id'),
            'secret' => config('services.tiktok_business.app_secret'),
        ], fn ($v) => $v !== null && $v !== '');
    }

    private function mapPropertyStatus(mixed $rawStatus): string
    {
        if (is_numeric($rawStatus)) {
            return match ((int) $rawStatus) {
                1 => 'verified',
                2 => 'failed',
                default => 'pending',
            };
        }
        $normalized = strtoupper(trim((string) $rawStatus));
        return match ($normalized) {
            'VERIFIED', 'SUCCESS', 'ACTIVE' => 'verified',
            'FAILED', 'REJECTED', 'ERROR' => 'failed',
            default => 'pending',
        };
    }

    /**
     * Promote a qualified TikTok video comment into a CRM lead (never treats every comment as a lead).
     */
    public function promoteCommentToLead(int $tenantId, SocialComment $comment): array
    {
        $connId = (int) ($comment->metadata['tiktok_business_connection_id'] ?? 0);
        $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->find($connId);

        $text = (string) $comment->message;
        $email = preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text, $m) ? strtolower($m[0]) : null;
        $phone = preg_match('/(?:\+?\d[\d\s\-()]{7,18}\d)/', $text, $pm) ? trim($pm[0]) : null;

        $linkedConv = \App\Models\SocialConversation::where('tenant_id', $tenantId)
            ->where('platform', 'tiktok_business')
            ->where('participant_id', (string) ($comment->commenter_id ?? ''))
            ->first();

        return app(TikTokLeadGenService::class)->ingestInboundLead($tenantId, [
            'platform_account_id' => $connection?->account_id ?? (string) ($comment->metadata['business_id'] ?? ''),
            'platform_user_id' => (string) ($comment->commenter_id ?: ('comment_' . $comment->comment_id)),
            'platform_conversation_id' => $linkedConv?->platform_conversation_id,
            'social_conversation_id' => $linkedConv?->id,
            'lead_id' => 'tt_comment_' . $comment->comment_id,
            'lead_source' => 'TikTok → Organic',
            'source_type' => 'comment',
            'full_name' => $comment->commenter_name ?: null,
            'email' => $email,
            'phone' => $phone,
            'message' => $text,
            'custom_fields' => array_filter([
                'video_id' => $comment->post_id,
                'comment_id' => $comment->comment_id,
                'comment_created_at' => $comment->created_time?->toIso8601String(),
            ]),
            'raw_payload' => [
                'comment_id' => $comment->comment_id,
                'video_id' => $comment->post_id,
                'commenter_id' => $comment->commenter_id,
                'commenter_name' => $comment->commenter_name,
                'message' => $text,
            ],
        ]);
    }

    private function request(string $method, string $path, #[\SensitiveParameter] string $accessToken, array $params = []): Response
    {
        $client = Http::acceptJson()
            ->withOptions(['allow_redirects' => false])
            ->timeout(15)
            ->retry(2, 250, fn ($exception, $request) => $exception instanceof \Illuminate\Http\Client\ConnectionException, throw: false)
            ->withHeaders(['Access-Token' => $accessToken]);

        $url = self::BUSINESS_API . $path;
        return $method === 'post' ? $client->post($url, $params) : $client->get($url, $params);
    }

    private function validatePublicMediaUrl(string $url, string $kind = 'media'): void
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            throw new RuntimeException("TikTok Business {$kind} publishing requires a valid publicly accessible HTTPS URL.", 422);
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($scheme !== 'https' || $host === '' || in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            Log::warning('[TikTokAccountsApi] Media URL failed public HTTPS validation', [
                'transfer_method' => 'PULL_FROM_URL',
                'media_host' => $host ?: null,
                'scheme' => $scheme ?: null,
            ]);
            throw new RuntimeException(
                "TikTok Business {$kind} publishing requires a publicly reachable HTTPS URL (host: " . ($host ?: 'unknown') . ').',
                422
            );
        }
    }

    private function assertOk(Response $response, string $fallbackMessage, array $context = []): void
    {
        $code = $response->json('code');
        $message = (string) ($response->json('message') ?? '');
        $requestId = $response->json('request_id') ?: $response->header('x-tt-logid') ?: null;

        if ($response->successful() && ($code === null || $code === 0)) {
            return;
        }

        Log::warning('[TikTokAccountsApi] API error', array_filter([
            'http_status' => $response->status(),
            'tiktok_code' => $code,
            'tiktok_message' => $message ?: $fallbackMessage,
            'request_id' => $requestId,
            'endpoint' => $context['endpoint'] ?? null,
            'transfer_method' => $context['transfer_method'] ?? null,
            'media_host' => $context['media_host'] ?? null,
        ], fn ($v) => $v !== null && $v !== ''));

        if ($message !== '' && (str_contains(strtolower($message), 'pull_from_url') || str_contains(strtolower($message), 'ownership'))) {
            $hostNote = !empty($context['media_host']) ? " Verify domain \"{$context['media_host']}\" in your TikTok Developer Portal." : '';
            throw new RuntimeException($message . $hostNote, $response->status() ?: 422);
        }
        if ($response->status() === 429) {
            throw new RuntimeException('TikTok API rate limit reached. Please retry shortly.', 429);
        }
        if ($response->status() === 401 || in_array($code, [40102, 40105], true)) {
            throw new RuntimeException('TikTok Accounts API token expired or was revoked. Re-authorize your account.', 401);
        }
        if ($response->status() === 403 || in_array($code, [40001, 40002, 40301], true)) {
            throw new RuntimeException($message ?: 'TikTok Accounts API permission missing or pending app approval.', 403);
        }

        throw new RuntimeException($message ?: $fallbackMessage, $response->status() ?: 422);
    }

    private function ensureValidToken(TikTokBusinessConnection $connection): void
    {
        if (!$connection->access_token) {
            throw new RuntimeException('TikTok Accounts API account must be authorized first.', 401);
        }
        if ($connection->expires_at && $connection->expires_at->isPast()) {
            if (!$connection->refresh_token || !$this->oauth->refreshMessagingToken($connection)) {
                throw new RuntimeException('TikTok Accounts API token expired. Re-authorize your account.', 401);
            }
            $connection->refresh();
        }
    }
}
