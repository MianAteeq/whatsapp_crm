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
        $leadsSynced = 0;
        foreach ($advertisers as $advId) {
            $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(12)
                ->withHeaders(['Access-Token' => $connection->access_token])
                ->get(self::BUSINESS_API . '/page/get/', [
                    'advertiser_id' => $advId,
                    'page_size' => 50,
                ]);

            if ($response->successful() && $response->json('code') === 0) {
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
                continue;
            }

            // /page/get/ requires Instant Page scope; try discovering page_ids from existing lead tasks (Lead Management scope)
            $tasksRes = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(12)
                ->withHeaders(['Access-Token' => $connection->access_token])
                ->get(self::BUSINESS_API . '/page/lead/task/', [
                    'advertiser_id' => $advId,
                ]);

            if ($tasksRes->successful() && $tasksRes->json('code') === 0) {
                $taskList = (array) ($tasksRes->json('data.list') ?? $tasksRes->json('data') ?? []);
                foreach ($taskList as $task) {
                    $pageId = (string) ($task['page_id'] ?? '');
                    if ($pageId === '') {
                        continue;
                    }
                    TikTokLeadForm::firstOrCreate(
                        ['tenant_id' => $tenantId, 'advertiser_id' => (string) $advId, 'page_id' => $pageId],
                        [
                            'tiktok_business_connection_id' => $connection->id,
                            'name' => (string) ($task['page_name'] ?? ('Instant Form ' . $pageId)),
                            'status' => 'active',
                            'last_synced_at' => now(),
                        ]
                    );
                }
            }

            // Fall back to syncing any already-known forms via /lead/get/
            $knownForms = TikTokLeadForm::where('tenant_id', $tenantId)
                ->where('advertiser_id', (string) $advId)
                ->get();

            if ($knownForms->isEmpty()) {
                throw new RuntimeException(
                    'TikTok could not list Instant Forms automatically because your Advertiser connection does not include Instant Page permission. Enable Instant Page permission in your TikTok Developer Portal and click Reconnect Advertiser.',
                    422
                );
            }

            foreach ($knownForms as $form) {
                $leadsRes = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(15)
                    ->withHeaders(['Access-Token' => $connection->access_token])
                    ->get(self::BUSINESS_API . '/lead/get/', [
                        'advertiser_id' => $advId,
                        'lead_source' => 'INSTANT_FORM',
                        'page_id' => $form->page_id,
                        'page' => 1,
                        'page_size' => 50,
                    ]);

                if ($leadsRes->successful() && $leadsRes->json('code') === 0) {
                    $form->update(['last_synced_at' => now()]);
                    $synced++;
                    $leadRows = (array) ($leadsRes->json('data.list') ?? $leadsRes->json('data.leads') ?? []);
                    foreach ($leadRows as $lead) {
                        if (!empty($lead['lead_id']) || !empty($lead['id'])) {
                            $this->ingestLead($tenantId, $form, (array) $lead, false, (string) $advId, $form->page_id);
                            $leadsSynced++;
                        }
                    }
                }
            }
        }

        return ['synced' => $synced, 'leads_synced' => $leadsSynced];
    }

    public function registerFormByPageId(int $tenantId, int $connectionId, string $pageId, ?string $name = null): TikTokLeadForm
    {
        $connection = $this->resolveAdvertiserConnection($tenantId, $connectionId);
        $advertisers = (array) ($connection->advertiser_ids ?? []);
        if (empty($advertisers)) {
            $verified = $this->oauth->verifyAdvertiser($connection);
            $advertisers = (array) ($verified['advertiser_ids'] ?? []);
        }
        $advId = (string) ($advertisers[0] ?? '');
        if ($advId === '') {
            throw new RuntimeException('No authorized TikTok Advertiser account found.', 422);
        }

        $fieldsData = null;
        try {
            $fieldsData = $this->getLeadFields($tenantId, $connectionId, $advId, $pageId);
        } catch (RuntimeException) {
            // Allow registering the form even if /page/field/get/ returns empty
        }

        return TikTokLeadForm::updateOrCreate(
            ['tenant_id' => $tenantId, 'advertiser_id' => $advId, 'page_id' => trim($pageId)],
            [
                'tiktok_business_connection_id' => $connection->id,
                'name' => $name && trim($name) !== '' ? trim($name) : ('Instant Form ' . trim($pageId)),
                'status' => 'active',
                'fields' => $fieldsData,
                'last_synced_at' => now(),
            ]
        );
    }

    public function syncLeads(int $tenantId, int $formId): array
    {
        $form = TikTokLeadForm::where('tenant_id', $tenantId)->findOrFail($formId);
        $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)->findOrFail($form->tiktok_business_connection_id);

        if (!$connection->access_token) {
            throw new RuntimeException('Advertiser token missing. Re-authorize your TikTok Advertiser account.', 401);
        }

        $isSandbox = (bool) config('services.tiktok_business.sandbox');
        $endpoint = $isSandbox
            ? self::BUSINESS_API . '/page/lead/mock/get/'
            : self::BUSINESS_API . '/lead/get/';

        $query = [
            'advertiser_id' => $form->advertiser_id,
            'page_id' => $form->page_id,
        ];
        if (!$isSandbox) {
            $query['lead_source'] = 'INSTANT_FORM';
            $query['page'] = 1;
            $query['page_size'] = 100;
        }

        $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(12)
            ->withHeaders(['Access-Token' => $connection->access_token])
            ->get($endpoint, $query);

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

    public function getLeadFields(int $tenantId, int $connectionId, string $advertiserId, ?string $pageId = null): array
    {
        $connection = $this->resolveAdvertiserConnection($tenantId, $connectionId);
        $endpoint = $pageId ? '/page/field/get/' : '/lead/field/get/';
        $query = ['advertiser_id' => $advertiserId];
        if ($pageId) {
            $query['page_id'] = $pageId;
        }

        $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(15)
            ->withHeaders(['Access-Token' => $connection->access_token])
            ->get(self::BUSINESS_API . $endpoint, $query);

        if (!$response->successful() || $response->json('code') !== 0) {
            throw new RuntimeException($response->json('message') ?: 'Failed to retrieve TikTok lead fields.', $response->status() ?: 422);
        }

        return (array) ($response->json('data') ?? []);
    }

    public function getDirectLeads(int $tenantId, int $connectionId, string $advertiserId, ?string $pageId = null, int $page = 1, int $pageSize = 50): array
    {
        $connection = $this->resolveAdvertiserConnection($tenantId, $connectionId);
        $query = [
            'advertiser_id' => $advertiserId,
            'lead_source' => 'INSTANT_FORM',
            'page' => max(1, $page),
            'page_size' => max(1, min(100, $pageSize)),
        ];
        if ($pageId) {
            $query['page_id'] = $pageId;
        }

        $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(15)
            ->withHeaders(['Access-Token' => $connection->access_token])
            ->get(self::BUSINESS_API . '/lead/get/', $query);

        if (!$response->successful() || $response->json('code') !== 0) {
            throw new RuntimeException($response->json('message') ?: 'Failed to retrieve TikTok leads.', $response->status() ?: 422);
        }

        return (array) ($response->json('data') ?? []);
    }

    public function listLeadTasks(int $tenantId, int $connectionId, string $advertiserId, ?string $pageId = null): array
    {
        $connection = $this->resolveAdvertiserConnection($tenantId, $connectionId);
        $query = ['advertiser_id' => $advertiserId];
        if ($pageId) {
            $query['page_id'] = $pageId;
        }

        $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(15)
            ->withHeaders(['Access-Token' => $connection->access_token])
            ->get(self::BUSINESS_API . '/page/lead/task/', $query);

        if (!$response->successful() || $response->json('code') !== 0) {
            throw new RuntimeException($response->json('message') ?: 'Failed to list lead download tasks.', $response->status() ?: 422);
        }

        return (array) ($response->json('data.list') ?? $response->json('data') ?? []);
    }

    public function createLeadTask(int $tenantId, int $connectionId, string $advertiserId, string $pageId, array $filters = []): array
    {
        $connection = $this->resolveAdvertiserConnection($tenantId, $connectionId);

        $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(15)
            ->withHeaders(['Access-Token' => $connection->access_token])
            ->post(self::BUSINESS_API . '/page/lead/task/create/', array_filter([
                'advertiser_id' => $advertiserId,
                'page_id' => $pageId,
                'start_time' => $filters['start_time'] ?? null,
                'end_time' => $filters['end_time'] ?? null,
            ], fn ($v) => $v !== null && $v !== ''));

        if (!$response->successful() || $response->json('code') !== 0) {
            throw new RuntimeException($response->json('message') ?: 'Failed to create TikTok lead download task.', $response->status() ?: 422);
        }

        return (array) ($response->json('data') ?? []);
    }

    public function getLeadTaskStatus(int $tenantId, int $connectionId, string $advertiserId, string $taskId): array
    {
        $connection = $this->resolveAdvertiserConnection($tenantId, $connectionId);

        $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(15)
            ->withHeaders(['Access-Token' => $connection->access_token])
            ->get(self::BUSINESS_API . '/page/lead/task/get/', [
                'advertiser_id' => $advertiserId,
                'task_id' => $taskId,
            ]);

        if (!$response->successful() || $response->json('code') !== 0) {
            throw new RuntimeException($response->json('message') ?: 'Failed to check lead download task status.', $response->status() ?: 422);
        }

        return (array) ($response->json('data') ?? []);
    }

    public function downloadLeadTask(int $tenantId, int $formId, string $taskId): array
    {
        $form = TikTokLeadForm::where('tenant_id', $tenantId)->findOrFail($formId);
        $connection = $this->resolveAdvertiserConnection($tenantId, $form->tiktok_business_connection_id);

        $response = Http::withOptions(['allow_redirects' => false])->timeout(30)
            ->withHeaders(['Access-Token' => $connection->access_token])
            ->get(self::BUSINESS_API . '/page/lead/task/download/', [
                'advertiser_id' => $form->advertiser_id,
                'task_id' => $taskId,
            ]);

        if (!$response->successful()) {
            throw new RuntimeException('Failed to download TikTok lead task payload.', $response->status() ?: 422);
        }

        $leads = [];
        $json = json_decode($response->body(), true);
        if (is_array($json)) {
            if (isset($json['code']) && $json['code'] !== 0) {
                throw new RuntimeException($json['message'] ?: 'TikTok rejected lead task download.', 422);
            }
            $leads = (array) ($json['data']['list'] ?? $json['data']['leads'] ?? $json['list'] ?? []);
        } else {
            // Parse CSV rows returned by TikTok /page/lead/task/download/
            $lines = array_values(array_filter(preg_split("/\r\n|\n|\r/", trim($response->body()))));
            if (count($lines) > 1) {
                $headers = str_getcsv(array_shift($lines));
                foreach ($lines as $line) {
                    $row = str_getcsv($line);
                    if (count($row) !== count($headers)) {
                        continue;
                    }
                    $assoc = array_combine($headers, $row);
                    $fieldData = [];
                    foreach ($assoc as $k => $v) {
                        $fieldData[] = ['field_name' => $k, 'field_value' => $v];
                    }
                    $leads[] = [
                        'lead_id' => $assoc['lead_id'] ?? $assoc['id'] ?? sha1($line),
                        'advertiser_id' => $assoc['advertiser_id'] ?? $form->advertiser_id,
                        'page_id' => $assoc['page_id'] ?? $form->page_id,
                        'campaign_id' => $assoc['campaign_id'] ?? null,
                        'ad_id' => $assoc['ad_id'] ?? null,
                        'create_time' => $assoc['create_time'] ?? null,
                        'field_data' => $fieldData,
                    ];
                }
            }
        }

        $created = 0;
        $duplicates = 0;
        foreach ($leads as $lead) {
            $result = $this->ingestLead($tenantId, $form, (array) $lead, false);
            if ($result['duplicate']) {
                $duplicates++;
            } else {
                $created++;
            }
        }

        return ['created' => $created, 'duplicates' => $duplicates, 'total' => count($leads)];
    }

    private function resolveAdvertiserConnection(int $tenantId, int $connectionId): TikTokBusinessConnection
    {
        $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'advertiser')
            ->findOrFail($connectionId);

        if (!$connection->access_token) {
            throw new RuntimeException('Advertiser token missing. Re-authorize your TikTok Advertiser account.', 401);
        }

        return $connection;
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
                    'notes' => 'Source: TikTok Lead Ads',
                ]);
            }

            $tag = Tag::firstOrCreate(['tenant_id' => $tenantId, 'name' => 'TikTok Lead Ads']);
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
