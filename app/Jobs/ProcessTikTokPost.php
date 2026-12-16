<?php

namespace App\Jobs;

use App\Models\TikTokConnection;
use App\Models\TikTokPost;
use App\Services\Social\TikTokPosting;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ProcessTikTokPost implements ShouldQueue
{
    use Queueable;

    public int $tries = 30;
    public int $timeout = 80;

    public function __construct(public int $tenantId, public int $postId) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping("tiktok-post:{$this->postId}"))->releaseAfter(30)->expireAfter(120)];
    }

    public function handle(TikTokPosting $tiktok): void
    {
        $post = TikTokPost::where('tenant_id', $this->tenantId)->find($this->postId);
        if (!$post || !in_array($post->status, ['queued', 'starting', 'processing'], true)) {
            return;
        }
        $account = TikTokConnection::where('tenant_id', $this->tenantId)->find($post->connection_id);
        if (!$account || $tiktok->availability($account, $post->workflow) !== 'available') {
            $this->finish($post, $post->publish_id ? 'unconfirmed' : 'failed', 'TikTok access is unavailable. Refresh or reconnect the account.');
            return;
        }

        try {
            if ($post->status === 'starting' && !$post->publish_id) {
                $this->finish($post, 'unconfirmed', 'Upload initiation was interrupted. Check TikTok before creating another request.');
                return;
            }
            if ($post->status === 'queued') {
                if (!TikTokPost::whereKey($post->id)->where('status', 'queued')->update(['status' => 'starting'])) {
                    return;
                }
                $post->status = 'starting';
                $post->syncOriginalAttribute('status');
                $result = $tiktok->start($post, $account);
                if (!is_string($result['publish_id'] ?? null) || $result['publish_id'] === ''
                    || strlen($result['publish_id']) > 64 || !is_string($result['upload_url'] ?? null)) {
                    $this->finish($post, 'unconfirmed', 'TikTok did not return a complete upload session.');
                    return;
                }
                $post->update(['publish_id' => $result['publish_id'], 'status' => 'processing']);
                try {
                    $tiktok->upload($post, $result['upload_url']);
                } catch (Throwable $uploadError) {
                    Log::warning('TikTok video upload transfer error', [
                        'post_id' => $post->id,
                        'error' => $uploadError->getMessage(),
                        'code' => $uploadError->getCode(),
                    ]);
                    if ($uploadError instanceof RuntimeException && in_array($uploadError->getCode(), [400, 403, 422], true)) {
                        $this->finish($post, 'failed', $uploadError->getMessage());
                        return;
                    }
                    // Poll the same publish ID if the network transfer response was lost.
                }
                $this->removeVideo($post);
                $this->release(15);
                return;
            }

            $status = $tiktok->status($post, $account);
            match ($status['status'] ?? null) {
                'PUBLISH_COMPLETE' => $post->workflow === 'direct'
                    ? $this->finish($post, 'published', 'TikTok confirmed the post. Visibility follows TikTok’s restrictions.')
                    : $this->finish($post, 'draft_delivered', 'Open TikTok to review the video and check its status.'),
                'SEND_TO_USER_INBOX' => $post->workflow === 'draft'
                    ? $this->finish($post, 'draft_delivered', 'Open the TikTok inbox notification to finish editing and publish.')
                    : $this->release(30),
                'FAILED' => $this->finish($post, 'failed', match ($status['fail_reason'] ?? '') {
                    'file_format_check_failed', 'duration_check_failed', 'frame_rate_check_failed' => 'TikTok rejected the video format, duration, or frame rate. Export a compatible MP4 and try again.',
                    'auth_removed' => 'TikTok access was revoked. Reconnect before trying again.',
                    default => 'TikTok could not process this video. Check the account and video before trying again.',
                }),
                default => $this->release(30),
            };
        } catch (Throwable $error) {
            $code = $error->getCode();
            if ($code === 429 || ($post->publish_id && $code >= 500)) {
                if (!$post->publish_id) {
                    $post->update(['status' => 'queued']);
                }
                $this->release(60);
                return;
            }
            $uncertain = $post->publish_id || $code >= 500 || $code < 400;
            $message = $error instanceof RuntimeException && in_array($code, [401, 403, 422, 503], true)
                ? $error->getMessage() : 'TikTok could not confirm the request. Check TikTok before trying again.';
            $this->finish($post, $uncertain ? 'unconfirmed' : 'failed', $message);
        }
    }

    public function failed(?Throwable $error): void
    {
        $post = TikTokPost::where('tenant_id', $this->tenantId)->find($this->postId);
        if ($post && in_array($post->status, ['queued', 'starting', 'processing'], true)) {
            $this->finish($post, 'unconfirmed', 'TikTok did not confirm a result in time. Check TikTok before sending again.');
        }
    }

    private function finish(TikTokPost $post, string $status, string $message): void
    {
        $post->update(['status' => $status, 'message' => $message]);
        $this->removeVideo($post);
    }

    private function removeVideo(TikTokPost $post): void
    {
        if ($post->video_path && Storage::disk('local')->delete($post->video_path)) {
            $post->update(['video_path' => null]);
        }
    }
}
