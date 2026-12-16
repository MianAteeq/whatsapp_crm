<?php

namespace App\Http\Controllers\Api\Social;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessTikTokPost;
use App\Models\TikTokConnection;
use App\Models\TikTokPost;
use App\Services\Social\TikTokPosting;
use App\Services\Social\TikTokPostsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class TikTokPostingController extends Controller
{
    public function index(Request $request)
    {
        return response()->json($this->posts($request)->latest('id')->limit(30)->get());
    }

    public function overview(Request $request, TikTokPostsService $postsService)
    {
        $validated = $request->validate([
            'account_key' => ['sometimes', 'string', 'max:64'],
            'status' => ['sometimes', 'in:all,published,draft,scheduled,failed'],
            'source' => ['sometimes', 'in:all,throbtech,tiktok_api'],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'date_range' => ['sometimes', 'in:all,7d,30d,90d'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:48'],
        ]);

        return response()->json($postsService->overview($this->tenant($request), $validated));
    }

    public function refreshOverview(Request $request, TikTokPostsService $postsService)
    {
        return response()->json($postsService->refresh($this->tenant($request)));
    }

    public function creator(Request $request, int $id, TikTokPosting $posting)
    {
        $account = $this->account($request, $id);
        abort_unless($posting->availability($account, 'direct') === 'available', 403, 'Direct Post requires the TikTok publishing grant.');
        try {
            return response()->json($posting->creator($account));
        } catch (RuntimeException $error) {
            abort(in_array($error->getCode(), [401, 403, 422, 429, 503], true) ? $error->getCode() : 502, $error->getMessage());
        }
    }

    public function store(Request $request, int $id, TikTokPosting $posting)
    {
        $account = $this->account($request, $id);
        $validated = $request->validate([
            'request_id' => ['required', 'uuid'],
            'workflow' => ['required', 'in:direct,draft'],
            'confirmed' => ['required', 'accepted'],
            'video' => ['required_without:media_path', 'file', 'mimetypes:video/mp4', 'min:1', 'max:' . TikTokPosting::MAX_KIB],
            'media_path' => ['required_without:video', 'string', 'max:500'],
            'caption' => ['nullable', 'string', 'max:2200'],
            'privacy' => ['required_if:workflow,direct', 'nullable', 'in:SELF_ONLY'],
            'comment' => ['sometimes', 'boolean'],
            'duet' => ['sometimes', 'boolean'],
            'stitch' => ['sometimes', 'boolean'],
            'disclosure' => ['sometimes', 'boolean'],
            'own_brand' => ['sometimes', 'boolean'],
            'branded' => ['sometimes', 'boolean'],
        ]);
        $workflow = $validated['workflow'];
        $existing = $this->posts($request)->where('request_id', $validated['request_id'])->first();
        if ($existing) {
            abort_unless((int) $existing->connection_id === $id && $existing->workflow === $workflow, 409);
            return response()->json($existing, 202);
        }

        abort_unless($posting->availability($account, $workflow) === 'available', 403, 'TikTok posting is unavailable. Verify approval and reconnect with the required permission.');
        abort_if(config('queue.default') === 'sync', 503, 'An asynchronous queue worker is required for TikTok uploads.');

        $stored = null;
        $videoSize = 0;

        if ($request->hasFile('video')) {
            $video = $request->file('video');
            $duration = $this->inspectVideo($video->getRealPath());
            $videoSize = (int) $video->getSize();
            $stored = $video->store('tiktok/' . $account->tenant_id, 'local');
            abort_unless($stored, 503, 'The video could not be staged.');
        } else {
            $mediaPath = ltrim((string) $validated['media_path'], '/');
            $allowedPrefix = 'social/' . $account->tenant_id . '/';
            if (str_contains($mediaPath, '..') || (!str_starts_with($mediaPath, $allowedPrefix) && !str_starts_with($mediaPath, 'media/' . $account->tenant_id . '/'))) {
                throw ValidationException::withMessages(['media_path' => 'Invalid or unauthorized video path for this workspace.']);
            }
            if (!Storage::disk('public')->exists($mediaPath)) {
                throw ValidationException::withMessages(['media_path' => 'Uploaded video file was not found in storage.']);
            }
            $videoSize = (int) Storage::disk('public')->size($mediaPath);
            if ($videoSize < 1 || $videoSize > TikTokPosting::MAX_KIB * 1024) {
                throw ValidationException::withMessages(['video' => 'TikTok requires an MP4 video of 32 MiB or smaller.']);
            }
            $mime = Storage::disk('public')->mimeType($mediaPath);
            if ($mime !== 'video/mp4') {
                throw ValidationException::withMessages(['video' => 'TikTok requires an H.264 MP4 video file.']);
            }
            $duration = $this->inspectVideo(Storage::disk('public')->path($mediaPath));
            $stored = 'tiktok/' . $account->tenant_id . '/' . uniqid('tt_', true) . '.mp4';
            $copied = Storage::disk('local')->put($stored, Storage::disk('public')->get($mediaPath));
            abort_unless($copied, 503, 'The video could not be staged.');
        }

        $settings = [];
        if ($workflow === 'direct') {
            $caption = $validated['caption'] ?? '';
            if (strlen(mb_convert_encoding($caption, 'UTF-16LE', 'UTF-8')) > 4400) {
                Storage::disk('local')->delete($stored);
                throw ValidationException::withMessages(['caption' => 'The caption exceeds TikTok’s 2,200 UTF-16 unit limit.']);
            }
            $ownBrand = $request->boolean('own_brand');
            if ($request->boolean('branded') || $request->boolean('disclosure') !== $ownBrand) {
                Storage::disk('local')->delete($stored);
                throw ValidationException::withMessages(['disclosure' => 'Sandbox posts are private. Branded content cannot be posted privately. Select Your brand when applicable.']);
            }
            $settings = [
                'caption' => $caption, 'privacy' => $validated['privacy'], 'duration' => $duration,
                'comment' => $request->boolean('comment'), 'duet' => $request->boolean('duet'),
                'stitch' => $request->boolean('stitch'), 'own_brand' => $ownBrand, 'branded' => false,
            ];
        }

        try {
            $post = TikTokPost::firstOrCreate(
                ['tenant_id' => $account->tenant_id, 'request_id' => $validated['request_id']],
                ['connection_id' => $account->id, 'workflow' => $workflow, 'status' => 'queued',
                    'video_path' => $stored, 'video_size' => $videoSize, 'settings' => $settings],
            );
        } catch (Throwable) {
            Storage::disk('local')->delete($stored);
            abort(503, 'The upload request could not be saved.');
        }
        if (!$post->wasRecentlyCreated) {
            Storage::disk('local')->delete($stored);
            abort_unless((int) $post->connection_id === $id && $post->workflow === $workflow, 409);
            return response()->json($post, 202);
        }

        try {
            ProcessTikTokPost::dispatch($account->tenant_id, $post->id);
        } catch (Throwable) {
            $post->update(['status' => 'failed', 'message' => 'The queue is unavailable. Start a new upload after it recovers.']);
            if (Storage::disk('local')->delete($stored)) {
                $post->update(['video_path' => null]);
            }
        }

        return response()->json($post, 202);
    }

    private function account(Request $request, int $id): TikTokConnection
    {
        $account = TikTokConnection::where('tenant_id', $this->tenant($request))->findOrFail($id);
        Gate::authorize('update', $account);

        return $account;
    }

    private function posts(Request $request)
    {
        return TikTokPost::where('tenant_id', $this->tenant($request));
    }

    private function tenant(Request $request): int
    {
        $tenant = (int) $request->user()->tenant_id;
        abort_unless($tenant > 0, 403);

        return $tenant;
    }

    private function inspectVideo(string $path): float
    {
        try {
            $probe = Process::timeout(10)->run([
                config('services.tiktok.ffprobe'), '-v', 'error', '-protocol_whitelist', 'file',
                '-show_entries', 'format=duration:stream=codec_type,codec_name,width,height,avg_frame_rate',
                '-of', 'json', $path,
            ]);
        } catch (Throwable) {
            abort(503, 'Video inspection is unavailable. Check the server ffprobe installation.');
        }
        if ($probe->failed() && app()->environment('local') && trim($probe->output()) === '') {
            $fallback = $this->inspectMp4LocalFallback($path);
            if ($fallback !== null) {
                return $fallback;
            }
        }
        if ($probe->failed() && in_array($probe->exitCode(), [127, 9009], true)) {
            abort(503, 'Video inspection is unavailable. Check the server ffprobe installation.');
        }
        $data = $probe->successful() ? json_decode($probe->output(), true) : [];
        $duration = (float) ($data['format']['duration'] ?? 0);
        $videos = array_values(array_filter($data['streams'] ?? [], fn ($stream) => ($stream['codec_type'] ?? null) === 'video'));
        $video = $videos[0] ?? [];
        [$frames, $seconds] = array_pad(explode('/', $video['avg_frame_rate'] ?? ''), 2, '0');
        $fps = (float) $seconds > 0 ? (float) $frames / (float) $seconds : 0;
        if ($duration < 3 || $duration > 600 || ($video['codec_name'] ?? null) !== 'h264'
            || ($video['width'] ?? 0) < 360 || ($video['width'] ?? 0) > 4096
            || ($video['height'] ?? 0) < 360 || ($video['height'] ?? 0) > 4096 || $fps < 23 || $fps > 60) {
            throw ValidationException::withMessages(['video' => 'Use an H.264 MP4, 3 seconds to 10 minutes, 360–4096 pixels per side, and 23–60 fps.']);
        }

        return $duration;
    }

    private function inspectMp4LocalFallback(string $path): ?float
    {
        $bytes = @file_get_contents($path);
        if (!is_string($bytes) || strlen($bytes) < 32 || !str_contains(substr($bytes, 0, 32), 'ftyp')) {
            return null;
        }
        $mvhdPos = strpos($bytes, 'mvhd');
        if ($mvhdPos === false || $mvhdPos + 24 > strlen($bytes)) {
            return null;
        }
        $version = ord($bytes[$mvhdPos + 4]);
        if ($version === 1 && $mvhdPos + 36 <= strlen($bytes)) {
            $timescale = unpack('N', substr($bytes, $mvhdPos + 24, 4))[1] ?? 0;
            $hi = unpack('N', substr($bytes, $mvhdPos + 28, 4))[1] ?? 0;
            $lo = unpack('N', substr($bytes, $mvhdPos + 32, 4))[1] ?? 0;
            $rawDuration = ($hi * 4294967296) + $lo;
        } else {
            $timescale = unpack('N', substr($bytes, $mvhdPos + 16, 4))[1] ?? 0;
            $rawDuration = unpack('N', substr($bytes, $mvhdPos + 20, 4))[1] ?? 0;
        }
        $duration = $timescale > 0 ? $rawDuration / $timescale : 0.0;
        $hasH264 = strpos($bytes, 'avc1') !== false;
        if (!$hasH264 || $duration < 3 || $duration > 600) {
            throw ValidationException::withMessages(['video' => 'Use an H.264 MP4, 3 seconds to 10 minutes, 360–4096 pixels per side, and 23–60 fps.']);
        }

        return (float) $duration;
    }
}
