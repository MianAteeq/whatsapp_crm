<?php

namespace App\Modules\InteractiveMenus\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class InteractiveMenuAiService
{
    public function generateMenu(string $prompt, string $menuType = 'list', string $language = 'auto'): array
    {
        $apiKey = (string) config('services.deepseek.api_key');
        if ($apiKey === '') {
            throw new RuntimeException('DeepSeek API key is not configured (DEEPSEEK_API_KEY).');
        }

        $baseUrl = rtrim((string) config('services.deepseek.base_url', 'https://api.deepseek.com'), '/');
        $endpoint = str_ends_with($baseUrl, '/v1') ? "{$baseUrl}/chat/completions" : "{$baseUrl}/v1/chat/completions";
        $model = (string) config('services.deepseek.model', 'deepseek-chat');

        $langInstruction = match ($language) {
            'ar' => 'Write all customer-facing text in clear professional Arabic.',
            'en' => 'Write all customer-facing text in clear professional English.',
            default => 'Match the language of the user prompt (Arabic or English).',
        };

        $systemPrompt = <<<PROMPT
You are a WhatsApp Cloud API Interactive Menu designer for a SaaS CRM.
Generate a valid JSON object (no markdown fences, no commentary) for a WhatsApp interactive menu matching the user's request.
{$langInstruction}

Strict WhatsApp Cloud API limits:
- menu_type: "{$menuType}" (must be "list" or "buttons")
- name: string (max 100 chars)
- description: string (max 250 chars)
- welcome_message: string (max 500 chars)
- header_text: string (max 60 chars)
- body_text: string (max 1024 chars, required)
- footer_text: string (max 60 chars)
- button_label: string (max 20 chars, used for list)
- trigger_keywords: array of 2-5 short lowercase trigger words
- If menu_type == "list":
  - sections: array of 1-3 sections, total rows across all sections MUST NOT exceed 10.
  - each section: { "title": max 24 chars, "options": [...] }
  - each option: { "option_id": snake_case unique id max 50 chars, "title": max 24 chars, "description": max 72 chars, "action_type": one of ["send_text","open_submenu","transfer_to_human","assign_agent","add_customer_tag","create_lead","trigger_workflow","end_conversation"], "action_configuration": { "message": "..." } }
- If menu_type == "buttons":
  - buttons: array of 1-3 buttons max.
  - each button: { "option_id": snake_case unique id max 50 chars, "title": max 20 chars, "action_type": "send_text"|"transfer_to_human"|"end_conversation", "action_configuration": { "message": "..." } }
PROMPT;

        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->asJson()
            ->timeout(45)
            ->post($endpoint, [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $prompt],
                ],
                'temperature' => 0.4,
                'response_format' => ['type' => 'json_object'],
            ]);

        if (!$response->successful()) {
            $err = $response->json('error.message') ?? $response->body() ?: "HTTP {$response->status()}";
            throw new RuntimeException("DeepSeek AI generation failed: {$err}");
        }

        $content = (string) ($response->json('choices.0.message.content') ?? '');
        $content = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($content));
        $decoded = json_decode((string) $content, true);

        if (!is_array($decoded)) {
            throw new RuntimeException('DeepSeek returned invalid JSON for menu generation.');
        }

        return $this->sanitizeGeneratedMenu($decoded, $menuType);
    }

    protected function sanitizeGeneratedMenu(array $raw, string $requestedType): array
    {
        $type = in_array($raw['menu_type'] ?? '', ['list', 'buttons'], true)
            ? $raw['menu_type']
            : $requestedType;

        $usedIds = [];
        $uniqueId = function (?string $candidate, int $idx) use (&$usedIds): string {
            $base = Str::slug((string) $candidate, '_');
            $base = $base !== '' ? mb_substr($base, 0, 48) : "opt_{$idx}";
            $id = $base;
            $n = 1;
            while (in_array($id, $usedIds, true)) {
                $id = mb_substr($base, 0, 42) . '_' . (++$n);
            }
            $usedIds[] = $id;
            return $id;
        };

        $sections = [];
        $buttons = [];

        if ($type === 'buttons') {
            $idx = 0;
            foreach (array_slice($raw['buttons'] ?? [], 0, 3) as $btn) {
                $idx++;
                $buttons[] = [
                    'option_id' => $uniqueId($btn['option_id'] ?? null, $idx),
                    'title' => mb_substr((string) ($btn['title'] ?? "Option {$idx}"), 0, 20),
                    'action_type' => (string) ($btn['action_type'] ?? 'send_text'),
                    'action_configuration' => is_array($btn['action_configuration'] ?? null)
                        ? $btn['action_configuration']
                        : ['message' => (string) ($btn['title'] ?? 'Thank you!')],
                ];
            }
        } else {
            $totalRows = 0;
            foreach (array_slice($raw['sections'] ?? [], 0, 10) as $sIdx => $sec) {
                $rows = [];
                foreach ($sec['options'] ?? [] as $opt) {
                    if ($totalRows >= 10) {
                        break;
                    }
                    $totalRows++;
                    $rows[] = [
                        'option_id' => $uniqueId($opt['option_id'] ?? null, $totalRows),
                        'title' => mb_substr((string) ($opt['title'] ?? "Option {$totalRows}"), 0, 24),
                        'description' => !empty($opt['description']) ? mb_substr((string) $opt['description'], 0, 72) : '',
                        'action_type' => (string) ($opt['action_type'] ?? 'send_text'),
                        'action_configuration' => is_array($opt['action_configuration'] ?? null)
                            ? $opt['action_configuration']
                            : ['message' => (string) ($opt['title'] ?? 'Thank you!')],
                    ];
                }
                if (!empty($rows)) {
                    $sections[] = [
                        'title' => mb_substr((string) ($sec['title'] ?? 'Options ' . ($sIdx + 1)), 0, 24),
                        'options' => $rows,
                    ];
                }
            }
        }

        return [
            'name' => mb_substr((string) ($raw['name'] ?? 'AI Generated Menu'), 0, 160),
            'description' => (string) ($raw['description'] ?? ''),
            'menu_type' => $type,
            'welcome_message' => mb_substr((string) ($raw['welcome_message'] ?? ''), 0, 1024),
            'header_text' => mb_substr((string) ($raw['header_text'] ?? ''), 0, 60),
            'body_text' => mb_substr((string) ($raw['body_text'] ?? 'How can we help you today?'), 0, 1024),
            'footer_text' => mb_substr((string) ($raw['footer_text'] ?? ''), 0, 60),
            'button_label' => mb_substr((string) ($raw['button_label'] ?? 'View Options'), 0, 20),
            'trigger_keywords' => array_values(array_slice(array_filter(array_map('strval', $raw['trigger_keywords'] ?? ['menu'])), 0, 8)),
            'sections' => $sections,
            'buttons' => $buttons,
        ];
    }
}
