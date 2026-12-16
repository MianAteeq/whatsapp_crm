<?php

namespace App\Http\Controllers\Api\Social;

use App\Http\Controllers\Controller;
use App\Models\SnapchatConnection;
use App\Models\SnapchatLeadForm;
use App\Models\SnapchatLeadSubmission;
use App\Services\Social\SnapchatLeadAdsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class SnapchatLeadAdsController extends Controller
{
    public function __construct(
        protected SnapchatLeadAdsService $leads
    ) {}

    /**
     * Read-only capability report: token state, organizations, ad accounts, form visibility.
     * Lead retrieval is always reported as webhook_only because Snapchat documents no pull endpoint.
     */
    public function capability(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->leads->capabilityReport($this->tenant($request)),
            'lead_retrieval' => 'webhook_only',
        ]);
    }

    public function metrics(Request $request): JsonResponse
    {
        $tenantId = $this->tenant($request);

        return response()->json([
            'success' => true,
            'data' => [
                'total_forms' => SnapchatLeadForm::where('tenant_id', $tenantId)->count(),
                'active_forms' => SnapchatLeadForm::where('tenant_id', $tenantId)->where('is_active', true)->count(),
                'forms_with_webhook' => SnapchatLeadForm::where('tenant_id', $tenantId)
                    ->whereNotNull('webhook_integration_id')->count(),
                'total_leads' => SnapchatLeadSubmission::where('tenant_id', $tenantId)->count(),
                'synced_leads' => SnapchatLeadSubmission::where('tenant_id', $tenantId)
                    ->where('sync_status', SnapchatLeadSubmission::STATUS_SYNCED)->count(),
                'failed_leads' => SnapchatLeadSubmission::where('tenant_id', $tenantId)
                    ->where('sync_status', SnapchatLeadSubmission::STATUS_FAILED)->count(),
            ],
        ]);
    }

    public function syncForms(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'connection_id' => ['required', 'integer', 'min:1'],
        ]);

        $connection = SnapchatConnection::where('tenant_id', $this->tenant($request))
            ->findOrFail($validated['connection_id']);
        Gate::authorize('update', $connection);

        return $this->guard(fn () => response()->json([
            'success' => true,
            'data' => $this->leads->syncForms($this->tenant($request), $validated['connection_id']),
        ]));
    }

    public function forms(Request $request): JsonResponse
    {
        $query = SnapchatLeadForm::with('connection:id,name,account_id,status')
            ->where('tenant_id', $this->tenant($request));

        if ($request->filled('connection_id')) {
            $query->where('snapchat_connection_id', $request->input('connection_id'));
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        return response()->json(['success' => true, 'data' => $query->orderByDesc('created_at')->get()]);
    }

    public function form(Request $request, int $id): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->findForm($request, $id),
        ]);
    }

    public function updateForm(Request $request, int $id): JsonResponse
    {
        $form = $this->findForm($request, $id);
        $validated = $request->validate([
            'is_active' => ['sometimes', 'boolean'],
            'auto_sync' => ['sometimes', 'boolean'],
            'crm_mapping' => ['sometimes', 'array'],
            'crm_mapping.*' => ['nullable', 'string', 'max:100'],
            'rules' => ['sometimes', 'array'],
        ]);

        $form->update($validated);

        return response()->json([
            'success' => true,
            'data' => $form->fresh(),
        ]);
    }

    public function registerWebhook(Request $request, int $id): JsonResponse
    {
        $form = $this->findForm($request, $id);
        $validated = $request->validate([
            'webhook_url' => ['sometimes', 'nullable', 'url', 'max:2048', 'starts_with:https://'],
        ]);

        $webhookUrl = $validated['webhook_url']
            ?? rtrim((string) config('app.url'), '/') . '/api/v1/social/snapchat/leadgen/webhook';

        return $this->guard(fn () => response()->json([
            'success' => true,
            'data' => $this->leads->registerWebhook($form, $webhookUrl),
        ]));
    }

    public function deleteWebhook(Request $request, int $id): JsonResponse
    {
        $form = $this->findForm($request, $id);

        return $this->guard(function () use ($form) {
            $this->leads->deleteWebhook($form);

            return response()->json(['success' => true, 'data' => $form->fresh()]);
        });
    }

    public function submissions(Request $request): JsonResponse
    {
        $query = SnapchatLeadSubmission::with(['form:id,name,form_id', 'contact:id,name,email,phone'])
            ->where('tenant_id', $this->tenant($request));

        if ($request->filled('snapchat_lead_form_id')) {
            $query->where('snapchat_lead_form_id', $request->input('snapchat_lead_form_id'));
        }

        if ($request->filled('sync_status')) {
            $query->where('sync_status', $request->input('sync_status'));
        }

        return response()->json([
            'success' => true,
            'data' => $query->orderByDesc('created_at')->paginate((int) $request->input('per_page', 20)),
        ]);
    }

    /**
     * Re-run CRM mapping from the stored webhook payload. No provider call is made,
     * because Snapchat exposes no endpoint to re-fetch a lead.
     */
    public function reprocess(Request $request, int $id): JsonResponse
    {
        $submission = SnapchatLeadSubmission::where('tenant_id', $this->tenant($request))->findOrFail($id);
        $form = $submission->form;

        if (!$form) {
            return response()->json([
                'success' => false,
                'message' => 'The lead form for this submission no longer exists.',
            ], 409);
        }

        return $this->guard(function () use ($submission, $form) {
            $submission->update([
                'mapped_data' => $this->leads->mapPayloadToContact($submission->raw_payload, $form->crm_mapping ?? []),
                'error_message' => null,
            ]);

            return response()->json(['success' => true, 'data' => $submission->fresh(['form', 'contact'])]);
        });
    }

    /**
     * Public Snapchat webhook receiver.
     * Signature is validated with the per-ad-account HMAC secret stored on the form.
     */
    public function webhook(Request $request): JsonResponse
    {
        $rawBody = (string) $request->getContent();
        $payload = json_decode($rawBody, true);

        if (!is_array($payload)) {
            return response()->json(['status' => 'invalid_payload'], 400);
        }

        $form = $this->leads->resolveForm($payload);
        if (!$form || !$form->webhook_hmac_secret) {
            Log::warning('[SnapchatLeadAds] Webhook for unknown or unregistered form.', [
                'form_id' => $payload['form_id'] ?? null,
            ]);

            return response()->json(['status' => 'unknown_form'], 404);
        }

        $signature = $request->header('Signature');
        if (!$this->leads->verifySignature(
            $rawBody,
            $request->header('t'),
            is_string($signature) ? $signature : null,
            (string) $form->webhook_hmac_secret
        )) {
            Log::warning('[SnapchatLeadAds] Rejected webhook with invalid HMAC signature.', [
                'form_id' => $form->form_id,
            ]);

            return response()->json(['status' => 'invalid_signature'], 403);
        }

        try {
            $submission = $this->leads->handleInboundLead($payload);
        } catch (Throwable $error) {
            Log::error('[SnapchatLeadAds] Lead ingestion failed: ' . $error->getMessage());

            return response()->json(['status' => 'failed'], 500);
        }

        return response()->json([
            'status' => match (true) {
                $submission === null => 'ignored',
                !$submission->wasRecentlyCreated => 'duplicate',
                $submission->sync_status === SnapchatLeadSubmission::STATUS_SYNCED => 'processed',
                default => 'stored',
            },
        ]);
    }

    private function findForm(Request $request, int $id): SnapchatLeadForm
    {
        $form = SnapchatLeadForm::with('connection')->where('tenant_id', $this->tenant($request))->findOrFail($id);
        if ($form->connection) {
            Gate::authorize('update', $form->connection);
        }

        return $form;
    }

    private function tenant(Request $request): int
    {
        $tenant = (int) $request->user()->tenant_id;
        abort_unless($tenant > 0, 403);

        return $tenant;
    }

    /**
     * Surface provider failures as typed responses without leaking request details.
     */
    private function guard(callable $callback): JsonResponse
    {
        try {
            return $callback();
        } catch (RuntimeException $error) {
            return response()->json([
                'success' => false,
                'error' => match ($error->getCode()) {
                    401 => 'authentication_failure',
                    403 => 'access_denied',
                    404 => 'not_found',
                    409 => 'reconnect_required',
                    429 => 'rate_limited',
                    default => 'provider_failure',
                },
            ], $error->getCode() === 429 ? 429 : 422);
        }
    }
}
