<?php

namespace App\Modules\Ecommerce\Webhooks;

use App\Http\Controllers\Controller;
use App\Modules\Ecommerce\Jobs\ProcessEcommerceWebhookJob;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Models\EcommerceWebhookLog;
use App\Modules\Ecommerce\Services\Zid\ZidWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ZidWebhookController extends Controller
{
    public function __construct(protected ZidWebhookService $webhooks) {}

    public function handle(Request $request): JsonResponse
    {
        $rawBody = $request->getContent();
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            $payload = $request->all();
        }

        $eventName = (string) ($payload['event'] ?? $request->header('X-Zid-Event') ?? 'unknown');
        $storeId = (string) ($payload['store_id'] ?? $payload['data']['store_id'] ?? $request->header('Store-Id') ?? '');
        $externalEventId = (string) ($request->header('X-Zid-Event-Id')
            ?? $payload['event_id']
            ?? hash('sha256', 'zid|' . $eventName . '|' . $storeId . '|' . $rawBody));

        $integration = $storeId !== ''
            ? EcommerceIntegration::where('provider', 'zid')->where('store_id', $storeId)->first()
            : null;

        $authHeader = $request->header('Authorization');
        $signatureValid = $integration
            ? $this->webhooks->verifyBasicAuth($integration, $authHeader)
            : false;

        // Idempotency check
        $duplicate = EcommerceWebhookLog::where('provider', 'zid')
            ->where('external_event_id', $externalEventId)
            ->whereIn('processing_status', [EcommerceWebhookLog::STATUS_PROCESSED, EcommerceWebhookLog::STATUS_PENDING])
            ->first();

        if ($duplicate) {
            return response()->json(['success' => true, 'duplicate' => true]);
        }

        $log = EcommerceWebhookLog::create([
            'tenant_id' => $integration?->tenant_id,
            'integration_id' => $integration?->id,
            'provider' => 'zid',
            'event_name' => $eventName,
            'external_event_id' => $externalEventId,
            'payload' => $payload,
            'signature_valid' => $signatureValid,
            'processing_status' => $signatureValid ? EcommerceWebhookLog::STATUS_PENDING : EcommerceWebhookLog::STATUS_FAILED,
            'error_message' => $signatureValid ? null : 'Invalid Zid Basic Authentication credentials or unknown store.',
            'received_at' => now(),
        ]);

        if (!$signatureValid) {
            return response()->json(['success' => false, 'message' => 'Unauthorized Zid webhook.'], 401);
        }

        ProcessEcommerceWebhookJob::dispatch($log->id);

        return response()->json(['success' => true, 'queued' => true], 202);
    }
}
