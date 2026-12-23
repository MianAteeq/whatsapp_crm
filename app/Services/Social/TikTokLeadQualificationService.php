<?php

namespace App\Services\Social;

use App\Models\TikTokLeadSubmission;
use App\Services\OpenAiService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TikTokLeadQualificationService
{
    /**
     * Analyze a TikTok lead strictly from genuine submitted/shared data.
     * Never invents missing customer facts; falls back to deterministic scoring if no AI key is configured.
     */
    public function qualify(TikTokLeadSubmission $lead): TikTokLeadSubmission
    {
        $facts = $this->buildFactsPayload($lead);
        $analysis = $this->callAi($facts) ?? $this->deterministicScore($lead);

        $score = max(0, min(100, (int) ($analysis['score'] ?? 0)));
        $recommendedStatus = $this->normalizeStatus((string) ($analysis['recommended_status'] ?? ''));

        $updates = [
            'ai_score' => $score,
            'ai_analysis' => $analysis,
            'qualified_at' => now(),
        ];

        if ($lead->lead_status === 'new' && $recommendedStatus !== 'new') {
            $updates['lead_status'] = $recommendedStatus;
        }

        if (empty($lead->full_name) && !empty($analysis['customer_name'])) {
            $updates['full_name'] = mb_substr((string) $analysis['customer_name'], 0, 255);
        }

        $lead->update($updates);

        if ($lead->contact) {
            $lead->contact->update([
                'lead_quality_score' => $score,
                'lead_quality_grade' => $score >= 75 ? 'A' : ($score >= 50 ? 'B' : 'C'),
            ]);
        }

        return $lead->fresh();
    }

    private function buildFactsPayload(TikTokLeadSubmission $lead): array
    {
        return array_filter([
            'lead_source' => $lead->lead_source,
            'source_type' => $lead->source_type,
            'form_name' => $lead->form_name,
            'full_name' => $lead->full_name,
            'has_email' => !empty($lead->email),
            'has_phone' => !empty($lead->phone),
            'country' => $lead->country,
            'state' => $lead->state,
            'city' => $lead->city,
            'message' => $lead->message,
            'custom_fields' => $lead->custom_fields,
            'campaign_name' => $lead->campaign_name,
        ], fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    private function callAi(array $facts): ?array
    {
        $apiKey = OpenAiService::resolveApiKey();
        if (empty($apiKey)) {
            return null;
        }

        $endpoint = rtrim((string) config('services.deepseek.base_url', 'https://api.deepseek.com'), '/') . '/chat/completions';
        $model = (string) config('services.deepseek.model', 'deepseek-chat');

        $system = <<<'PROMPT'
You are a CRM Lead Qualification Analyst for ThrobTech.
Analyze ONLY the provided genuine TikTok lead facts.
CRITICAL: Never invent or guess missing customer details (if budget, service, or location is not explicitly stated, return null).
Return ONLY valid JSON with this exact schema:
{
  "customer_name": string|null,
  "required_service": string|null,
  "budget": string|null,
  "location": string|null,
  "purchase_intent": "high"|"medium"|"low"|"unknown",
  "urgency": "immediate"|"soon"|"exploratory"|"unknown",
  "customer_questions": string[],
  "recommended_status": "new"|"interested"|"qualified",
  "score": integer (0-100),
  "summary": string
}
PROMPT;

        try {
            $response = Http::withToken($apiKey)
                ->acceptJson()
                ->timeout(15)
                ->post($endpoint, [
                    'model' => $model,
                    'temperature' => 0.1,
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [
                        ['role' => 'system', 'content' => $system],
                        ['role' => 'user', 'content' => json_encode($facts, JSON_UNESCAPED_UNICODE)],
                    ],
                ]);

            if (!$response->successful()) {
                return null;
            }

            $content = (string) ($response->json('choices.0.message.content') ?? '');
            $decoded = json_decode($content, true);
            return is_array($decoded) ? $decoded : null;
        } catch (\Throwable $e) {
            Log::warning('[TikTokLeadQualification] AI call failed, using deterministic fallback', [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    private function deterministicScore(TikTokLeadSubmission $lead): array
    {
        $score = 20;
        if (!empty($lead->phone)) {
            $score += 25;
        }
        if (!empty($lead->email)) {
            $score += 20;
        }
        if (!empty($lead->custom_fields)) {
            $score += 15;
        }
        if (!empty($lead->message) && mb_strlen(trim((string) $lead->message)) >= 12) {
            $score += 15;
        }
        if ($lead->source_type === 'instant_form' || $lead->source_type === 'messaging_ad') {
            $score += 10;
        }
        $score = min(100, $score);

        $locationParts = array_filter([$lead->city, $lead->state, $lead->country]);

        return [
            'customer_name' => $lead->full_name,
            'required_service' => $lead->custom_fields['service'] ?? $lead->custom_fields['interested_in'] ?? null,
            'budget' => $lead->custom_fields['budget'] ?? null,
            'location' => !empty($locationParts) ? implode(', ', $locationParts) : null,
            'purchase_intent' => $score >= 70 ? 'high' : ($score >= 45 ? 'medium' : 'low'),
            'urgency' => $lead->source_type === 'instant_form' ? 'soon' : 'unknown',
            'customer_questions' => !empty($lead->message) ? [mb_substr(trim((string) $lead->message), 0, 240)] : [],
            'recommended_status' => $score >= 70 ? 'qualified' : ($score >= 45 ? 'interested' : 'new'),
            'score' => $score,
            'summary' => sprintf(
                '%s captured (%s%s).',
                $lead->lead_source,
                !empty($lead->phone) ? 'phone provided' : 'no phone',
                !empty($lead->email) ? ', email provided' : ''
            ),
        ];
    }

    private function normalizeStatus(string $status): string
    {
        $s = strtolower(trim($status));
        return in_array($s, ['new', 'contacted', 'interested', 'qualified', 'follow_up', 'converted', 'lost'], true)
            ? $s
            : 'new';
    }
}
