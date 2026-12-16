<?php

namespace App\Services\Social;

use App\Models\SocialPostTarget;
use App\Models\SocialPublishLog;
use App\Models\TikTokBusinessConnection;
use App\Models\TikTokConnection;
use App\Models\TikTokPost;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

class TikTokPostsService
{
    public function __construct(
        private TikTokAccountsApiService $accountsApi,
        private TikTokPosting $posting
    ) {}

    public function overview(int $tenantId, array $filters = []): array
    {
        $loginAccounts = TikTokConnection::where('tenant_id', $tenantId)->get();
        $businessAccounts = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->get();

        $accountsList = [];
        foreach ($loginAccounts as $acc) {
            $accountsList[] = [
                'key' => 'login:' . $acc->id,
                'id' => $acc->id,
                'type' => 'login_kit',
                'name' => $acc->name,
                'username' => $acc->name,
                'avatar_url' => null,
                'status' => $this->posting->connectionState($acc),
                'granted_scopes' => $acc->granted_scopes ?? [],
            ];
        }
        foreach ($businessAccounts as $biz) {
            $accountsList[] = [
                'key' => 'biz:' . $biz->id,
                'id' => $biz->id,
                'type' => 'accounts_api',
                'name' => $biz->name,
                'username' => $biz->username ?: $biz->name,
                'avatar_url' => $biz->avatar_url,
                'status' => $biz->status,
                'granted_scopes' => $biz->granted_scopes ?? [],
            ];
        }

        $accountFilter = (string) ($filters['account_key'] ?? 'all');
        $statusFilter = (string) ($filters['status'] ?? 'all');
        $sourceFilter = (string) ($filters['source'] ?? 'all');
        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        $dateRange = (string) ($filters['date_range'] ?? 'all');
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(48, (int) ($filters['per_page'] ?? 12)));

        $items = collect();

        // 1. Local TikTokPost records (Direct Post & Draft uploads)
        $ttPosts = TikTokPost::where('tenant_id', $tenantId)->latest('id')->get();
        $loginMap = $loginAccounts->keyBy('id');

        foreach ($ttPosts as $post) {
            $acc = $loginMap->get($post->connection_id);
            $settings = (array) ($post->settings ?? []);
            $normalizedStatus = $this->normalizeTikTokPostStatus($post->status, $post->workflow);
            $accKey = 'login:' . $post->connection_id;

            $items->push([
                'uid' => 'tt_post:' . $post->id,
                'id' => $post->id,
                'source' => 'throbtech',
                'source_label' => 'ThrobTech',
                'account_key' => $accKey,
                'account_id' => $post->connection_id,
                'account_name' => $acc?->name ?? 'TikTok Account',
                'account_username' => $acc?->name ?? 'tiktok',
                'account_avatar' => null,
                'caption' => (string) ($settings['caption'] ?? ''),
                'thumbnail_url' => null,
                'video_url' => null,
                'share_url' => null,
                'duration' => isset($settings['duration']) ? (float) $settings['duration'] : null,
                'video_size' => $post->video_size,
                'workflow' => $post->workflow,
                'status' => $normalizedStatus,
                'raw_status' => $post->status,
                'privacy' => $settings['privacy'] ?? null,
                'interactions' => [
                    'comment' => $settings['comment'] ?? null,
                    'duet' => $settings['duet'] ?? null,
                    'stitch' => $settings['stitch'] ?? null,
                ],
                'commercial' => [
                    'own_brand' => (bool) ($settings['own_brand'] ?? false),
                    'branded' => (bool) ($settings['branded'] ?? false),
                ],
                'platform_video_id' => $post->status === 'published' ? $post->publish_id : null,
                'publish_id' => $post->publish_id,
                'published_at' => $post->created_at?->toIso8601String(),
                'scheduled_at' => null,
                'api_message' => $post->message,
                'metrics' => null,
                'metrics_available' => false,
                'history' => [[
                    'timestamp' => $post->updated_at?->toIso8601String(),
                    'status' => $post->status,
                    'message' => $post->message ?: ($post->workflow === 'draft' ? 'Draft upload request recorded' : 'Direct post request recorded'),
                ]],
            ]);
        }

