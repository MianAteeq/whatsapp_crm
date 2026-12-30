<?php

namespace App\Modules\Ecommerce\Webhooks;

use App\Http\Controllers\Controller;
use App\Modules\Ecommerce\Jobs\ProcessEcommerceWebhookJob;
use App\Modules\Ecommerce\Models\EcommerceIntegration;
use App\Modules\Ecommerce\Models\EcommerceWebhookLog;
use App\Modules\Ecommerce\Services\Shopify\ShopifyWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShopifyWebhookController extends Controller
{
    public function __construct(protected ShopifyWebhookService $webhooks) {}

    public function handle(Request $request): JsonResponse
    {
        $rawBody = $request->getContent();
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            $payload = $request->all();
        }

        $topic = strtolower((string) $request->header('X-Shopify-Topic', 'unknown'));
        $shopDomain = strtolower(trim((string) $request->header('X-Shopify-Shop-Domain', '')));
        $webhookId = (string) ($request->header('X-Shopify-Webhook-Id')
            ?: hash('sha256', 'shopify|' . $topic . '|' . $shopDomain . '|' . $rawBody));

        $signatureValid = $this->webhooks->verifyHmac($rawBody, $request->headers->all());

        $integration = $shopDomain !== ''
            ? EcommerceIntegration::where('provider', 'shopify')
                ->where('store_domain', $shopDomain)
                ->first()
            : null;

        $duplicate = EcommerceWebhookLog::where('provider', 'shopify')
            ->where('external_event_id', $webhookId)
            ->whereIn('processing_status', [EcommerceWebhookLog::STATUS_PROCESSED, EcommerceWebhookLog::STATUS_PENDING])
            ->first();

        if ($duplicate) {
            return response()->json(['success' => true, 'duplicate' => true]);
        }

        $log = EcommerceWebhookLog::create([
            'tenant_id' => $integration?->tenant_id,
            'integration_id' => $integration?->id,
            'provider' => 'shopify',
            'event_name' => $topic,
            'external_event_id' => $webhookId,
            'payload' => $payload,
            'signature_valid' => $signatureValid,
            'processing_status' => $signatureValid ? EcommerceWebhookLog::STATUS_PENDING : EcommerceWebhookLog::STATUS_FAILED,
            'error_message' => $signatureValid ? null : 'Invalid X-Shopify-Hmac-SHA256 signature.',
            'received_at' => now(),
        ]);

        if (!$signatureValid) {
            return response()->json(['success' => false, 'message' => 'Invalid Shopify webhook HMAC.'], 401);
        }

        ProcessEcommerceWebhookJob::dispatch($log->id);

        return response()->json(['success' => true, 'queued' => true], 202);
    }
}
