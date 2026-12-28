<?php

namespace App\Modules\Ecommerce\Jobs;

use App\Models\WhatsappMessageLog;
use App\Models\WhatsappSetting;
use App\Models\WhatsappTemplate;
use App\Modules\Ecommerce\Models\EcommerceAbandonedCart;
use App\Modules\Ecommerce\Services\EcommerceProviderManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;

class AbandonedCartRecoveryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public function __construct(public int $cartId) {}

    public function handle(EcommerceProviderManager $providers): void
    {
        $cart = EcommerceAbandonedCart::with(['integration', 'customer.contact.communicationPreference'])
            ->find($this->cartId);

        if (!$cart || !$cart->integration) {
            return;
        }

        // 1. Verify not already recovered and not already messaged
        if ($cart->cart_status !== EcommerceAbandonedCart::STATUS_ABANDONED || $cart->recovery_message_sent_at !== null) {
            return;
        }

        $integration = $cart->integration;
        $settings = $integration->settings ?? [];
        if (empty($settings['abandoned_cart_auto_recovery']) || empty($settings['abandoned_cart_template_id'])) {
            return;
        }

        // 2. Check customer phone & WhatsApp opt-in
        $contact = $cart->customer?->contact;
        if ($contact?->communicationPreference && !$contact->communicationPreference->whatsapp_allowed) {
            $cart->update(['recovery_message_status' => 'opted_out']);
            return;
        }

        $phone = $contact?->phone ?: $cart->customer_phone;
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if (strlen($digits) < 7) {
            $cart->update(['recovery_message_status' => 'missing_phone']);
            return;
        }

        // 3. Re-check cart status with Salla before sending
        try {
            $driver = $providers->driver($integration->provider);
            $fresh = $driver->getAbandonedCarts($integration, ['id' => $cart->external_cart_id]);
            $rows = $fresh['data'] ?? [];
            foreach ($rows as $raw) {
                if ((string) ($raw['id'] ?? '') === $cart->external_cart_id && !empty($raw['recovered_at'])) {
                    $cart->update([
                        'cart_status' => EcommerceAbandonedCart::STATUS_RECOVERED,
                        'recovered_at' => $raw['recovered_at'],
                        'recovery_message_status' => 'skipped_recovered',
                    ]);
                    return;
                }
            }
        } catch (\Throwable) {
            // Proceed with local state if live re-check is unavailable
        }

        $waSetting = WhatsappSetting::where('tenant_id', $cart->tenant_id)->first();
        $template = WhatsappTemplate::where('tenant_id', $cart->tenant_id)->find((int) $settings['abandoned_cart_template_id']);
        if (!$waSetting || empty($waSetting->access_token) || empty($waSetting->phone_number_id) || !$template) {
            $cart->update(['recovery_message_status' => 'whatsapp_not_configured']);
            return;
        }

        $components = [];
        if (!empty($cart->recovery_url)) {
            $components[] = [
                'type' => 'body',
                'parameters' => [
                    ['type' => 'text', 'text' => (string) ($cart->customer?->name ?: 'Customer')],
                    ['type' => 'text', 'text' => number_format((float) $cart->cart_total, 2) . ' ' . $cart->currency],
                    ['type' => 'text', 'text' => (string) $cart->recovery_url],
                ],
            ];
        }

        $response = Http::withToken($waSetting->access_token)
            ->post("https://graph.facebook.com/v19.0/{$waSetting->phone_number_id}/messages", [
                'messaging_product' => 'whatsapp',
                'to' => $digits,
                'type' => 'template',
                'template' => [
                    'name' => $template->name,
                    'language' => ['code' => $template->language ?? 'ar'],
                    'components' => $components,
                ],
            ])
            ->json();

        $isSuccess = !empty($response['messages']);
        $cart->update([
            'recovery_message_sent_at' => now(),
            'recovery_message_status' => $isSuccess ? 'sent' : 'failed',
        ]);

        WhatsappMessageLog::create([
            'tenant_id' => $cart->tenant_id,
            'campaign_id' => null,
            'contact_id' => $contact?->id,
            'message_id' => $response['messages'][0]['id'] ?? null,
            'template_name' => $template->name,
            'recipient' => $digits,
            'status' => $isSuccess ? 'sent' : 'failed',
            'sent_at' => now(),
            'error_message' => $response['error']['message'] ?? null,
            'payload' => json_encode($response),
        ]);
    }
}