        // 2. Local SocialPostTarget records targeting TikTok / TikTok Business
        $targets = SocialPostTarget::forTenant($tenantId)
            ->whereIn('platform', ['tiktok', 'tiktok_business'])
            ->with(['post.media'])
            ->latest('id')
            ->get();

        $bizMap = $businessAccounts->keyBy('id');
        $targetLogs = $targets->isNotEmpty()
            ? SocialPublishLog::where('tenant_id', $tenantId)
                ->whereIn('post_target_id', $targets->pluck('id'))
                ->latest('id')
                ->get()
                ->groupBy('post_target_id')
            : collect();

        foreach ($targets as $target) {
            $post = $target->post;
            if (!$post) {
                continue;
            }
            $meta = (array) ($target->metadata ?? []);
            $isBiz = $target->platform === 'tiktok_business';
            $connId = (int) ($isBiz ? ($meta['tiktok_business_connection_id'] ?? 0) : ($meta['tiktok_connection_id'] ?? 0));
            $acc = $isBiz ? $bizMap->get($connId) : $loginMap->get($connId);
            $accKey = ($isBiz ? 'biz:' : 'login:') . $connId;
            $video = $post->media->firstWhere('media_type', 'video') ?? $post->media->first();

            $normalizedStatus = match (true) {
                $target->status === SocialPostTarget::STATUS_PUBLISHED => 'published',
                $target->status === SocialPostTarget::STATUS_FAILED => 'failed',
                $post->status === 'scheduled' => 'scheduled',
                $post->status === 'draft' => 'draft',
                default => 'processing',
            };

            $metrics = is_array($target->metrics) ? $target->metrics : null;
            $hasMetrics = $metrics !== null && (isset($metrics['views']) || isset($metrics['likes']) || isset($metrics['comments']) || isset($metrics['shares']));
            $ttOpts = (array) ($post->options['tiktok'] ?? []);

            $logs = ($targetLogs->get($target->id) ?? collect())->map(fn ($l) => [
                'timestamp' => $l->created_at?->toIso8601String(),
                'status' => $l->status,
                'message' => $l->message,
            ])->values()->all();

            $items->push([
                'uid' => 'planner:' . $target->id,
                'id' => $target->id,
                'source' => 'throbtech',
                'source_label' => 'ThrobTech',
                'account_key' => $accKey,
                'account_id' => $connId,
                'account_name' => $acc?->name ?? ($meta['account_name'] ?? 'TikTok Account'),
                'account_username' => ($isBiz && $acc?->username) ? $acc->username : ($acc?->name ?? ($meta['account_name'] ?? 'tiktok')),
                'account_avatar' => $isBiz ? ($acc?->avatar_url ?? null) : null,
                'caption' => (string) ($post->content ?? ''),
                'thumbnail_url' => null,
                'video_url' => $video?->url,
                'share_url' => $target->platform_post_url,
                'duration' => null,
                'video_size' => $video?->file_size,
                'workflow' => $ttOpts['workflow'] ?? 'direct',
                'status' => $normalizedStatus,
                'raw_status' => $target->status,
                'privacy' => $ttOpts['privacy'] ?? null,
                'interactions' => [
                    'comment' => $ttOpts['comment'] ?? null,
                    'duet' => $ttOpts['duet'] ?? null,
                    'stitch' => $ttOpts['stitch'] ?? null,
                ],
                'commercial' => [
                    'own_brand' => (bool) ($ttOpts['own_brand'] ?? false),
                    'branded' => false,
                ],
                'platform_video_id' => $target->platform_post_id,
                'publish_id' => $target->platform_post_id,
                'published_at' => ($target->published_at ?? $post->scheduled_at ?? $post->created_at)?->toIso8601String(),
                'scheduled_at' => $post->scheduled_at?->toIso8601String(),
                'api_message' => $target->error_message,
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

        // 3. TikTok API Videos (via connected Accounts API with video.list scope)
        $apiStatus = $this->fetchApiVideos($tenantId, $businessAccounts, $loginAccounts, $items);

        // Apply account filter before summary counts if a specific account is selected
        $accountScoped = $accountFilter !== 'all'
            ? $items->where('account_key', $accountFilter)->values()
            : $items;

        $summary = [
            'total' => $accountScoped->count(),
            'published_via_throbtech' => $accountScoped->where('source', 'throbtech')->where('status', 'published')->count(),
            'drafts' => $accountScoped->where('status', 'draft')->count(),
            'scheduled' => $accountScoped->where('status', 'scheduled')->count(),
            'failed' => $accountScoped->where('status', 'failed')->count(),
        ];

        $tabCounts = [
            'all' => $accountScoped->count(),
            'published' => $accountScoped->where('status', 'published')->count(),
            'draft' => $accountScoped->where('status', 'draft')->count(),
            'scheduled' => $accountScoped->where('status', 'scheduled')->count(),
            'failed' => $accountScoped->where('status', 'failed')->count(),
        ];

        // Apply status, source, date, and search filters
        $filtered = $accountScoped->filter(function (array $item) use ($statusFilter, $sourceFilter, $search, $dateRange) {
            if ($statusFilter !== 'all' && $item['status'] !== $statusFilter) {
                return false;
            }
            if ($sourceFilter !== 'all' && $item['source'] !== $sourceFilter) {
                return false;
            }
            if ($search !== '') {
                $haystack = mb_strtolower($item['caption'] . ' ' . ($item['platform_video_id'] ?? '') . ' ' . ($item['publish_id'] ?? '') . ' ' . $item['account_username']);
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
        })->sortByDesc(fn (array $item) => $item['published_at'] ?? '')->values();

        $totalFiltered = $filtered->count();
        $lastPage = max(1, (int) ceil($totalFiltered / $perPage));
        $page = min($page, $lastPage);
        $paged = $filtered->slice(($page - 1) * $perPage, $perPage)->values()->all();

        return [
            'accounts' => $accountsList,
            'summary' => $summary,
            'tab_counts' => $tabCounts,
            'api_status' => $apiStatus,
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
        $businessAccounts = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->get();

        foreach ($businessAccounts as $biz) {
            Cache::forget("tt_posts_api_videos:{$tenantId}:{$biz->id}");
        }

        // Refresh any in-flight TikTokPost statuses that have a publish_id
        $pending = TikTokPost::where('tenant_id', $tenantId)
            ->whereIn('status', ['processing', 'starting'])
            ->whereNotNull('publish_id')
            ->get();

        $connections = TikTokConnection::where('tenant_id', $tenantId)->get()->keyBy('id');
        foreach ($pending as $post) {
            $conn = $connections->get($post->connection_id);
            if (!$conn || !$conn->access_token) {
                continue;
            }
            try {
                $res = $this->posting->status($post, $conn);
                $remote = $res['status'] ?? null;
                if ($remote === 'PUBLISH_COMPLETE') {
                    $post->update([
                        'status' => $post->workflow === 'direct' ? 'published' : 'draft_delivered',
                        'message' => $post->workflow === 'direct'
                            ? 'TikTok confirmed the post. Visibility follows TikTok’s restrictions.'
                            : 'Open TikTok to review the video and check its status.',
                    ]);
                } elseif ($remote === 'SEND_TO_USER_INBOX' && $post->workflow === 'draft') {
                    $post->update([
                        'status' => 'draft_delivered',
                        'message' => 'Open the TikTok inbox notification to finish editing and publish.',
                    ]);
                } elseif ($remote === 'FAILED') {
                    $post->update([
                        'status' => 'failed',
                        'message' => 'TikTok could not process this video (' . ($res['fail_reason'] ?? 'unknown') . ').',
                    ]);
                }
            } catch (Throwable) {
                // Keep current status on transient API failure
            }
        }

        return $this->overview($tenantId);
    }

    private function fetchApiVideos(int $tenantId, Collection $businessAccounts, Collection $loginAccounts, Collection $items): array
    {
        $sandbox = (bool) config('services.tiktok.sandbox') || (bool) config('services.tiktok_business.sandbox');

        if ($businessAccounts->isEmpty()) {
            $reason = $loginAccounts->isEmpty()
                ? 'Connect a TikTok account on Social Accounts to view and manage TikTok posts.'
                : 'TikTok API video listing requires the video.list scope (TikTok Accounts API). Your connected Content Posting account supports publishing and drafts; locally stored ThrobTech posts are shown below.';

            return [
                'available' => false,
                'sandbox' => $sandbox,
                'reason' => $reason,
            ];
        }

        $knownVideoIds = $items->pluck('platform_video_id')->filter()->flip();
        $anySuccess = false;
        $lastError = null;

        foreach ($businessAccounts as $biz) {
            if (!$biz->access_token) {
                $lastError = 'TikTok Accounts API authorization required.';
                continue;
            }
            $scopes = array_map('strtolower', (array) ($biz->granted_scopes ?? []));
            if (!empty($scopes) && !in_array('video.list', $scopes, true)) {
                $lastError = 'TikTok Accounts API token is missing the video.list scope.';
                continue;
            }

            try {
                $result = Cache::remember("tt_posts_api_videos:{$tenantId}:{$biz->id}", now()->addMinutes(5), function () use ($biz) {
                    return $this->accountsApi->listVideos($biz, null, 20);
                });
                $anySuccess = true;

                foreach ((array) ($result['videos'] ?? []) as $video) {
                    $itemId = (string) ($video['item_id'] ?? $video['id'] ?? '');
                    if ($itemId === '' || $knownVideoIds->has($itemId)) {
                        continue;
                    }
                    $knownVideoIds->put($itemId, true);

                    $hasMetrics = isset($video['video_views']) || isset($video['likes']) || isset($video['comments']) || isset($video['shares']);
                    $createdAt = isset($video['create_time'])
                        ? Carbon::createFromTimestamp((int) $video['create_time'])->toIso8601String()
                        : null;

                    $items->push([
                        'uid' => 'tt_api:' . $biz->id . ':' . $itemId,
                        'id' => $itemId,
                        'source' => 'tiktok_api',
                        'source_label' => 'TikTok API',
                        'account_key' => 'biz:' . $biz->id,
                        'account_id' => $biz->id,
                        'account_name' => $biz->name,
                        'account_username' => $biz->username ?: $biz->name,
                        'account_avatar' => $biz->avatar_url,
                        'caption' => (string) ($video['caption'] ?? $video['title'] ?? ''),
                        'thumbnail_url' => $video['thumbnail_url'] ?? $video['cover_image_url'] ?? null,
                        'video_url' => null,
                        'share_url' => $video['share_url'] ?? null,
                        'duration' => isset($video['duration']) ? (float) $video['duration'] : null,
                        'video_size' => null,
                        'workflow' => 'direct',
                        'status' => 'published',
                        'raw_status' => 'PUBLISHED',
                        'privacy' => 'PUBLIC',
                        'interactions' => ['comment' => null, 'duet' => null, 'stitch' => null],
                        'commercial' => ['own_brand' => false, 'branded' => false],
                        'platform_video_id' => $itemId,
                        'publish_id' => $itemId,
                        'published_at' => $createdAt,
                        'scheduled_at' => null,
                        'api_message' => null,
                        'metrics' => $hasMetrics ? [
                            'views' => isset($video['video_views']) ? (int) $video['video_views'] : null,
                            'likes' => isset($video['likes']) ? (int) $video['likes'] : null,
                            'comments' => isset($video['comments']) ? (int) $video['comments'] : null,
                            'shares' => isset($video['shares']) ? (int) $video['shares'] : null,
                        ] : null,
                        'metrics_available' => $hasMetrics,
                        'history' => [[
                            'timestamp' => $createdAt,
                            'status' => 'published',
                            'message' => 'Retrieved from TikTok Accounts API',
                        ]],
                    ]);
                }
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
            }
        }

        return [
            'available' => $anySuccess,
            'sandbox' => $sandbox,
            'reason' => $anySuccess ? null : ($lastError ?: 'TikTok API video retrieval is currently unavailable.'),
        ];
    }

    private function normalizeTikTokPostStatus(string $status, string $workflow): string
    {
        return match ($status) {
            'published' => 'published',
            'draft_delivered' => 'draft',
            'failed', 'unconfirmed' => 'failed',
            default => $workflow === 'draft' ? 'draft' : 'processing',
        };
    }
}
