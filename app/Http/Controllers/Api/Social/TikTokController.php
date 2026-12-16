<?php

namespace App\Http\Controllers\Api\Social;

use App\Http\Controllers\Controller;
use App\Jobs\RefreshTikTokConnection;
use App\Models\TikTokConnection;
use App\Models\User;
use App\Services\Social\TikTokOAuth;
use App\Services\Social\TikTokPosting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Throwable;

class TikTokController extends Controller
{
    public function index(Request $request, TikTokOAuth $oauth, TikTokPosting $posting)
    {
        return response()->json($this->statusPayload($request, $oauth, $posting));
    }

    public function verify(Request $request, TikTokOAuth $oauth, TikTokPosting $posting)
    {
        $accounts = $this->accounts($request)->get();
        if ($accounts->isEmpty()) {
            return response()->json($this->statusPayload($request, $oauth, $posting) + [
                'verified' => false,
                'message' => $oauth->enabled()
                    ? 'No TikTok account connected yet.'
                    : 'TikTok Login Kit is not configured.',
                'results' => [],
            ]);
        }

        $results = [];
        $allVerified = true;
        foreach ($accounts as $account) {
            Gate::authorize('update', $account);
            $result = $oauth->verify($account);
            if (!($result['verified'] ?? false)) {
                $allVerified = false;
            }
            $results[] = ['id' => $account->id, 'name' => $account->name] + $result;
        }

        return response()->json($this->statusPayload($request, $oauth, $posting) + [
            'verified' => $allVerified,
            'message' => $allVerified
                ? 'TikTok connection verified.'
                : ($results[0]['message'] ?? 'TikTok verification reported an issue.'),
            'results' => $results,
        ]);
    }

    public function verifyAccount(Request $request, int $id, TikTokOAuth $oauth, TikTokPosting $posting)
    {
        $connection = $this->accounts($request)->findOrFail($id);
        Gate::authorize('update', $connection);
        $result = $oauth->verify($connection);
        $connection->refresh();

        return response()->json($result + [
            'account' => $this->formatAccount($connection, $posting),
        ]);
    }

    public function start(Request $request, TikTokOAuth $oauth)
    {
        abort_unless($oauth->enabled(), 503, 'TikTok Login Kit access must be configured first.');
        Gate::authorize('create', TikTokConnection::class);
        $tenant = $this->tenant($request);
        $validated = $request->validate(['connection_id' => ['sometimes', 'required', 'integer', 'min:1']]);
        $connectionId = $validated['connection_id'] ?? null;
        if ($connectionId !== null) {
            Gate::authorize('update', $this->accounts($request)->findOrFail($connectionId));
        }
        $state = bin2hex(random_bytes(32));
        DB::table('tiktok_oauth_states')->where('expires_at', '<=', now())->delete();
        DB::table('tiktok_oauth_states')->insert([
            'digest' => hash('sha256', $state),
            'tenant_id' => $tenant,
            'user_id' => $request->user()->id,
            'connection_id' => $connectionId,
            'expires_at' => now()->addMinutes(10),
        ]);

        return response()->json(['url' => $oauth->authorizationUrl($state)])->header('Cache-Control', 'no-store');
    }

