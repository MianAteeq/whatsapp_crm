<?php

namespace App\Http\Controllers\Api\Social;

use App\Http\Controllers\Controller;
use App\Jobs\RefreshSnapchatConnection;
use App\Models\SnapchatConnection;
use App\Models\User;
use App\Services\Social\SnapchatOAuth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Throwable;

class SnapchatController extends Controller
{
    public function index(Request $request, SnapchatOAuth $oauth)
    {
        return response()->json([
            'enabled' => $oauth->enabled(),
            'accounts' => $this->accounts($request)->get(),
        ]);
    }

    public function start(Request $request, SnapchatOAuth $oauth)
    {
        abort_unless($oauth->enabled(), 503, 'Snapchat Ads API access must be configured first.');
        Gate::authorize('create', SnapchatConnection::class);
        $tenant = $this->tenant($request);
        $validated = $request->validate(['connection_id' => ['sometimes', 'required', 'integer', 'min:1']]);
        $connectionId = $validated['connection_id'] ?? null;
        if ($connectionId !== null) {
            Gate::authorize('update', $this->accounts($request)->findOrFail($connectionId));
        }
        $state = bin2hex(random_bytes(32));
        DB::table('snapchat_oauth_states')->where('expires_at', '<=', now())->delete();
        DB::table('snapchat_oauth_states')->insert([
            'digest' => hash('sha256', $state),
            'tenant_id' => $tenant,
            'user_id' => $request->user()->id,
            'connection_id' => $connectionId,
            'expires_at' => now()->addMinutes(10),
        ]);

        return response()->json(['url' => $oauth->authorizationUrl($state)])->header('Cache-Control', 'no-store');
    }

    public function callback(Request $request, SnapchatOAuth $oauth)
    {
        $state = $request->query('state');
        $code = $request->query('code');
        $status = 'invalid_state';

        if (is_string($state) && preg_match('/^[a-f0-9]{64}$/D', $state)) {
            $query = DB::table('snapchat_oauth_states')->where('digest', hash('sha256', $state))
                ->where('expires_at', '>', now());
            $attempt = $query->first();
            $user = $attempt && $query->delete() === 1
                ? User::whereKey($attempt->user_id)->where('tenant_id', $attempt->tenant_id)->first()
                : null;
            if ($user && $user->status !== 'blocked' && Gate::forUser($user)->allows('create', SnapchatConnection::class)) {
                $status = 'failed';
                if ($request->query('error') !== null) {
                    $status = 'denied';
                } elseif ($oauth->enabled() && is_string($code) && $code !== '' && strlen($code) <= 4096) {
                    try {
                        $oauth->connect($attempt->tenant_id, $code, $attempt->connection_id);
                        $status = 'connected';
                    } catch (RuntimeException $error) {
                        if ($error->getCode() === 429) {
                            $status = 'rate_limited';
                        }
                    } catch (Throwable) {
                        // Provider responses and exceptions can contain OAuth credentials.
                    }
                }
            }
        }

        return redirect()->away(rtrim(config('services.snapchat.frontend_url'), '/') . '/social-planner/accounts?snapchat=' . $status)
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function refresh(Request $request, int $id, SnapchatOAuth $oauth)
    {
        abort_unless($oauth->enabled(), 503);
        $connection = $this->accounts($request)->findOrFail($id);
        Gate::authorize('update', $connection);
        abort_unless($connection->status === 'connected', 409);
        RefreshSnapchatConnection::dispatch($connection->tenant_id, $connection->id);

        return response()->json(['queued' => true], 202);
    }

    public function disconnect(Request $request, int $id)
    {
        $connection = $this->accounts($request)->findOrFail($id);
        Gate::authorize('delete', $connection);
        $connection->delete();

        return response()->noContent();
    }

    private function accounts(Request $request)
    {
        return SnapchatConnection::where('tenant_id', $this->tenant($request));
    }

    private function tenant(Request $request): int
    {
        $tenant = (int) $request->user()->tenant_id;
        abort_unless($tenant > 0, 403);

        return $tenant;
    }
}
