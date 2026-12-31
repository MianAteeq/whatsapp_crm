<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use App\Models\WhatsappSetting;

class WhatsAppService
{

    public function sendText($tenantId, $to, $message)
    {

        $setting = WhatsappSetting::where(
            'tenant_id',
            $tenantId
        )->first();


        if (!$setting) {

            throw new \Exception('WhatsApp not connected');

        }


        return Http::withToken($setting->access_token)
            ->post(
                "https://graph.facebook.com/v19.0/{$setting->phone_number_id}/messages",
                [
                    'messaging_product' => 'whatsapp',
                    'to' => $to,
                    'type' => 'text',
                    'text' => [
                        'body' => $message
                    ]
                ]
            )
            ->json();
    }

    public function sendInteractiveList(int $tenantId, string $to, array $payload): array
    {
        $setting = WhatsappSetting::where('tenant_id', $tenantId)->first();
        if (!$setting || empty($setting->access_token) || empty($setting->phone_number_id)) {
            throw new \Exception('WhatsApp not connected');
        }

        $interactive = [
            'type' => 'list',
            'body' => ['text' => mb_substr((string) ($payload['body_text'] ?? ''), 0, 1024)],
            'action' => [
                'button' => mb_substr((string) ($payload['button_label'] ?? 'Select Option'), 0, 20),
                'sections' => $payload['sections'] ?? [],
            ],
        ];

        if (!empty($payload['header_text'])) {
            $interactive['header'] = [
                'type' => 'text',
                'text' => mb_substr((string) $payload['header_text'], 0, 60),
            ];
        }

        if (!empty($payload['footer_text'])) {
            $interactive['footer'] = [
                'text' => mb_substr((string) $payload['footer_text'], 0, 60),
            ];
        }

        $graphVersion = config('services.facebook.graph_version', 'v19.0');

        return Http::withToken($setting->access_token)
            ->post("https://graph.facebook.com/{$graphVersion}/{$setting->phone_number_id}/messages", [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $to,
                'type' => 'interactive',
                'interactive' => $interactive,
            ])
            ->json();
    }

    public function sendReplyButtons(int $tenantId, string $to, array $payload): array
    {
        $setting = WhatsappSetting::where('tenant_id', $tenantId)->first();
        if (!$setting || empty($setting->access_token) || empty($setting->phone_number_id)) {
            throw new \Exception('WhatsApp not connected');
        }

        $buttons = [];
        foreach (array_slice($payload['buttons'] ?? [], 0, 3) as $btn) {
            $buttons[] = [
                'type' => 'reply',
                'reply' => [
                    'id' => mb_substr((string) ($btn['id'] ?? ''), 0, 256),
                    'title' => mb_substr((string) ($btn['title'] ?? ''), 0, 20),
                ],
            ];
        }

        $interactive = [
            'type' => 'button',
            'body' => ['text' => mb_substr((string) ($payload['body_text'] ?? ''), 0, 1024)],
            'action' => [
                'buttons' => $buttons,
            ],
        ];

        if (!empty($payload['header_text'])) {
            $interactive['header'] = [
                'type' => 'text',
                'text' => mb_substr((string) $payload['header_text'], 0, 60),
            ];
        }

        if (!empty($payload['footer_text'])) {
            $interactive['footer'] = [
                'text' => mb_substr((string) $payload['footer_text'], 0, 60),
            ];
        }

        $graphVersion = config('services.facebook.graph_version', 'v19.0');

        return Http::withToken($setting->access_token)
            ->post("https://graph.facebook.com/{$graphVersion}/{$setting->phone_number_id}/messages", [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $to,
                'type' => 'interactive',
                'interactive' => $interactive,
            ])
            ->json();
    }

}