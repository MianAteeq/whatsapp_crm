<?php

namespace App\Services\Social;

use App\Models\Contact;
use App\Models\Tag;
use App\Models\TikTokBusinessConnection;
use App\Models\TikTokLeadForm;
use App\Models\TikTokLeadSubmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TikTokLeadGenService
{
    private const BUSINESS_API = 'https://business-api.tiktok.com/open_api/v1.3';

    public function __construct(private TikTokBusinessOAuth $oauth) {}

    public function syncForms(int $tenantId, int $connectionId, ?string $advertiserId = null): array
    {
        $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'advertiser')
            ->findOrFail($connectionId);

        if (!$connection->access_token) {
            throw new RuntimeException('Advertiser must be authorized before syncing Instant Forms.', 401);
        }

        $advertisers = $advertiserId
            ? [$advertiserId]
            : (array) ($connection->advertiser_ids ?? []);

        if (empty($advertisers)) {
            $verified = $this->oauth->verifyAdvertiser($connection);
            $advertisers = (array) ($verified['advertiser_ids'] ?? []);
            if (empty($advertisers)) {
                throw new RuntimeException($verified['message'] ?? 'No authorized TikTok Advertiser accounts found.', 422);
            }
        }

        $synced = 0;
        foreach ($advertisers as $advId) {
            $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(12)
                ->withHeaders(['Access-Token' => $connection->access_token])
                ->get(self::BUSINESS_API . '/page/get/', [
                    'advertiser_id' => $advId,
                    'page_size' => 50,
                ]);

            if (!$response->successful() || $response->json('code') !== 0) {
                throw new RuntimeException($response->json('message') ?: 'Failed to retrieve TikTok Instant Forms.', $response->status() ?: 422);
            }

            $list = (array) ($response->json('data.list') ?? []);
            foreach ($list as $form) {
                $pageId = (string) ($form['page_id'] ?? $form['id'] ?? '');
                if ($pageId === '') {
                    continue;
                }
                TikTokLeadForm::updateOrCreate(
                    ['tenant_id' => $tenantId, 'advertiser_id' => (string) $advId, 'page_id' => $pageId],
                    [
                        'tiktok_business_connection_id' => $connection->id,
                        'name' => (string) ($form['title'] ?? $form['name'] ?? ('Form ' . $pageId)),
                        'status' => strtolower((string) ($form['status'] ?? 'active')),
                        'fields' => $form['elements'] ?? $form['fields'] ?? null,
                        'last_synced_at' => now(),
                    ]
                );
                $synced++;
            }
        }

        return ['synced' => $synced];
    }

    public function syncLeads(int $tenantId, int $formId): array
    {
        $form = TikTokLeadForm::where('tenant_id', $tenantId)->findOrFail($formId);
        $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)->findOrFail($form->tiktok_business_connection_id);

        if (!$connection->access_token) {
            throw new RuntimeException('Advertiser token missing. Re-authorize your TikTok Advertiser account.', 401);
        }

        $endpoint = config('services.tiktok_business.sandbox')
            ? self::BUSINESS_API . '/page/lead/mock/get/'
            : self::BUSINESS_API . '/page/lead/get/';

        $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(12)
            ->withHeaders(['Access-Token' => $connection->access_token])
            ->get($endpoint, [
                'advertiser_id' => $form->advertiser_id,
                'page_id' => $form->page_id,
            ]);

        if (!$response->successful() || $response->json('code') !== 0) {
            throw new RuntimeException($response->json('message') ?: 'Failed to retrieve TikTok leads.', $response->status() ?: 422);
        }

        $leads = (array) ($response->json('data.list') ?? $response->json('data.leads') ?? []);
        $created = 0;
        $duplicates = 0;

        foreach ($leads as $lead) {
            $result = $this->ingestLead($tenantId, $form, $lead, (bool) config('services.tiktok_business.sandbox'));
            if ($result['duplicate']) {
                $duplicates++;
            } else {
                $created++;
            }
        }

        return ['created' => $created, 'duplicates' => $duplicates, 'total' => count($leads)];
    }

    public function createTestLead(int $tenantId, int $formId, array $leadData = []): array
    {
        $form = TikTokLeadForm::where('tenant_id', $tenantId)->findOrFail($formId);
        $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)->findOrFail($form->tiktok_business_connection_id);

        if (!$connection->access_token) {
            throw new RuntimeException('Advertiser token missing. Re-authorize your TikTok Advertiser account.', 401);
        }

        $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(12)
            ->withHeaders(['Access-Token' => $connection->access_token])
            ->post(self::BUSINESS_API . '/page/lead/mock/create/', [
                'advertiser_id' => $form->advertiser_id,
                'page_id' => $form->page_id,
                'lead_data' => $leadData,
            ]);

        if (!$response->successful() || $response->json('code') !== 0) {
            throw new RuntimeException($response->json('message') ?: 'TikTok rejected test lead creation.', $response->status() ?: 422);
        }

        $lead = (array) ($response->json('data') ?? []);
        if (!empty($lead['lead_id'])) {
            $ingested = $this->ingestLead($tenantId, $form, $lead, true);
            return ['created' => true, 'submission' => $ingested['submission'], 'contact_id' => $ingested['contact_id']];
        }

        return ['created' => true, 'data' => $lead];
    }

    public function handleWebhook(array $payload, ?string $signature, string $rawBody): array
    {
        $secret = config('services.tiktok_business.webhook_secret');
        if (filled($secret)) {
            $expected = hash_hmac('sha256', $rawBody, (string) $secret);
            if (!$signature || !hash_equals($expected, $signature)) {
                throw new RuntimeException('Invalid TikTok Lead webhook signature.', 401);
            }
        }

        $entry = is_array($payload['entry'] ?? null) ? $payload['entry'] : $payload;
        $advertiserId = (string) ($entry['advertiser_id'] ?? '');
        $pageId = (string) ($entry['page_id'] ?? '');
        $leadId = (string) ($entry['lead_id'] ?? '');

        if ($advertiserId === '' || $leadId === '') {
            return ['ignored' => true, 'reason' => 'missing_lead_identifiers'];
        }

        $form = TikTokLeadForm::where('advertiser_id', $advertiserId)
            ->when($pageId !== '', fn ($q) => $q->where('page_id', $pageId))
            ->first();

        $tenantId = $form?->tenant_id;
        if (!$tenantId) {
            $conn = TikTokBusinessConnection::where('connection_type', 'advertiser')
                ->whereJsonContains('advertiser_ids', $advertiserId)
                ->first();
            $tenantId = $conn?->tenant_id;
        }

        if (!$tenantId) {
            return ['ignored' => true, 'reason' => 'unknown_advertiser'];
        }

        $ingested = $this->ingestLead($tenantId, $form, $entry, (bool) ($entry['is_test'] ?? false), $advertiserId, $pageId);

        return ['processed' => true, 'duplicate' => $ingested['duplicate'], 'submission_id' => $ingested['submission']->id];
    }

    private function ingestLead(int $tenantId, ?TikTokLeadForm $form, array $lead, bool $isTest, ?string $advertiserId = null, ?string $pageId = null): array
    {
        $leadId = (string) ($lead['lead_id'] ?? $lead['id'] ?? '');
        if ($leadId === '') {
            throw new RuntimeException('Lead payload missing lead_id.', 422);
        }

        $existing = TikTokLeadSubmission::where('tenant_id', $tenantId)->where('lead_id', $leadId)->first();
        if ($existing) {
            return ['duplicate' => true, 'submission' => $existing, 'contact_id' => $existing->contact_id];
        }

        return DB::transaction(function () use ($tenantId, $form, $lead, $leadId, $isTest, $advertiserId, $pageId) {
            $fields = $this->extractFields($lead);
            $phone = $fields['phone_number'] ?? $fields['phone'] ?? null;
            $email = $fields['email'] ?? null;
            $name = $fields['full_name'] ?? $fields['name'] ?? trim(($fields['first_name'] ?? '') . ' ' . ($fields['last_name'] ?? '')) ?: 'TikTok Lead';

            $contact = null;
            if ($phone || $email) {
                $contact = Contact::where('tenant_id', $tenantId)
                    ->where(function ($q) use ($phone, $email) {
                        if ($phone) $q->orWhere('phone', $phone);
                        if ($email) $q->orWhere('email', $email);
                    })->first();
            }

            if (!$contact) {
                $contact = Contact::create([
                    'tenant_id' => $tenantId,
                    'name' => mb_substr((string) $name, 0, 255),
                    'phone' => (string) ($phone ?? ''),
                    'email' => $email,
                    'notes' => 'Source: TikTok Lead Generation',
                ]);
            }

            $tag = Tag::firstOrCreate(['tenant_id' => $tenantId, 'name' => 'TikTok Lead']);
            $contact->tags()->syncWithoutDetaching([$tag->id]);

            $submission = TikTokLeadSubmission::create([
                'tenant_id' => $tenantId,
                'tiktok_lead_form_id' => $form?->id,
                'advertiser_id' => $form?->advertiser_id ?? ($advertiserId ?: ''),
                'page_id' => $form?->page_id ?? ($pageId ?: ''),
                'lead_id' => $leadId,
                'contact_id' => $contact->id,
                'is_test' => $isTest,
                'payload' => $lead,
                'status' => 'processed',
                'processed_at' => now(),
            ]);

            return ['duplicate' => false, 'submission' => $submission, 'contact_id' => $contact->id];
        });
    }

    private function extractFields(array $lead): array
    {
        $map = [];
        foreach ((array) ($lead['field_data'] ?? $lead['lead_data'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $key = strtolower((string) ($item['field_name'] ?? $item['name'] ?? ''));
            $val = $item['field_value'] ?? ($item['values'][0] ?? null);
            if ($key !== '' && $val !== null) {
                $map[$key] = (string) $val;
            }
        }
        return $map;
    }
}
