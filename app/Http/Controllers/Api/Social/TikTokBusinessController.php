<?php

namespace App\Http\Controllers\Api\Social;

use App\Http\Controllers\Controller;
use App\Models\SocialComment;
use App\Models\TikTokBusinessConnection;
use App\Models\TikTokBusinessUrlProperty;
use App\Models\TikTokLeadForm;
use App\Models\TikTokLeadSubmission;
use App\Models\TikTokLeadSyncLog;
use App\Models\User;
use App\Services\Social\TikTokAccountsApiService;
use App\Services\Social\TikTokBusinessMessagingService;
use App\Services\Social\TikTokBusinessOAuth;
use App\Services\Social\TikTokLeadGenService;
use App\Services\Social\TikTokLeadQualificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class TikTokBusinessController extends Controller
{
    public function index(Request $request, TikTokBusinessOAuth $oauth, TikTokAccountsApiService $accountsApi)
    {
        return response()->json($this->buildPayload($this->tenant($request), $oauth, $accountsApi));
    }

    public function verify(Request $request, TikTokBusinessOAuth $oauth, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $connections = TikTokBusinessConnection::where('tenant_id', $tenantId)->get();

        $messagingResults = [];
        $leadsResults = [];
        $accountsResults = [];

        foreach ($connections as $conn) {
            if ($conn->connection_type === 'messaging_account') {
                $messagingResults[] = ['id' => $conn->id, 'name' => $conn->name] + $oauth->verifyMessagingAccount($conn);
            } elseif ($conn->connection_type === 'accounts_api') {
                $accountsResults[] = ['id' => $conn->id, 'name' => $conn->name] + $oauth->verifyAccountsApi($conn);
            } else {
                $leadsResults[] = ['id' => $conn->id, 'name' => $conn->name] + $oauth->verifyAdvertiser($conn);
            }
        }

        $payload = $this->buildPayload($tenantId, $oauth, $accountsApi);

        $nextSteps = [];
        if (!$oauth->appConfigured()) {
            $nextSteps[] = 'Configure TIKTOK_BUSINESS_ENABLED, TIKTOK_BUSINESS_APP_ID, and TIKTOK_BUSINESS_APP_SECRET from the TikTok for Business Developer Portal.';
        } else {
            if (empty($accountsResults)) {
                $nextSteps[] = $oauth->accountsEnabled()
                    ? 'Authorize a TikTok account for TikTok Accounts API (Profile, Insights, Comments & Publishing).'
                    : 'Configure TIKTOK_BUSINESS_ACCOUNTS_REDIRECT_URI to enable TikTok Accounts API authorization.';
            }
            if (empty($messagingResults)) {
                $nextSteps[] = $oauth->messagingEnabled()
                    ? 'Authorize a verified TikTok Business account for Business Messaging.'
                    : 'Configure TIKTOK_BUSINESS_MESSAGING_REDIRECT_URI to enable Business Messaging authorization.';
            }
            if (empty($leadsResults)) {
                $nextSteps[] = $oauth->advertiserEnabled()
                    ? 'Authorize a TikTok Advertiser account for Lead Generation (Instant Forms).'
                    : 'Configure TIKTOK_BUSINESS_ADVERTISER_REDIRECT_URI to enable Advertiser authorization.';
            }
        }

        foreach (array_merge($messagingResults, $leadsResults, $accountsResults) as $res) {
            if (!($res['verified'] ?? false) && !empty($res['message'])) {
                $nextSteps[] = $res['message'];
            }
        }

        return response()->json($payload + [
            'verified' => !empty($connections)
                && collect(array_merge($messagingResults, $leadsResults, $accountsResults))->every(fn ($r) => (bool) ($r['verified'] ?? false)),
            'messaging_verification' => $messagingResults,
            'leads_verification' => $leadsResults,
            'accounts_verification' => $accountsResults,
            'next_steps' => array_values(array_unique($nextSteps)),
        ]);
    }

    public function startAdvertiser(Request $request, TikTokBusinessOAuth $oauth)
    {
        abort_unless($oauth->advertiserEnabled(), 503, 'TikTok Business Advertiser OAuth is not configured.');
        $tenantId = $this->tenant($request);
        $validated = $request->validate(['connection_id' => ['sometimes', 'required', 'integer', 'min:1']]);
        $connectionId = $validated['connection_id'] ?? null;
        if ($connectionId !== null) {
            TikTokBusinessConnection::where('tenant_id', $tenantId)
                ->where('connection_type', 'advertiser')
                ->findOrFail($connectionId);
        }

        $state = $this->issueState($tenantId, $request->user()->id, 'advertiser', $connectionId);

        return response()->json(['url' => $oauth->advertiserAuthorizationUrl($state)])->header('Cache-Control', 'no-store');
    }

    public function advertiserCallback(Request $request, TikTokBusinessOAuth $oauth)
    {
        $state = $request->query('state');
        $authCode = $request->query('auth_code') ?? $request->query('code');
        $status = 'invalid_state';

        if (is_string($state) && preg_match('/^[a-f0-9]{64}$/D', $state)) {
            $attempt = $this->consumeState($state, 'advertiser');
            $user = $attempt
                ? User::whereKey($attempt->user_id)->where('tenant_id', $attempt->tenant_id)->first()
                : null;

            if ($user && $user->status !== 'blocked') {
                if ($request->query('error') !== null) {
                    $status = 'denied';
                } elseif ($oauth->advertiserEnabled() && is_string($authCode) && $authCode !== '' && strlen($authCode) <= 4096) {
                    $receipt = $this->issueReceipt($attempt->tenant_id, $attempt->user_id, 'advertiser', $attempt->connection_id, $authCode);
                    $status = 'confirm_advertiser#tt_biz_receipt=' . $receipt;
                } else {
                    $status = 'failed';
                }
            }
        }

        return redirect()->away(rtrim((string) config('services.tiktok_business.frontend_url'), '/') . '/social-planner/accounts?tiktok_business=' . $status)
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function confirmAdvertiser(Request $request, TikTokBusinessOAuth $oauth)
    {
        abort_unless($oauth->advertiserEnabled(), 503);
        $validated = $request->validate(['receipt' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D']]);
        $attempt = $this->consumeReceipt($validated['receipt'], $this->tenant($request), $request->user()->id, 'advertiser');

        try {
            $connection = $oauth->connectAdvertiser($attempt->tenant_id, Crypt::decryptString($attempt->authorization_code), $attempt->connection_id);
        } catch (Throwable $e) {
            return response()->json(['status' => 'failed', 'message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => $connection->status, 'connection' => $connection]);
    }

    public function startMessaging(Request $request, TikTokBusinessOAuth $oauth)
    {
        abort_unless($oauth->messagingEnabled(), 503, 'TikTok Business Messaging OAuth is not configured.');
        $tenantId = $this->tenant($request);
        $validated = $request->validate(['connection_id' => ['sometimes', 'required', 'integer', 'min:1']]);
        $connectionId = $validated['connection_id'] ?? null;
        if ($connectionId !== null) {
            TikTokBusinessConnection::where('tenant_id', $tenantId)
                ->where('connection_type', 'messaging_account')
                ->findOrFail($connectionId);
        }

        $state = $this->issueState($tenantId, $request->user()->id, 'messaging_account', $connectionId);

        return response()->json(['url' => $oauth->messagingAuthorizationUrl($state)])->header('Cache-Control', 'no-store');
    }

    public function messagingCallback(Request $request, TikTokBusinessOAuth $oauth)
    {
        $state = $request->query('state');
        $code = $request->query('code');
        $status = 'invalid_state';

        if (is_string($state) && preg_match('/^[a-f0-9]{64}$/D', $state)) {
            $attempt = $this->consumeState($state, 'messaging_account');
            $user = $attempt
                ? User::whereKey($attempt->user_id)->where('tenant_id', $attempt->tenant_id)->first()
                : null;

            if ($user && $user->status !== 'blocked') {
                if ($request->query('error') !== null) {
                    $status = 'denied';
                } elseif ($oauth->messagingEnabled() && is_string($code) && $code !== '' && strlen($code) <= 4096) {
                    $receipt = $this->issueReceipt($attempt->tenant_id, $attempt->user_id, 'messaging_account', $attempt->connection_id, $code);
                    $status = 'confirm_messaging#tt_biz_receipt=' . $receipt;
                } else {
                    $status = 'failed';
                }
            }
        }

        return redirect()->away(rtrim((string) config('services.tiktok_business.frontend_url'), '/') . '/social-planner/accounts?tiktok_business=' . $status)
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function confirmMessaging(Request $request, TikTokBusinessOAuth $oauth)
    {
        abort_unless($oauth->messagingEnabled(), 503);
        $validated = $request->validate(['receipt' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D']]);
        $attempt = $this->consumeReceipt($validated['receipt'], $this->tenant($request), $request->user()->id, 'messaging_account');

        try {
            $connection = $oauth->connectMessagingAccount($attempt->tenant_id, Crypt::decryptString($attempt->authorization_code), $attempt->connection_id);
        } catch (Throwable $e) {
            return response()->json(['status' => 'failed', 'message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => $connection->status, 'connection' => $connection]);
    }

    public function refresh(Request $request, int $id, TikTokBusinessOAuth $oauth)
    {
        $connection = TikTokBusinessConnection::where('tenant_id', $this->tenant($request))->findOrFail($id);
        if (in_array($connection->connection_type, ['messaging_account', 'accounts_api'], true)) {
            $refreshed = $oauth->refreshMessagingToken($connection);
            return response()->json(['refreshed' => $refreshed, 'connection' => $connection->fresh()]);
        }

        return response()->json($oauth->verifyAdvertiser($connection) + ['connection' => $connection->fresh()]);
    }

    public function startAccounts(Request $request, TikTokBusinessOAuth $oauth)
    {
        abort_unless($oauth->accountsEnabled(), 503, 'TikTok Accounts API OAuth is not configured.');
        $tenantId = $this->tenant($request);
        $validated = $request->validate(['connection_id' => ['sometimes', 'required', 'integer', 'min:1']]);
        $connectionId = $validated['connection_id'] ?? null;
        if ($connectionId !== null) {
            TikTokBusinessConnection::where('tenant_id', $tenantId)
                ->where('connection_type', 'accounts_api')
                ->findOrFail($connectionId);
        }

        $state = $this->issueState($tenantId, $request->user()->id, 'accounts_api', $connectionId);

        return response()->json(['url' => $oauth->accountsAuthorizationUrl($state)])->header('Cache-Control', 'no-store');
    }

    public function accountsCallback(Request $request, TikTokBusinessOAuth $oauth)
    {
        $state = $request->query('state');
        $code = $request->query('code');
        $status = 'invalid_state';

        if (is_string($state) && preg_match('/^[a-f0-9]{64}$/D', $state)) {
            $attempt = $this->consumeState($state, 'accounts_api');
            $user = $attempt
                ? User::whereKey($attempt->user_id)->where('tenant_id', $attempt->tenant_id)->first()
                : null;

            if ($user && $user->status !== 'blocked') {
                if ($request->query('error') !== null) {
                    $status = 'denied';
                } elseif ($oauth->accountsEnabled() && is_string($code) && $code !== '' && strlen($code) <= 4096) {
                    $receipt = $this->issueReceipt($attempt->tenant_id, $attempt->user_id, 'accounts_api', $attempt->connection_id, $code);
                    $status = 'confirm_accounts#tt_biz_receipt=' . $receipt;
                } else {
                    $status = 'failed';
                }
            }
        }

        return redirect()->away(rtrim((string) config('services.tiktok_business.frontend_url'), '/') . '/social-planner/accounts?tiktok_business=' . $status)
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function confirmAccounts(Request $request, TikTokBusinessOAuth $oauth)
    {
        abort_unless($oauth->accountsEnabled(), 503);
        $validated = $request->validate(['receipt' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D']]);
        $attempt = $this->consumeReceipt($validated['receipt'], $this->tenant($request), $request->user()->id, 'accounts_api');

        try {
            $connection = $oauth->connectAccountsApi($attempt->tenant_id, Crypt::decryptString($attempt->authorization_code), $attempt->connection_id);
        } catch (Throwable $e) {
            return response()->json(['status' => 'failed', 'message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => $connection->status, 'connection' => $connection]);
    }

    public function accountsInsights(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $connection = TikTokBusinessConnection::where('tenant_id', $this->tenant($request))
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        $validated = $request->validate([
            'start_date' => ['sometimes', 'date'],
            'end_date' => ['sometimes', 'date'],
        ]);
        $endDate = $validated['end_date'] ?? now()->toDateString();
        $startDate = $validated['start_date'] ?? now()->subDays(29)->toDateString();

        try {
            return response()->json($accountsApi->getAccountInsights($connection, $startDate, $endDate));
        } catch (RuntimeException $e) {
            return response()->json(
                ['success' => false, 'message' => $e->getMessage()],
                $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 422
            );
        }
    }

    public function accountsVideos(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $connection = TikTokBusinessConnection::where('tenant_id', $this->tenant($request))
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        $validated = $request->validate([
            'cursor' => ['sometimes', 'nullable', 'string', 'max:255'],
            'max_count' => ['sometimes', 'integer', 'min:1', 'max:20'],
        ]);

        try {
            return response()->json($accountsApi->listVideos($connection, $validated['cursor'] ?? null, (int) ($validated['max_count'] ?? 20)));
        } catch (RuntimeException $e) {
            return response()->json(
                ['success' => false, 'message' => $e->getMessage()],
                $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 422
            );
        }
    }

    public function syncAccountsAnalytics(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        try {
            return response()->json($accountsApi->syncAccountAnalytics($tenantId, $connection));
        } catch (RuntimeException $e) {
            abort($e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 422, $e->getMessage());
        }
    }

    public function syncVideoComments(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        $validated = $request->validate([
            'video_id' => ['required', 'string', 'max:191'],
            'cursor' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        try {
            return response()->json($accountsApi->syncVideoComments($tenantId, $connection, $validated['video_id'], $validated['cursor'] ?? null));
        } catch (RuntimeException $e) {
            abort($e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 422, $e->getMessage());
        }
    }

    public function listAccountsComments(Request $request)
    {
        $tenantId = $this->tenant($request);
        $comments = SocialComment::where('tenant_id', $tenantId)
            ->where('platform', 'tiktok_business')
            ->latest('created_time')
            ->limit(50)
            ->get();

        return response()->json(['comments' => $comments]);
    }

    public function replyAccountsComment(Request $request, int $commentId, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $comment = SocialComment::where('tenant_id', $tenantId)
            ->where('platform', 'tiktok_business')
            ->findOrFail($commentId);

        $validated = $request->validate(['text' => ['required', 'string', 'max:150']]);
        $connId = (int) ($comment->metadata['tiktok_business_connection_id'] ?? 0);
        $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($connId);

        try {
            return response()->json($accountsApi->replyToComment($tenantId, $connection, $comment, $validated['text']));
        } catch (RuntimeException $e) {
            abort($e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 422, $e->getMessage());
        }
    }

    public function moderateComment(Request $request, int $commentId, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $comment = SocialComment::where('tenant_id', $tenantId)
            ->where('platform', 'tiktok_business')
            ->findOrFail($commentId);

        $validated = $request->validate(['action' => ['required', 'in:hide,unhide,delete']]);
        $connId = (int) ($comment->metadata['tiktok_business_connection_id'] ?? 0);
        $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($connId);

        try {
            return response()->json($accountsApi->moderateComment($tenantId, $connection, $comment, $validated['action']));
        } catch (RuntimeException $e) {
            abort($e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 422, $e->getMessage());
        }
    }

    public function disconnect(Request $request, int $id, TikTokBusinessOAuth $oauth)
    {
        $tenantId = $this->tenant($request);
        $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)->findOrFail($id);

        $revoked = $oauth->revokeToken($connection);

        SocialComment::where('tenant_id', $tenantId)
            ->where('platform', 'tiktok_business')
            ->where('metadata->tiktok_business_connection_id', $connection->id)
            ->delete();

        $connection->delete();

        return response()->json([
            'disconnected' => true,
            'revoked' => $revoked,
        ]);
    }

    public function syncConversations(Request $request, int $id, TikTokBusinessMessagingService $messaging)
    {
        $tenantId = $this->tenant($request);
        $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'messaging_account')
            ->findOrFail($id);

        try {
            return response()->json($messaging->syncConversationsToInbox($tenantId, $connection));
        } catch (RuntimeException $e) {
            abort($e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 422, $e->getMessage());
        }
    }

    public function sendMessage(Request $request, int $id, TikTokBusinessMessagingService $messaging)
    {
        $tenantId = $this->tenant($request);
        $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'messaging_account')
            ->findOrFail($id);

        $validated = $request->validate([
            'conversation_id' => ['required', 'string', 'max:191'],
            'text' => ['required', 'string', 'max:2000'],
        ]);

        try {
            return response()->json($messaging->sendReply($connection, $validated['conversation_id'], $validated['text'], $request->user()->id));
        } catch (RuntimeException $e) {
            abort($e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 422, $e->getMessage());
        }
    }

    public function syncForms(Request $request, int $id, TikTokLeadGenService $leads)
    {
        $tenantId = $this->tenant($request);
        $validated = $request->validate(['advertiser_id' => ['sometimes', 'string', 'max:191']]);

        try {
            return response()->json($leads->syncForms($tenantId, $id, $validated['advertiser_id'] ?? null));
        } catch (RuntimeException $e) {
            $status = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 422;
            return response()->json(['success' => false, 'message' => $e->getMessage()], $status);
        }
    }

    public function syncLeads(Request $request, int $formId, TikTokLeadGenService $leads)
    {
        try {
            return response()->json($leads->syncLeads($this->tenant($request), $formId));
        } catch (RuntimeException $e) {
            $status = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 422;
            return response()->json(['success' => false, 'message' => $e->getMessage()], $status);
        }
    }

    public function createTestLead(Request $request, int $formId, TikTokLeadGenService $leads)
    {
        $validated = $request->validate(['lead_data' => ['sometimes', 'array']]);
        try {
            return response()->json($leads->createTestLead($this->tenant($request), $formId, $validated['lead_data'] ?? []));
        } catch (RuntimeException $e) {
            $status = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 422;
            return response()->json(['success' => false, 'message' => $e->getMessage()], $status);
        }
    }

    public function webhookMessaging(Request $request, TikTokBusinessMessagingService $messaging)
    {
        $sig = $request->header('X-TikTok-Signature') ?? $request->header('TikTok-Signature');
        try {
            return response()->json($messaging->handleWebhook($request->all(), $sig, $request->getContent()));
        } catch (RuntimeException $e) {
            abort($e->getCode() === 401 ? 401 : 422, $e->getMessage());
        }
    }

    public function webhookLeads(Request $request, TikTokLeadGenService $leads)
    {
        $sig = $request->header('X-TikTok-Signature') ?? $request->header('TikTok-Signature');
        try {
            return response()->json($leads->handleWebhook($request->all(), $sig, $request->getContent()));
        } catch (RuntimeException $e) {
            abort($e->getCode() === 401 ? 401 : 422, $e->getMessage());
        }
    }

    public function listUrlProperties(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $conn = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        try {
            $sync = $request->boolean('sync', false);
            $items = $sync
                ? $accountsApi->listUrlProperties($conn)
                : TikTokBusinessUrlProperty::where('tiktok_business_connection_id', $conn->id)->get()->all();

            return response()->json([
                'success' => true,
                'default_media_host' => $accountsApi->defaultMediaHost(),
                'properties' => array_map(fn (TikTokBusinessUrlProperty $p) => $this->formatUrlProperty($p), $items),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function addUrlProperty(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $conn = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        $validated = $request->validate([
            'host' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        try {
            $prop = $accountsApi->addUrlProperty($conn, $validated['host'] ?? null);
            return response()->json([
                'success' => true,
                'property' => $this->formatUrlProperty($prop),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function verifyUrlProperty(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $conn = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        $validated = $request->validate([
            'host' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        try {
            $prop = $accountsApi->verifyUrlProperty($conn, $validated['host'] ?? null);
            return response()->json([
                'success' => true,
                'property' => $this->formatUrlProperty($prop),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    private function formatUrlProperty(TikTokBusinessUrlProperty $prop): array
    {
        return [
            'id' => $prop->id,
            'host' => $prop->host,
            'property_type' => $prop->property_type,
            'property_id' => $prop->property_id,
            'signature' => $prop->signature,
            'status' => $prop->status,
            'last_error' => $prop->last_error,
            'last_request_id' => $prop->last_request_id,
            'verified_at' => $prop->verified_at?->toIso8601String(),
            'last_checked_at' => $prop->last_checked_at?->toIso8601String(),
            'dns_record' => $prop->signature ? [
                'type' => 'TXT',
                'host' => $prop->host,
                'value' => $prop->signature,
            ] : null,
        ];
    }

    public function publishVideo(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $conn = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        $validated = $request->validate([
            'video_url' => ['required', 'url', 'max:2048'],
            'caption' => ['nullable', 'string', 'max:2200'],
            'disable_comment' => ['sometimes', 'boolean'],
            'disable_duet' => ['sometimes', 'boolean'],
            'disable_stitch' => ['sometimes', 'boolean'],
        ]);

        try {
            $result = $accountsApi->publishVideo($conn, $validated['video_url'], (string) ($validated['caption'] ?? ''), $validated);
            return response()->json(['success' => true, 'data' => $result]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function publishPhoto(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $conn = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        $validated = $request->validate([
            'photo_urls' => ['required', 'array', 'min:1', 'max:35'],
            'photo_urls.*' => ['required', 'url', 'max:2048'],
            'caption' => ['nullable', 'string', 'max:2200'],
            'cover_index' => ['sometimes', 'integer', 'min:0'],
            'disable_comment' => ['sometimes', 'boolean'],
            'auto_add_music' => ['sometimes', 'boolean'],
            'privacy_level' => ['sometimes', 'string', 'max:50'],
        ]);

        try {
            $result = $accountsApi->publishPhoto($conn, $validated['photo_urls'], (string) ($validated['caption'] ?? ''), $validated);
            return response()->json(['success' => true, 'data' => $result]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function publishStatus(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $conn = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        $validated = $request->validate(['publish_id' => ['required', 'string', 'max:191']]);
        try {
            return response()->json(['success' => true, 'data' => $accountsApi->getPublishStatus($conn, $validated['publish_id'])]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function videoSettings(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $conn = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        try {
            return response()->json(['success' => true, 'data' => $accountsApi->getVideoSettings($conn)]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function searchLocations(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $conn = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        $validated = $request->validate(['keyword' => ['required', 'string', 'max:100']]);
        try {
            return response()->json(['success' => true, 'data' => $accountsApi->searchLocations($conn, $validated['keyword'])]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function hashtagSuggestions(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $conn = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        $validated = $request->validate(['keyword' => ['required', 'string', 'max:100']]);
        try {
            return response()->json(['success' => true, 'data' => $accountsApi->getHashtagSuggestions($conn, $validated['keyword'])]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function authorizePost(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $conn = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        $validated = $request->validate(['item_id' => ['required', 'string', 'max:191']]);
        try {
            return response()->json(['success' => true, 'data' => $accountsApi->authorizePost($conn, $validated['item_id'])]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function postAuthorizationStatus(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $conn = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        $validated = $request->validate(['item_id' => ['required', 'string', 'max:191']]);
        try {
            return response()->json(['success' => true, 'data' => $accountsApi->getPostAuthorizationStatus($conn, $validated['item_id'])]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function deletePostAuthorization(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $conn = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        $validated = $request->validate(['item_id' => ['required', 'string', 'max:191']]);
        try {
            return response()->json(['success' => true, 'data' => $accountsApi->deletePostAuthorization($conn, $validated['item_id'])]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function updatePostAuthorizationSetting(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $conn = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        $validated = $request->validate([
            'item_id' => ['required', 'string', 'max:191'],
            'authorization_code_status' => ['sometimes', 'string', 'max:50'],
        ]);
        try {
            return response()->json(['success' => true, 'data' => $accountsApi->updatePostAuthorizationSetting($conn, $validated['item_id'], $validated)]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function listCommentReplies(Request $request, int $commentId, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $comment = SocialComment::where('tenant_id', $tenantId)
            ->where('platform', 'tiktok_business')
            ->findOrFail($commentId);
        $conn = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail((int) ($comment->metadata['tiktok_business_connection_id'] ?? 0));

        try {
            return response()->json([
                'success' => true,
                'data' => $accountsApi->listCommentReplies($conn, (string) $comment->post_id, (string) $comment->comment_id, $request->query('cursor')),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function createComment(Request $request, int $id, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $conn = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail($id);

        $validated = $request->validate([
            'video_id' => ['required', 'string', 'max:191'],
            'text' => ['required', 'string', 'max:150'],
        ]);

        try {
            return response()->json([
                'success' => true,
                'data' => $accountsApi->createComment($tenantId, $conn, $validated['video_id'], $validated['text']),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function likeComment(Request $request, int $commentId, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $comment = SocialComment::where('tenant_id', $tenantId)
            ->where('platform', 'tiktok_business')
            ->findOrFail($commentId);
        $conn = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail((int) ($comment->metadata['tiktok_business_connection_id'] ?? 0));

        $validated = $request->validate(['action' => ['sometimes', 'in:LIKE,UNLIKE']]);
        try {
            return response()->json([
                'success' => true,
                'data' => $accountsApi->likeComment($conn, (string) $comment->post_id, (string) $comment->comment_id, $validated['action'] ?? 'LIKE'),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function pinComment(Request $request, int $commentId, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $comment = SocialComment::where('tenant_id', $tenantId)
            ->where('platform', 'tiktok_business')
            ->findOrFail($commentId);
        $conn = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'accounts_api')
            ->findOrFail((int) ($comment->metadata['tiktok_business_connection_id'] ?? 0));

        $validated = $request->validate(['action' => ['sometimes', 'in:PIN,UNPIN']]);
        try {
            return response()->json([
                'success' => true,
                'data' => $accountsApi->pinComment($conn, (string) $comment->post_id, (string) $comment->comment_id, $validated['action'] ?? 'PIN'),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function leadFields(Request $request, int $id, TikTokLeadGenService $leadGen)
    {
        $validated = $request->validate([
            'advertiser_id' => ['required', 'string', 'max:64'],
            'page_id' => ['nullable', 'string', 'max:64'],
        ]);
        try {
            return response()->json([
                'success' => true,
                'data' => $leadGen->getLeadFields($this->tenant($request), $id, $validated['advertiser_id'], $validated['page_id'] ?? null),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function directLeads(Request $request, int $id, TikTokLeadGenService $leadGen)
    {
        $validated = $request->validate([
            'advertiser_id' => ['required', 'string', 'max:64'],
            'page_id' => ['nullable', 'string', 'max:64'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'page_size' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        try {
            return response()->json([
                'success' => true,
                'data' => $leadGen->getDirectLeads(
                    $this->tenant($request),
                    $id,
                    $validated['advertiser_id'],
                    $validated['page_id'] ?? null,
                    (int) ($validated['page'] ?? 1),
                    (int) ($validated['page_size'] ?? 50)
                ),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function listLeadTasks(Request $request, int $id, TikTokLeadGenService $leadGen)
    {
        $validated = $request->validate([
            'advertiser_id' => ['required', 'string', 'max:64'],
            'page_id' => ['nullable', 'string', 'max:64'],
        ]);
        try {
            return response()->json([
                'success' => true,
                'data' => $leadGen->listLeadTasks($this->tenant($request), $id, $validated['advertiser_id'], $validated['page_id'] ?? null),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function createLeadTask(Request $request, int $id, TikTokLeadGenService $leadGen)
    {
        $validated = $request->validate([
            'advertiser_id' => ['required', 'string', 'max:64'],
            'page_id' => ['required', 'string', 'max:64'],
            'start_time' => ['nullable', 'string', 'max:64'],
            'end_time' => ['nullable', 'string', 'max:64'],
        ]);
        try {
            return response()->json([
                'success' => true,
                'data' => $leadGen->createLeadTask($this->tenant($request), $id, $validated['advertiser_id'], $validated['page_id'], $validated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function leadTaskStatus(Request $request, int $id, TikTokLeadGenService $leadGen)
    {
        $validated = $request->validate([
            'advertiser_id' => ['required', 'string', 'max:64'],
            'task_id' => ['required', 'string', 'max:128'],
        ]);
        try {
            return response()->json([
                'success' => true,
                'data' => $leadGen->getLeadTaskStatus($this->tenant($request), $id, $validated['advertiser_id'], $validated['task_id']),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function downloadLeadTask(Request $request, int $formId, TikTokLeadGenService $leadGen)
    {
        $validated = $request->validate(['task_id' => ['required', 'string', 'max:128']]);
        try {
            return response()->json([
                'success' => true,
                'data' => $leadGen->downloadLeadTask($this->tenant($request), $formId, $validated['task_id']),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function addLeadForm(Request $request, int $id, TikTokLeadGenService $leadGen)
    {
        $validated = $request->validate([
            'page_id' => ['required', 'string', 'max:64'],
            'name' => ['nullable', 'string', 'max:191'],
        ]);
        try {
            $form = $leadGen->registerFormByPageId($this->tenant($request), $id, $validated['page_id'], $validated['name'] ?? null);
            return response()->json(['success' => true, 'data' => $form]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function listLeadSubmissions(Request $request)
    {
        $tenantId = $this->tenant($request);
        $query = TikTokLeadSubmission::with([
            'form:id,name,page_id',
            'contact:id,name,phone,email',
            'assignedUser:id,name,email',
            'conversation:id,platform_conversation_id,last_message_preview,last_message_at',
        ])->where('tenant_id', $tenantId);

        if ($request->filled('search')) {
            $s = '%' . trim((string) $request->query('search')) . '%';
            $query->where(function ($q) use ($s) {
                $q->where('lead_id', 'like', $s)
                    ->orWhere('full_name', 'like', $s)
                    ->orWhere('email', 'like', $s)
                    ->orWhere('phone', 'like', $s)
                    ->orWhere('campaign_name', 'like', $s)
                    ->orWhere('message', 'like', $s)
                    ->orWhereHas('contact', fn ($cq) => $cq->where('name', 'like', $s)->orWhere('email', 'like', $s)->orWhere('phone', 'like', $s));
            });
        }
        if ($request->filled('form_id')) {
            $query->where('tiktok_lead_form_id', (int) $request->query('form_id'));
        }
        if ($request->filled('source_type')) {
            $query->where('source_type', (string) $request->query('source_type'));
        }
        if ($request->filled('lead_status')) {
            $query->where('lead_status', (string) $request->query('lead_status'));
        }
        if ($request->filled('account_id')) {
            $query->where('platform_account_id', (string) $request->query('account_id'));
        }
        if ($request->filled('campaign')) {
            $c = (string) $request->query('campaign');
            $query->where(fn ($q) => $q->where('campaign_name', $c)->orWhere('campaign_id', $c));
        }
        if ($request->filled('assigned_user_id')) {
            $query->where('assigned_user_id', (int) $request->query('assigned_user_id'));
        }
        if ($request->query('qualified') === 'yes') {
            $query->where('ai_score', '>=', 70);
        } elseif ($request->query('qualified') === 'no') {
            $query->where(fn ($q) => $q->whereNull('ai_score')->orWhere('ai_score', '<', 70));
        }
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', (string) $request->query('date_from'));
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', (string) $request->query('date_to'));
        }

        return response()->json([
            'success' => true,
            'data' => $query->orderByDesc('created_at')->paginate(25),
        ]);
    }

    public function leadsDashboard(Request $request, TikTokBusinessOAuth $oauth)
    {
        $tenantId = $this->tenant($request);
        $base = TikTokLeadSubmission::where('tenant_id', $tenantId);

        $bySource = (clone $base)->selectRaw('source_type, COUNT(*) as total')->groupBy('source_type')->pluck('total', 'source_type');
        $byStatus = (clone $base)->selectRaw('lead_status, COUNT(*) as total')->groupBy('lead_status')->pluck('total', 'lead_status');

        $connections = TikTokBusinessConnection::where('tenant_id', $tenantId)->get();
        $advConn = $connections->where('connection_type', 'advertiser')->first();
        $msgConn = $connections->where('connection_type', 'messaging_account')->first();
        $accConn = $connections->where('connection_type', 'accounts_api')->first();

        $advScopes = array_map('strval', (array) ($advConn?->granted_scopes ?? []));
        $accScopes = array_map('strtolower', (array) ($accConn?->granted_scopes ?? []));

        $capabilities = [
            [
                'feature' => 'Instant Lead Generation Forms',
                'api_access' => $advConn && in_array('18000000', $advScopes, true) ? 'connected' : 'authorization_required',
                'permission_status' => in_array('18000000', $advScopes, true) ? 'Granted (Lead Management 18000000)' : 'Missing Lead Management scope',
                'account_eligibility' => $advConn ? 'Advertiser ' . ($advConn->advertiser_ids[0] ?? $advConn->account_id) : 'Not connected',
                'implementation_status' => 'Implemented (Forms, Polling, Webhooks, Tasks)',
                'missing_approval' => $advConn ? null : 'Authorize Advertiser account',
            ],
            [
                'feature' => 'TikTok Direct Messages & Messaging Ads',
                'api_access' => config('services.tiktok_business.messaging_approved') && $msgConn ? 'connected' : 'pending_app_approval',
                'permission_status' => config('services.tiktok_business.messaging_approved') ? 'Approved' : 'Pending TikTok Business Messaging API Approval',
                'account_eligibility' => $msgConn ? $msgConn->name : 'Requires Business Messaging solution activation',
                'implementation_status' => 'Webhook & Conversation Sync Ready',
                'missing_approval' => config('services.tiktok_business.messaging_approved') ? null : 'Business Messaging API (im.message.read, im.message.send)',
            ],
            [
                'feature' => 'Comment-to-Lead Inquiry Capture',
                'api_access' => $accConn && in_array('comment.list', $accScopes, true) ? 'connected' : 'authorization_required',
                'permission_status' => in_array('comment.list', $accScopes, true) ? 'Granted (comment.list)' : 'Missing comment.list scope',
                'account_eligibility' => $accConn ? ('@' . ($accConn->username ?: $accConn->name)) : 'Not connected',
                'implementation_status' => 'Implemented (Opt-in Comment Promotion)',
                'missing_approval' => null,
            ],
            [
                'feature' => 'Organic Profile Inquiries (Non-DM)',
                'api_access' => 'unavailable',
                'permission_status' => 'No Official TikTok API Endpoint',
                'account_eligibility' => 'Not exposed by TikTok Business API',
                'implementation_status' => 'Captured via DM or Comments when available',
                'missing_approval' => 'TikTok does not provide a separate profile inquiry API',
            ],
        ];

        $campaigns = (clone $base)
            ->whereNotNull('campaign_name')
            ->where('campaign_name', '!=', '')
            ->select('campaign_name')
            ->distinct()
            ->pluck('campaign_name')
            ->values();

        $agents = User::where('tenant_id', $tenantId)
            ->select('id', 'name', 'email')
            ->orderBy('name')
            ->get();

        $syncLogs = TikTokLeadSyncLog::where('tenant_id', $tenantId)
            ->latest('id')
            ->limit(10)
            ->get();

        return response()->json([
            'success' => true,
            'metrics' => [
                'total' => (int) $bySource->sum(),
                'instant_form' => (int) ($bySource['instant_form'] ?? 0),
                'direct_message' => (int) ($bySource['direct_message'] ?? 0),
                'messaging_ad' => (int) ($bySource['messaging_ad'] ?? 0),
                'organic' => (int) (($bySource['organic'] ?? 0) + ($bySource['comment'] ?? 0)),
                'new' => (int) ($byStatus['new'] ?? 0),
                'qualified' => (int) (($byStatus['qualified'] ?? 0) + (clone $base)->where('ai_score', '>=', 70)->where('lead_status', '!=', 'qualified')->count()),
                'converted' => (int) ($byStatus['converted'] ?? 0),
            ],
            'capabilities' => $capabilities,
            'campaigns' => $campaigns,
            'agents' => $agents,
            'accounts' => $connections->map(fn ($c) => [
                'account_id' => $c->connection_type === 'advertiser' ? ($c->advertiser_ids[0] ?? $c->account_id) : $c->account_id,
                'name' => $c->name,
                'connection_type' => $c->connection_type,
            ])->values(),
            'sync_logs' => $syncLogs,
            'last_synced_at' => $syncLogs->first()?->finished_at?->toIso8601String(),
        ]);
    }

    public function syncAllLeads(Request $request, TikTokLeadGenService $leads)
    {
        try {
            return response()->json(['success' => true] + $leads->syncAllForTenant($this->tenant($request), 'manual'));
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 422);
        }
    }

    public function updateLeadSubmission(Request $request, int $id)
    {
        $tenantId = $this->tenant($request);
        $lead = TikTokLeadSubmission::where('tenant_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'lead_status' => ['sometimes', 'in:new,contacted,interested,qualified,follow_up,converted,lost'],
            'assigned_user_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        if (array_key_exists('assigned_user_id', $validated) && $validated['assigned_user_id'] !== null) {
            User::where('tenant_id', $tenantId)->findOrFail((int) $validated['assigned_user_id']);
        }

        $lead->update($validated);

        return response()->json([
            'success' => true,
            'data' => $lead->fresh(['form:id,name,page_id', 'contact:id,name,phone,email', 'assignedUser:id,name,email']),
        ]);
    }

    public function qualifyLeadSubmission(Request $request, int $id, TikTokLeadQualificationService $qualifier)
    {
        $lead = TikTokLeadSubmission::where('tenant_id', $this->tenant($request))->findOrFail($id);
        $qualified = $qualifier->qualify($lead);

        return response()->json([
            'success' => true,
            'data' => $qualified->load(['form:id,name,page_id', 'contact:id,name,phone,email', 'assignedUser:id,name,email']),
        ]);
    }

    public function deleteLeadSubmission(Request $request, int $id, TikTokLeadGenService $leads)
    {
        $leads->deleteLead($this->tenant($request), $id);
        return response()->json(['success' => true]);
    }

    public function promoteCommentToLead(Request $request, int $commentId, TikTokAccountsApiService $accountsApi)
    {
        $tenantId = $this->tenant($request);
        $comment = SocialComment::where('tenant_id', $tenantId)
            ->where('platform', 'tiktok_business')
            ->findOrFail($commentId);

        $res = $accountsApi->promoteCommentToLead($tenantId, $comment);
        return response()->json(['success' => true] + $res);
    }

    private function buildPayload(int $tenantId, TikTokBusinessOAuth $oauth, ?TikTokAccountsApiService $accountsApi = null): array
    {
        $appConfigured = $oauth->appConfigured();
        $sandbox = (bool) config('services.tiktok_business.sandbox');
        $connections = TikTokBusinessConnection::where('tenant_id', $tenantId)->get();
        $messagingAccounts = $connections->where('connection_type', 'messaging_account')->values();
        $advertiserAccounts = $connections->where('connection_type', 'advertiser')->values();
        $accountsApiConnections = $connections->where('connection_type', 'accounts_api')->values();

        $messagingStatus = $this->resolveMessagingStatus($appConfigured, $oauth->messagingEnabled(), $sandbox, $messagingAccounts->first());
        $leadsStatus = $this->resolveLeadsStatus($appConfigured, $oauth->advertiserEnabled(), $sandbox, $advertiserAccounts->first());
        $accountsStatus = $this->resolveAccountsStatus($appConfigured, $oauth->accountsEnabled(), $sandbox, $accountsApiConnections->first());

        $forms = TikTokLeadForm::where('tenant_id', $tenantId)->latest('id')->limit(20)->get(['id', 'advertiser_id', 'page_id', 'name', 'status', 'last_synced_at']);
        $submissionsCount = TikTokLeadSubmission::where('tenant_id', $tenantId)->count();

        $accountsApi ??= app(TikTokAccountsApiService::class);
        $urlPropsByConn = TikTokBusinessUrlProperty::where('tenant_id', $tenantId)
            ->whereIn('tiktok_business_connection_id', $accountsApiConnections->pluck('id'))
            ->get()
            ->groupBy('tiktok_business_connection_id');

        $formattedAccounts = $accountsApiConnections->map(function (TikTokBusinessConnection $c) use ($accountsApi, $urlPropsByConn) {
            $props = ($urlPropsByConn->get($c->id) ?? collect())
                ->map(fn (TikTokBusinessUrlProperty $p) => $this->formatUrlProperty($p))
                ->values()
                ->all();
            return $c->toArray() + [
                'capabilities' => $accountsApi->capabilities($c),
                'default_media_host' => $accountsApi->defaultMediaHost(),
                'url_properties' => $props,
            ];
        })->values();

        return [
            'configured' => $appConfigured,
            'sandbox' => $sandbox,
            'advertiser_oauth_enabled' => $oauth->advertiserEnabled(),
            'messaging_oauth_enabled' => $oauth->messagingEnabled(),
            'accounts_oauth_enabled' => $oauth->accountsEnabled(),
            'messaging' => [
                'status' => $messagingStatus,
                'approved' => (bool) config('services.tiktok_business.messaging_approved'),
                'accounts' => $messagingAccounts,
            ],
            'leads' => [
                'status' => $leadsStatus,
                'approved' => (bool) config('services.tiktok_business.leads_approved'),
                'accounts' => $advertiserAccounts,
                'forms' => $forms,
                'submissions_count' => $submissionsCount,
            ],
            'accounts_api' => [
                'status' => $accountsStatus,
                'approved' => (bool) config('services.tiktok_business.accounts_approved'),
                'accounts' => $formattedAccounts,
            ],
        ];
    }

    private function resolveAccountsStatus(bool $appConfigured, bool $oauthEnabled, bool $sandbox, ?TikTokBusinessConnection $account): string
    {
        if (!$appConfigured || !$oauthEnabled) {
            return 'pending_app_approval';
        }
        if (!$account) {
            return 'authorization_required';
        }
        if ($account->expires_at && $account->expires_at->isPast()) {
            return 'token_expired';
        }
        if ($account->status === 'connected') {
            if (!config('services.tiktok_business.accounts_approved')) {
                return $sandbox ? 'available_for_testing' : 'pending_app_approval';
            }
            return 'connected';
        }
        return $account->status ?: 'unavailable';
    }

    private function resolveMessagingStatus(bool $appConfigured, bool $oauthEnabled, bool $sandbox, ?TikTokBusinessConnection $account): string
    {
        if (!$appConfigured || !$oauthEnabled) {
            return 'pending_app_approval';
        }
        if (!$account) {
            return 'authorization_required';
        }
        if ($account->expires_at && $account->expires_at->isPast()) {
            return 'token_expired';
        }
        if ($account->status === 'connected') {
            return $sandbox ? 'available_for_testing' : 'connected';
        }
        return $account->status ?: 'unavailable';
    }

    private function resolveLeadsStatus(bool $appConfigured, bool $oauthEnabled, bool $sandbox, ?TikTokBusinessConnection $account): string
    {
        if (!$appConfigured || !$oauthEnabled) {
            return 'pending_app_approval';
        }
        if (!$account) {
            return 'advertiser_authorization_required';
        }
        if ($account->status === 'connected') {
            return empty($account->advertiser_ids)
                ? 'advertiser_authorization_required'
                : ($sandbox ? 'available_for_testing' : 'connected');
        }
        return $account->status ?: 'unavailable';
    }

    private function issueState(int $tenantId, int $userId, string $type, ?int $connectionId): string
    {
        $state = bin2hex(random_bytes(32));
        DB::table('tiktok_business_oauth_states')->where('expires_at', '<=', now())->delete();
        DB::table('tiktok_business_oauth_states')->insert([
            'digest' => hash('sha256', $state),
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'connection_type' => $type,
            'connection_id' => $connectionId,
            'expires_at' => now()->addMinutes(10),
        ]);

        return $state;
    }

    private function consumeState(string $state, string $type): ?object
    {
        $query = DB::table('tiktok_business_oauth_states')
            ->where('digest', hash('sha256', $state))
            ->where('connection_type', $type)
            ->whereNull('authorization_code')
            ->where('expires_at', '>', now());
        $attempt = $query->first();

        return $attempt && $query->delete() === 1 ? $attempt : null;
    }

    private function issueReceipt(int $tenantId, int $userId, string $type, ?int $connectionId, string $code): string
    {
        $receipt = bin2hex(random_bytes(32));
        DB::table('tiktok_business_oauth_states')->insert([
            'digest' => hash('sha256', $receipt),
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'connection_type' => $type,
            'connection_id' => $connectionId,
            'authorization_code' => Crypt::encryptString($code),
            'expires_at' => now()->addMinutes(2),
        ]);

        return $receipt;
    }

    private function consumeReceipt(string $receipt, int $tenantId, int $userId, string $type): object
    {
        $query = DB::table('tiktok_business_oauth_states')
            ->where('digest', hash('sha256', $receipt))
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('connection_type', $type)
            ->whereNotNull('authorization_code')
            ->where('expires_at', '>', now());
        $attempt = $query->first();
        abort_unless($attempt && $query->delete() === 1, 422, 'TikTok Business authorization expired or belongs to another session.');

        return $attempt;
    }

    private function tenant(Request $request): int
    {
        $tenant = (int) $request->user()->tenant_id;
        abort_unless($tenant > 0, 403);

        return $tenant;
    }
}