    public function callback(Request $request, TikTokOAuth $oauth)
    {
        $state = $request->query('state');
        $code = $request->query('code');
        $status = 'invalid_state';

        if (is_string($state) && preg_match('/^[a-f0-9]{64}$/D', $state)) {
            $query = DB::table('tiktok_oauth_states')->where('digest', hash('sha256', $state))->whereNull('authorization_code')
                ->where('expires_at', '>', now());
            $attempt = $query->first();
            $user = $attempt && $query->delete() === 1
                ? User::whereKey($attempt->user_id)->where('tenant_id', $attempt->tenant_id)->first()
                : null;
            if ($user && $user->status !== 'blocked' && Gate::forUser($user)->allows('create', TikTokConnection::class)) {
                $status = 'failed';
                $error = $request->query('error');
                if ($error !== null) {
                    $status = in_array($error, ['invalid_scope', 'scope_not_authorized'], true) ? 'scope_unavailable' : 'denied';
                } elseif ($oauth->enabled() && is_string($code) && $code !== '' && strlen($code) <= 4096) {
                    // The browser must return to the same authenticated workspace before exchanging the code.
                    $receipt = bin2hex(random_bytes(32));
                    DB::table('tiktok_oauth_states')->insert([
                        'digest' => hash('sha256', $receipt),
                        'tenant_id' => $attempt->tenant_id,
                        'user_id' => $attempt->user_id,
                        'connection_id' => $attempt->connection_id,
                        'authorization_code' => Crypt::encryptString($code),
                        'expires_at' => now()->addMinutes(2),
                    ]);
                    $status = 'confirm#tiktok_receipt=' . $receipt;
                }
            }
        }

        return redirect()->away(rtrim(config('services.tiktok.frontend_url'), '/') . '/social-planner/accounts?tiktok=' . $status)
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function confirm(Request $request, TikTokOAuth $oauth)
    {
        abort_unless($oauth->enabled(), 503);
        Gate::authorize('create', TikTokConnection::class);
        $validated = $request->validate(['receipt' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D']]);
        $query = DB::table('tiktok_oauth_states')->where('digest', hash('sha256', $validated['receipt']))
            ->where('tenant_id', $this->tenant($request))->where('user_id', $request->user()->id)
            ->whereNotNull('authorization_code')->where('expires_at', '>', now());
        $attempt = $query->first();
        abort_unless($attempt && $query->delete() === 1, 422, 'TikTok connection expired or belongs to another session.');
        try {
            $oauth->connect($attempt->tenant_id, Crypt::decryptString($attempt->authorization_code), $attempt->connection_id);
        } catch (Throwable $error) {
            return response()->json(['status' => match ($error instanceof RuntimeException ? $error->getCode() : 0) {
                429 => 'rate_limited',
                TikTokOAuth::SCOPE_REJECTED => 'scope_unavailable',
                default => 'failed',
            }]);
        }

        return response()->json(['status' => 'connected']);
    }

    public function refresh(Request $request, int $id, TikTokOAuth $oauth)
    {
        abort_unless($oauth->enabled(), 503);
        $connection = $this->accounts($request)->findOrFail($id);
        Gate::authorize('update', $connection);
        abort_unless($connection->status === 'connected', 409);
        RefreshTikTokConnection::dispatch($connection->tenant_id, $connection->id);

        return response()->json(['queued' => true], 202);
    }

    public function disconnect(Request $request, int $id, TikTokOAuth $oauth)
    {
        $connection = $this->accounts($request)->findOrFail($id);
        Gate::authorize('delete', $connection);
        $token = $connection->access_token;
        $connection->delete();

        // Revoking a shared app grant can affect another workspace's link.
        $revoked = false;
        if ($token && !TikTokConnection::where('account_id', $connection->account_id)->exists()) {
            try {
                $revoked = $oauth->revoke($token);
            } catch (Throwable) {
                // Local credentials have already been removed.
            }
        }

        return response()->json(['revoked' => $revoked]);
    }

    private function statusPayload(Request $request, TikTokOAuth $oauth, TikTokPosting $posting): array
    {
        $enabled = $oauth->enabled();
        $sandbox = (bool) config('services.tiktok.sandbox');
        $requestedScopes = $oauth->requestedScopes();
        $hasPostingScope = in_array('video.publish', $requestedScopes, true) || in_array('video.upload', $requestedScopes, true);

        $businessEnabled = (bool) config('services.tiktok_business.enabled');
        $businessAppConfigured = filled(config('services.tiktok_business.app_id'));
        $messagingApproved = (bool) config('services.tiktok_business.messaging_approved');
        $leadsApproved = (bool) config('services.tiktok_business.leads_approved');

        return [
            'enabled' => $enabled,
            'sandbox' => $sandbox,
            'features' => [
                'publishing' => !$enabled || !$hasPostingScope
                    ? 'pending_approval'
                    : ($sandbox ? 'sandbox_restricted' : 'available'),
                'accounts_api' => 'pending_approval',
            ],
            'business' => [
                'enabled' => $businessEnabled,
                'app_configured' => $businessAppConfigured,
                'messaging_approved' => $messagingApproved,
                'leads_approved' => $leadsApproved,
                'status' => ($businessEnabled && $businessAppConfigured && ($messagingApproved || $leadsApproved))
                    ? 'connected'
                    : (($messagingApproved || $leadsApproved) ? 'not_connected' : 'pending_app_approval'),
            ],
            'requested_scopes' => $requestedScopes,
            'accounts' => $this->accounts($request)->get()->map(fn ($account) => $this->formatAccount($account, $posting)),
        ];
    }

    private function formatAccount(TikTokConnection $account, TikTokPosting $posting): array
    {
        return $account->toArray() + [
            'connection_state' => $posting->connectionState($account),
            'direct_post' => $posting->availability($account, 'direct'),
            'draft_upload' => $posting->availability($account, 'draft'),
            'capabilities' => $posting->capabilities($account),
        ];
    }

    private function accounts(Request $request)
    {
        return TikTokConnection::where('tenant_id', $this->tenant($request));
    }

    private function tenant(Request $request): int
    {
        $tenant = (int) $request->user()->tenant_id;
        abort_unless($tenant > 0, 403);

        return $tenant;
    }
}
