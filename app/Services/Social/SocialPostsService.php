<?php

namespace App\Services\Social;

use App\Models\SocialAccount;
use App\Models\SocialPostTarget;
use App\Models\SocialPublishLog;
use App\Models\TikTokBusinessConnection;
use App\Models\TikTokConnection;
use App\Models\TikTokPost;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SocialPostsService
{
    public function __construct(
        private TikTokAccountsApiService $tiktokAccountsApi,
        private TikTokPosting $tiktokPosting,
        private MetaGraphApiService $metaApi,
        private SocialAnalyticsService $analyticsService
    ) {}

    public function overview(int $tenantId, array $filters = []): array
    {
        $metaAccounts = SocialAccount::forTenant($tenantId)->active()->get();
        $ttLoginAccounts = TikTokConnection::where('tenant_id', $tenantId)->get();
        $ttBizAccounts = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->get();

        $accountsList = [];
        foreach ($metaAccounts as $ma) {
            $accountsList[] = [
                'key' => $ma->platform . ':' . $ma->id,
                'id' => $ma->id,
                'platform' => $ma->platform,
                'name' => $ma->name,
                'username' => $ma->username ?: $ma->name,
                'avatar_url' => $ma->profile_picture_url,
                'status' => 'connected',
            ];
        }
        foreach ($ttLoginAccounts as $tt) {
            $accountsList[] = [
                'key' => 'tiktok_login:' . $tt->id,
                'id' => $tt->id,
                'platform' => 'tiktok',
                'name' => $tt->name,
                'username' => $tt->name,
                'avatar_url' => null,
                'status' => $this->tiktokPosting->connectionState($tt),
            ];
        }
        foreach ($ttBizAccounts as $biz) {
            $accountsList[] = [
                'key' => 'tiktok_biz:' . $biz->id,
                'id' => $biz->id,
                'platform' => 'tiktok',
                'name' => $biz->name,
                'username' => $biz->username ?: $biz->name,
                'avatar_url' => $biz->avatar_url,
                'status' => $biz->status,
            ];
        }

        $platformFilter = (string) ($filters['platform'] ?? 'all');
        $accountFilter = (string) ($filters['account_key'] ?? 'all');
        $statusFilter = (string) ($filters['status'] ?? 'all');
        $sourceFilter = (string) ($filters['source'] ?? 'all');
        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        $dateRange = (string) ($filters['date_range'] ?? 'all');
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(48, (int) ($filters['per_page'] ?? 12)));

        $items = collect();

        // 1. ThrobTech Planner Posts (Facebook, Instagram, TikTok)
        $targets = SocialPostTarget::forTenant($tenantId)
            ->with(['post.media', 'account:id,platform,name,username,profile_picture_url'])
            ->latest('id')
            ->get();

        $targetLogs = $targets->isNotEmpty()
            ? SocialPublishLog::where('tenant_id', $tenantId)
                ->whereIn('post_target_id', $targets->pluck('id'))
                ->latest('id')
                ->get()
                ->groupBy('post_target_id')
            : collect();

        $ttLoginMap = $ttLoginAccounts->keyBy('id');
        $ttBizMap = $ttBizAccounts->keyBy('id');

        foreach ($targets as $target) {
            $post = $target->post;
            if (!$post) {
                continue;
            }

            $normalizedPlatform = in_array($target->platform, ['tiktok', 'tiktok_business'], true) ? 'tiktok' : $target->platform;
            if (!in_array($normalizedPlatform, ['facebook', 'instagram', 'tiktok'], true)) {
                continue;
            }

            $meta = (array) ($target->metadata ?? []);
            if ($normalizedPlatform === 'tiktok') {
                $isBiz = $target->platform === 'tiktok_business';
                $connId = (int) ($isBiz ? ($meta['tiktok_business_connection_id'] ?? 0) : ($meta['tiktok_connection_id'] ?? 0));
                $acc = $isBiz ? $ttBizMap->get($connId) : $ttLoginMap->get($connId);
                $accountKey = ($isBiz ? 'tiktok_biz:' : 'tiktok_login:') . $connId;
                $accountName = $acc?->name ?? ($meta['account_name'] ?? 'TikTok Account');
                $accountUsername = ($isBiz && $acc?->username) ? $acc->username : $accountName;
                $accountAvatar = $isBiz ? ($acc?->avatar_url ?? null) : null;
            } else {
                $acc = $target->account;
                $accountKey = $normalizedPlatform . ':' . $target->social_account_id;
                $accountName = $acc?->name ?? ucfirst($normalizedPlatform) . ' Account';
                $accountUsername = $acc?->username ?: $accountName;
                $accountAvatar = $acc?->profile_picture_url;
            }

            $media = $post->media->firstWhere('media_type', 'video') ?? $post->media->first();
            $normalizedStatus = match (true) {
                $target->status === SocialPostTarget::STATUS_PUBLISHED => 'published',
                $target->status === SocialPostTarget::STATUS_FAILED => 'failed',
                $post->status === 'scheduled' => 'scheduled',
                $post->status === 'draft' => 'draft',
                default => 'processing',
            };

            $metrics = is_array($target->metrics) ? $target->metrics : null;
            $hasMetrics = $metrics !== null && (
                isset($metrics['views']) || isset($metrics['impressions']) || isset($metrics['likes'])
                || isset($metrics['comments']) || isset($metrics['shares'])
            );

            $ttOpts = (array) ($post->options['tiktok'] ?? []);
            $logs = ($targetLogs->get($target->id) ?? collect())->map(fn ($l) => [
                'timestamp' => $l->created_at?->toIso8601String(),
                'status' => $l->status,
                'message' => $l->message,
            ])->values()->all();

            $sourceLabel = $normalizedStatus === 'published'
                ? 'Published via ThrobTech'
                : 'Created in ThrobTech';

            $items->push([
                'uid' => 'planner:' . $target->id,
                'id' => $target->id,
                'social_post_id' => $post->id,
                'platform' => $normalizedPlatform,
                'source' => 'throbtech',
                'source_label' => $sourceLabel,
                'account_key' => $accountKey,
                'account_name' => $accountName,
                'account_username' => $accountUsername,
                'account_avatar' => $accountAvatar,
                'caption' => (string) ($post->content ?? ''),
                'media_type' => $media?->media_type ?? 'text',
                'media_url' => $media?->url,
                'thumbnail_url' => $media?->media_type === 'image' ? $media->url : null,
                'share_url' => $target->platform_post_url,
                'duration' => null,
                'workflow' => $ttOpts['workflow'] ?? 'direct',
                'status' => $normalizedStatus,
                'raw_status' => $target->status,
                'privacy' => $ttOpts['privacy'] ?? ($normalizedPlatform === 'tiktok' ? null : 'PUBLIC'),
                'platform_post_id' => $target->platform_post_id,
                'published_at' => ($target->published_at ?? $post->scheduled_at ?? $post->created_at)?->toIso8601String(),
                'scheduled_at' => $post->scheduled_at?->toIso8601String(),
                'api_message' => $target->error_message,
                'can_edit' => $normalizedStatus === 'draft',
                'can_retry' => $normalizedStatus === 'failed',
                'can_delete' => in_array($normalizedStatus, ['draft', 'scheduled', 'failed'], true),
                'metrics' => $hasMetrics ? [
                    'views' => $metrics['views'] ?? $metrics['impressions'] ?? null,
                    'likes' => $metrics['likes'] ?? null,
                    'comments' => $metrics['comments'] ?? null,
                    'shares' => $metrics['shares'] ?? null,
                ] : null,
                'metrics_available' => $hasMetrics,
                'history' => $logs,
            ]);
        }

        // 2. Local TikTokPost records (Content Posting API Direct Post & Drafts)
        $ttPosts = TikTokPost::where('tenant_id', $tenantId)->latest('id')->get();
        foreach ($ttPosts as $ttPost) {
            $acc = $ttLoginMap->get($ttPost->connection_id);
            $settings = (array) ($ttPost->settings ?? []);
            $normalizedStatus = match ($ttPost->status) {
                'published' => 'published',
                'draft_delivered' => 'draft',
                'failed', 'unconfirmed' => 'failed',
                default => $ttPost->workflow === 'draft' ? 'draft' : 'processing',
            };

            $items->push([
                'uid' => 'tt_post:' . $ttPost->id,
                'id' => $ttPost->id,
                'social_post_id' => null,
                'platform' => 'tiktok',
                'source' => 'throbtech',
                'source_label' => $normalizedStatus === 'published' ? 'Published via ThrobTech' : 'Created in ThrobTech',
                'account_key' => 'tiktok_login:' . $ttPost->connection_id,
                'account_name' => $acc?->name ?? 'TikTok Account',
                'account_username' => $acc?->name ?? 'tiktok',
                'account_avatar' => null,
                'caption' => (string) ($settings['caption'] ?? ''),
                'media_type' => 'video',
                'media_url' => null,
                'thumbnail_url' => null,
                'share_url' => null,
                'duration' => isset($settings['duration']) ? (float) $settings['duration'] : null,
                'workflow' => $ttPost->workflow,
                'status' => $normalizedStatus,
                'raw_status' => $ttPost->status,
                'privacy' => $settings['privacy'] ?? null,
                'platform_post_id' => $ttPost->status === 'published' ? $ttPost->publish_id : $ttPost->publish_id,
                'published_at' => $ttPost->created_at?->toIso8601String(),
                'scheduled_at' => null,
                'api_message' => $ttPost->message,
                'can_edit' => false,
                'can_retry' => false,
                'can_delete' => false,
                'metrics' => null,
                'metrics_available' => false,
                'history' => [[
                    'timestamp' => $ttPost->updated_at?->toIso8601String(),
                    'status' => $ttPost->status,
                    'message' => $ttPost->message ?: ($ttPost->workflow === 'draft' ? 'Draft upload request recorded' : 'Direct post request recorded'),
                ]],
            ]);
        }

        // 3. External Platform APIs (TikTok video.list + Meta Facebook/Instagram posts), deduplicated
        $platformStatus = [
            'tiktok' => $this->fetchTikTokApiVideos($tenantId, $ttBizAccounts, $ttLoginAccounts, $items),
            'facebook' => $this->fetchMetaApiPosts($tenantId, $metaAccounts->where('platform', 'facebook'), 'facebook', $items),
            'instagram' => $this->fetchMetaApiPosts($tenantId, $metaAccounts->where('platform', 'instagram'), 'instagram', $items),
        ];

        // Scope by account, search, and date for platform tab counts
        $prePlatform = $items->filter(function (array $item) use ($accountFilter, $sourceFilter, $search, $dateRange) {
            if ($accountFilter !== 'all' && $item['account_key'] !== $accountFilter) {
                return false;
            }
            if ($sourceFilter !== 'all' && $item['source'] !== $sourceFilter) {
                return false;
            }
            if ($search !== '') {
                $haystack = mb_strtolower($item['caption'] . ' ' . ($item['platform_post_id'] ?? '') . ' ' . $item['account_username']);
                if (!str_contains($haystack, $search)) {
                    return false;
                }
            }
            if ($dateRange !== 'all' && !empty($item['published_at'])) {
                $days = match ($dateRange) {
                    '7d' => 7,
                    '30d' => 30,
                    '90d' => 90,
                    default => null,
                };
                if ($days !== null && Carbon::parse($item['published_at'])->lt(now()->subDays($days))) {
                    return false;
                }
            }
            return true;
        })->values();

        $platformCounts = [
            'all' => $prePlatform->count(),
            'tiktok' => $prePlatform->where('platform', 'tiktok')->count(),
            'facebook' => $prePlatform->where('platform', 'facebook')->count(),
            'instagram' => $prePlatform->where('platform', 'instagram')->count(),
        ];

        $platformScoped = $platformFilter !== 'all'
            ? $prePlatform->where('platform', $platformFilter)->values()
            : $prePlatform;

        $summary = [
            'total' => $platformScoped->count(),
            'published' => $platformScoped->where('status', 'published')->count(),
            'drafts' => $platformScoped->where('status', 'draft')->count(),
            'scheduled' => $platformScoped->where('status', 'scheduled')->count(),
            'failed' => $platformScoped->where('status', 'failed')->count(),
        ];

        $filtered = ($statusFilter !== 'all'
            ? $platformScoped->where('status', $statusFilter)
            : $platformScoped)
            ->sortByDesc(fn (array $item) => $item['published_at'] ?? '')
            ->values();

        $totalFiltered = $filtered->count();
        $lastPage = max(1, (int) ceil($totalFiltered / $perPage));
        $page = min($page, $lastPage);
        $paged = $filtered->slice(($page - 1) * $perPage, $perPage)->values()->all();

        return [
            'accounts' => $accountsList,
            'platform_counts' => $platformCounts,
            'summary' => $summary,
            'platform_status' => $platformStatus,
            'posts' => $paged,
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $totalFiltered,
            ],
            'last_synced_at' => now()->toIso8601String(),
        ];
    }

    public function refresh(int $tenantId): array
    {
        $ttBizAccounts = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->get();
        foreach ($ttBizAccounts as $biz) {
            Cache::forget("social_posts_tt_api:{$tenantId}:{$biz->id}");
        }

        $metaAccounts = SocialAccount::forTenant($tenantId)->active()->get();
        foreach ($metaAccounts as $ma) {
            Cache::forget("social_posts_meta_api:{$tenantId}:{$ma->id}");
        }

        try {
            $this->analyticsService->syncLiveMetrics($tenantId);
        } catch (Throwable) {
            // Non-blocking refresh
        }

        return $this->overview($tenantId);
    }

    private function fetchTikTokApiVideos(int $tenantId, Collection $bizAccounts, Collection $loginAccounts, Collection $items): array
    {
        $sandbox = (bool) config('services.tiktok.sandbox') || (bool) config('services.tiktok_business.sandbox');
        if ($bizAccounts->isEmpty()) {
            return [
                'available' => false,
                'sandbox' => $sandbox,
                'reason' => $loginAccounts->isEmpty()
                    ? 'No TikTok account connected.'
                    : 'TikTok video listing requires the video.list scope (TikTok Accounts API). Local ThrobTech posts and drafts are shown below.',
            ];
        }

        $knownIds = $items->where('platform', 'tiktok')->pluck('platform_post_id')->filter()->flip();
        $anySuccess = false;
        $lastError = null;

        foreach ($bizAccounts as $biz) {
            $scopes = array_map('strtolower', (array) ($biz->granted_scopes ?? []));
            if (!$biz->access_token || (!empty($scopes) && !in_array('video.list', $scopes, true))) {
                $lastError = 'TikTok Accounts API requires authorization with video.list scope.';
                continue;
            }
            try {
                $res = Cache::remember("social_posts_tt_api:{$tenantId}:{$biz->id}", now()->addMinutes(5), fn () => $this->tiktokAccountsApi->listVideos($biz, null, 20));
                $anySuccess = true;
                foreach ((array) ($res['videos'] ?? []) as $video) {
                    $itemId = (string) ($video['item_id'] ?? $video['id'] ?? '');
                    if ($itemId === '' || $knownIds->has($itemId)) {
                        continue;
                    }
                    $knownIds->put($itemId, true);
                    $hasMetrics = isset($video['video_views']) || isset($video['likes']) || isset($video['comments']) || isset($video['shares']);
                    $createdAt = isset($video['create_time']) ? Carbon::createFromTimestamp((int) $video['create_time'])->toIso8601String() : null;

                    $items->push([
                        'uid' => 'tt_api:' . $biz->id . ':' . $itemId,
                        'id' => $itemId,
                        'social_post_id' => null,
                        'platform' => 'tiktok',
                        'source' => 'platform_api',
                        'source_label' => 'Retrieved from TikTok API',
                        'account_key' => 'tiktok_biz:' . $biz->id,
                        'account_name' => $biz->name,
                        'account_username' => $biz->username ?: $biz->name,
                        'account_avatar' => $biz->avatar_url,
                        'caption' => (string) ($video['caption'] ?? $video['title'] ?? ''),
                        'media_type' => 'video',
                        'media_url' => null,
                        'thumbnail_url' => $video['thumbnail_url'] ?? $video['cover_image_url'] ?? null,
                        'share_url' => $video['share_url'] ?? null,
                        'duration' => isset($video['duration']) ? (float) $video['duration'] : null,
                        'workflow' => 'direct',
                        'status' => 'published',
                        'raw_status' => 'PUBLISHED',
                        'privacy' => 'PUBLIC',
                        'platform_post_id' => $itemId,
                        'published_at' => $createdAt,
                        'scheduled_at' => null,
                        'api_message' => null,
                        'can_edit' => false,
                        'can_retry' => false,
                        'can_delete' => false,
                        'metrics' => $hasMetrics ? [
                            'views' => isset($video['video_views']) ? (int) $video['video_views'] : null,
                            'likes' => isset($video['likes']) ? (int) $video['likes'] : null,
                            'comments' => isset($video['comments']) ? (int) $video['comments'] : null,
                            'shares' => isset($video['shares']) ? (int) $video['shares'] : null,
                        ] : null,
                        'metrics_available' => $hasMetrics,
                        'history' => [['timestamp' => $createdAt, 'status' => 'published', 'message' => 'Retrieved from TikTok Accounts API']],
                    ]);
                }
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
            }
        }

        return ['available' => $anySuccess, 'sandbox' => $sandbox, 'reason' => $anySuccess ? null : $lastError];
    }

    private function fetchMetaApiPosts(int $tenantId, Collection $accounts, string $platform, Collection $items): array
    {
        if ($accounts->isEmpty()) {
            return ['available' => false, 'reason' => 'No ' . ucfirst($platform) . ' account connected.'];
        }

        $knownIds = $items->where('platform', $platform)->pluck('platform_post_id')->filter()->flip();
        $anySuccess = false;
        $lastError = null;

        foreach ($accounts as $acc) {
            if (!$acc->access_token) {
                continue;
            }
            try {
                $posts = Cache::remember("social_posts_meta_api:{$tenantId}:{$acc->id}", now()->addMinutes(5), fn () => $this->metaApi->getAccountPosts($platform, $acc->account_id, $acc->access_token, 15));
                $anySuccess = true;
                foreach ($posts as $raw) {
                    $pid = (string) ($raw['id'] ?? '');
                    if ($pid === '' || $knownIds->has($pid)) {
                        continue;
                    }
                    $knownIds->put($pid, true);
                    $created = $platform === 'facebook' ? ($raw['created_time'] ?? null) : ($raw['timestamp'] ?? null);
                    $publishedAt = $created ? Carbon::parse($created)->toIso8601String() : null;
                    $likes = $platform === 'facebook' ? ($raw['likes']['summary']['total_count'] ?? null) : ($raw['like_count'] ?? null);
                    $comments = $platform === 'facebook' ? ($raw['comments']['summary']['total_count'] ?? null) : ($raw['comments_count'] ?? null);
                    $shares = $platform === 'facebook' ? ($raw['shares']['count'] ?? null) : null;
                    $hasMetrics = $likes !== null || $comments !== null || $shares !== null;

                    $items->push([
                        'uid' => $platform . '_api:' . $acc->id . ':' . $pid,
                        'id' => $pid,
                        'social_post_id' => null,
                        'platform' => $platform,
                        'source' => 'platform_api',
                        'source_label' => 'Retrieved from ' . ucfirst($platform) . ' API',
                        'account_key' => $platform . ':' . $acc->id,
                        'account_name' => $acc->name,
                        'account_username' => $acc->username ?: $acc->name,
                        'account_avatar' => $acc->profile_picture_url,
                        'caption' => (string) ($platform === 'facebook' ? ($raw['message'] ?? '') : ($raw['caption'] ?? '')),
                        'media_type' => strtolower((string) ($raw['media_type'] ?? ($raw['full_picture'] ?? null ? 'image' : 'text'))) === 'video' ? 'video' : 'image',
                        'media_url' => $raw['media_url'] ?? $raw['full_picture'] ?? null,
                        'thumbnail_url' => $raw['thumbnail_url'] ?? $raw['media_url'] ?? $raw['full_picture'] ?? null,
                        'share_url' => $raw['permalink_url'] ?? $raw['permalink'] ?? null,
                        'duration' => null,
                        'workflow' => 'direct',
                        'status' => 'published',
                        'raw_status' => 'PUBLISHED',
                        'privacy' => 'PUBLIC',
                        'platform_post_id' => $pid,
                        'published_at' => $publishedAt,
                        'scheduled_at' => null,
                        'api_message' => null,
                        'can_edit' => false,
                        'can_retry' => false,
                        'can_delete' => false,
                        'metrics' => $hasMetrics ? [
                            'views' => null,
                            'likes' => $likes !== null ? (int) $likes : null,
                            'comments' => $comments !== null ? (int) $comments : null,
                            'shares' => $shares !== null ? (int) $shares : null,
                        ] : null,
                        'metrics_available' => $hasMetrics,
                        'history' => [['timestamp' => $publishedAt, 'status' => 'published', 'message' => 'Retrieved from Meta Graph API']],
                    ]);
                }
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
            }
        }

        return ['available' => $anySuccess, 'reason' => $anySuccess ? null : $lastError];
    }
}
