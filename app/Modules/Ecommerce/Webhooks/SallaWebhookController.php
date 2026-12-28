<?php

namespace App\Modules\Ecommerce\Webhooks;

use App\Http\Controllers\Controller;
use App\Modules\Ecommerce\Jobs\ProcessEcommerceWebhookJob;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Models\EcommerceWebhookLog;
use App\Modules\Ecommerce\Services\EcommerceProviderManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SallaWebhookController extends Controller
{
    public function __construct(
        protected EcommerceProviderManager $providers
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $rawBody = $request->getContent();
        $signatureValid = $this->providers->driver('salla')->verifyWebhook($rawBody, $request->headers->all());

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            $payload = $request->all();
        }

        $eventName = (string) ($payload['event'] ?? 'unknown');
        $merchantId = (string) ($payload['merchant'] ?? $payload['store_id'] ?? '');
        $externalEventId = (string) ($request->header('X-Salla-Event-Id')
            ?? $payload['event_id']
            ?? hash('sha256', $eventName . '|' . $merchantId . '|' . $rawBody));

        // Idempotency check: skip duplicate already-processed events
        $duplicate = EcommerceWebhookLog::where('provider', 'salla')
            ->where('external_event_id', $externalEventId)
            ->whereIn('processing_status', [EcommerceWebhookLog::STATUS_PROCESSED, EcommerceWebhookLog::STATUS_PENDING])
            ->first();

        if ($duplicate) {
            return response()->json(['success' => true, 'duplicate' => true]);
        }

        $integration = $merchantId !== ''
            ? EcommerceIntegration::where('provider', 'salla')->where('store_id', $merchantId)->first()
            : null;

        $log = EcommerceWebhookLog::create([
            'tenant_id' => $integration?->tenant_id,
            'integration_id' => $integration?->id,
            'provider' => 'salla',
            'event_name' => $eventName,
            'external_event_id' => $externalEventId,
            'payload' => $payload,
            'signature_valid' => $signatureValid,
            'processing_status' => $signatureValid ? EcommerceWebhookLog::STATUS_PENDING : EcommerceWebhookLog::STATUS_FAILED,
            'error_message' => $signatureValid ? null : 'Invalid X-Salla-Signature.',
            'received_at' => now(),
        ]);

        if (!$signatureValid) {
            return response()->json(['success' => false, 'message' => 'Invalid webhook signature.'], 401);
        }

        ProcessEcommerceWebhookJob::dispatch($log->id);

        return response()->json(['success' => true, 'queued' => true]);
    }
}
