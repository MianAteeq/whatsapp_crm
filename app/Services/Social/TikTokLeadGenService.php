<?php

namespace App\Services\Social;

use App\Models\Contact;
use App\Models\SocialWebhookEvent;
use App\Models\Tag;
use App\Models\TikTokBusinessConnection;
use App\Models\TikTokLeadForm;
use App\Models\TikTokLeadSubmission;
use App\Models\TikTokLeadSyncLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class TikTokLeadGenService
{
    private const BUSINESS_API = 'https://business-api.tiktok.com/open_api/v1.3';

    public function __construct(
        private TikTokBusinessOAuth $oauth,
        private ?TikTokLeadQualificationService $qualifier = null,
    ) {
        $this->qualifier ??= new TikTokLeadQualificationService();
    }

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
        $leadSyncErrors = [];
        $lastRequestId = null;
        foreach ($advertisers as $advId) {
            $advInfo = $this->fetchAdvertiserInfo($connection->access_token, (string) $advId);
            $region = $this->resolveLeadRegionFromCountry($advInfo['country'] ?? null);

            $libraries = $this->fetchPageLibraries($connection->access_token, (string) $advId, $region);
            $targets = [['library_id' => null]];
            foreach ($libraries as $lib) {
                $libId = (string) ($lib['library_id'] ?? $lib['id'] ?? '');
                if ($libId !== '') {
                    $targets[] = ['library_id' => $libId];
                }
            }

            $advForms = [];
            $pageGetFailed = false;
            $pageGetError = null;

            foreach ($targets as $target) {
                $libId = $target['library_id'];
                $page = 1;
                $hasMore = false;

                do {
                    $query = $libId
                        ? [
                            'library_id' => $libId,
                            'business_type' => 'LEAD_GEN',
                            'page' => $page,
                            'page_size' => 50,
                        ]
                        : [
                            'advertiser_id' => $advId,
                            'page' => $page,
                            'page_size' => 50,
                        ];

                    $response = $this->leadHttpGet('/page/get/', $connection->access_token, $query, $region);
                    if ($libId && (!$response->successful() || $response->json('code') !== 0)) {
                        $response = $this->leadHttpGet('/page/get/', $connection->access_token, [
                            'library_id' => $libId,
                            'page' => $page,
                            'page_size' => 50,
                        ], $region);
                    }
                    $lastRequestId = $response->json('request_id') ?: $response->header('x-tt-logid') ?: $lastRequestId;

                    $list = $response->successful() && $response->json('code') === 0
                        ? (array) ($response->json('data.list') ?? [])
                        : [];
                    $pageInfo = (array) ($response->json('data.page_info') ?? []);

                    $this->logLeadApiCall('/page/get/', [
                        'advertiser_id' => (string) $advId,
                        'library_id' => $libId,
                        'region' => $region,
                        'http_status' => $response->status(),
                        'tiktok_code' => $response->json('code'),
                        'tiktok_message' => $response->json('message'),
                        'record_count' => count($list),
                        'pagination' => $pageInfo ?: ['page' => $page, 'page_size' => 50],
                    ]);

                    if ($response->successful() && $response->json('code') === 0) {
                        foreach ($list as $form) {
                            $pageId = (string) ($form['page_id'] ?? $form['id'] ?? '');
                            if ($pageId === '') {
                                continue;
                            }
                            $formModel = TikTokLeadForm::updateOrCreate(
                                ['tenant_id' => $tenantId, 'advertiser_id' => (string) $advId, 'page_id' => $pageId],
                                [
                                    'tiktok_business_connection_id' => $connection->id,
                                    'library_id' => $libId ?: ($form['library_id'] ?? null),
                                    'region' => $region,
                                    'name' => (string) ($form['title'] ?? $form['name'] ?? ('Form ' . $pageId)),
                                    'status' => strtolower((string) ($form['status'] ?? 'active')),
                                    'fields' => $form['elements'] ?? $form['fields'] ?? null,
                                    'last_synced_at' => now(),
                                ]
                            );
                            $advForms[$formModel->id] = $formModel;
                            $synced++;
                        }

                        $totalPage = (int) ($pageInfo['total_page'] ?? 0);
                        $hasMore = ($totalPage > 0 && $page < $totalPage) || (bool) ($response->json('data.has_more') ?? false);
                        $page++;
                    } else {
                        if ($libId === null) {
                            $pageGetFailed = true;
                            $pageGetError = [
                                'http_status' => $response->status(),
                                'code' => $response->json('code'),
                                'message' => (string) ($response->json('message') ?: 'TikTok denied /page/get/'),
                                'request_id' => $lastRequestId,
                            ];
                        }
                        break;
                    }
                } while ($hasMore && $page <= 10);
            }

            if (!empty($advForms) || !$pageGetFailed) {
                foreach ($advForms as $formModel) {
                    try {
                        $leadRes = $this->syncLeads($tenantId, $formModel->id, 'manual');
                        $leadsSynced += (int) ($leadRes['created'] ?? 0);
                    } catch (RuntimeException $e) {
                        $leadSyncErrors[] = [
                            'form_id' => $formModel->page_id,
                            'form_name' => $formModel->name,
                            'error' => $e->getMessage(),
                        ];
                    }
                }
                continue;
            }

            // /page/get/ failed; try discovering page_ids from existing lead tasks (Lead Management scope)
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

            $knownForms = TikTokLeadForm::where('tenant_id', $tenantId)
                ->where('advertiser_id', (string) $advId)
                ->get();

            if ($knownForms->isEmpty()) {
                $codeSuffix = $pageGetError['code'] ? " [TikTok code {$pageGetError['code']}]" : '';
                throw new RuntimeException(
                    ($pageGetError['message'] ?? 'TikTok denied /page/get/.') . $codeSuffix,
                    ($pageGetError['http_status'] ?? 422) >= 400 ? (int) $pageGetError['http_status'] : 422
                );
            }

            foreach ($knownForms as $form) {
                try {
                    $leadRes = $this->syncLeads($tenantId, $form->id, 'manual');
                    $synced++;
                    $leadsSynced += (int) ($leadRes['created'] ?? 0);
                } catch (RuntimeException $e) {
                    $leadSyncErrors[] = [
                        'form_id' => $form->page_id,
                        'form_name' => $form->name,
                        'error' => $e->getMessage(),
                    ];
                }
            }
        }

        return [
            'synced' => $synced,
            'leads_synced' => $leadsSynced,
            'lead_sync_errors' => $leadSyncErrors,
            'status' => $synced === 0 ? 'zero_available_data' : 'connected',
            'message' => $synced === 0
                ? 'Advertiser authorized, but TikTok returned 0 Instant Forms for this ad account.'
                : "Synced {$synced} Instant Form(s) and {$leadsSynced} new lead(s).",
            'request_id' => $lastRequestId,
        ];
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

    public function syncLeads(int $tenantId, int $formId, string $syncType = 'manual'): array
    {
        $form = TikTokLeadForm::where('tenant_id', $tenantId)->findOrFail($formId);
        $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)->findOrFail($form->tiktok_business_connection_id);

        if (!$connection->access_token) {
            throw new RuntimeException('Advertiser token missing. Re-authorize your TikTok Advertiser account.', 401);
        }

        $startedAt = now();
        $isSandbox = (bool) config('services.tiktok_business.sandbox');
        $path = $isSandbox ? '/page/lead/mock/get/' : '/lead/get/';
        $region = $form->region;
        if (!$region && !$isSandbox) {
            $advInfo = $this->fetchAdvertiserInfo($connection->access_token, $form->advertiser_id);
            $region = $this->resolveLeadRegionFromCountry($advInfo['country'] ?? null);
            if ($region) {
                $form->update(['region' => $region]);
            }
        }

        $page = 1;
        $maxPages = $isSandbox ? 1 : 25;
        $pageSize = 100;
        $created = 0;
        $duplicates = 0;
        $totalFetched = 0;
        $queryMode = 'both';

        try {
            do {
                if ($page === 1) {
                    $probe = $this->fetchLeadGetFirstPage(
                        $path,
                        $connection->access_token,
                        (string) $form->advertiser_id,
                        $form->library_id ? (string) $form->library_id : null,
                        (string) $form->page_id,
                        $region,
                        $isSandbox,
                        $pageSize
                    );
                    $queryMode = $probe['mode'];
                    $response = $probe['response'];
                    $leads = $probe['leads'];
                    $pageInfo = $probe['page_info'];
                } else {
                    $query = $this->buildLeadGetQuery(
                        (string) $form->advertiser_id,
                        $form->library_id ? (string) $form->library_id : null,
                        (string) $form->page_id,
                        $queryMode,
                        $isSandbox,
                        $page,
                        $pageSize
                    );

                    $response = $this->leadHttpGet($path, $connection->access_token, $query, $region);
                    $leads = $response->successful() && $response->json('code') === 0
                        ? (array) ($response->json('data.list') ?? $response->json('data.leads') ?? [])
                        : [];
                    $pageInfo = (array) ($response->json('data.page_info') ?? []);

                    $this->logLeadApiCall($path, [
                        'advertiser_id' => $form->advertiser_id,
                        'form_id' => $form->page_id,
                        'library_id' => $query['library_id'] ?? null,
                        'query_mode' => $queryMode,
                        'region' => $region,
                        'http_status' => $response->status(),
                        'tiktok_code' => $response->json('code'),
                        'tiktok_message' => $response->json('message'),
                        'record_count' => count($leads),
                        'pagination' => $pageInfo ?: ['page' => $page, 'page_size' => $isSandbox ? null : $pageSize],
                    ]);
                }

                if ($response->status() === 429) {
                    throw new RuntimeException('TikTok Lead API rate limit reached. Retry shortly.', 429);
                }

                if (!$response->successful() || $response->json('code') !== 0) {
                    if ($page === 1 && !$isSandbox) {
                        $taskFallback = $this->syncLeadsViaTask($tenantId, $form, $region);
                        if ($taskFallback !== null) {
                            return $taskFallback;
                        }
                    }
                    throw new RuntimeException($response->json('message') ?: 'Failed to retrieve TikTok leads.', $response->status() ?: 422);
                }

                if ($page === 1 && !$isSandbox && empty($leads)) {
                    $taskFallback = $this->syncLeadsViaTask($tenantId, $form, $region);
                    if ($taskFallback !== null && ($taskFallback['total'] ?? 0) > 0) {
                        return $taskFallback;
                    }
                }

                $totalFetched += count($leads);

                foreach ($leads as $lead) {
                    $result = $this->ingestLead($tenantId, $form, (array) $lead, $isSandbox);
                    if ($result['duplicate']) {
                        $duplicates++;
                    } else {
                        $created++;
                    }
                }

                $hasMore = !$isSandbox && (
                    ((int) ($pageInfo['total_page'] ?? 0) > 0 && $page < (int) $pageInfo['total_page'])
                    || (bool) ($response->json('data.has_more') ?? false)
                    || ((int) ($pageInfo['total_page'] ?? 0) === 0 && count($leads) === 100)
                );
                $page++;
            } while ($hasMore && $page <= $maxPages);

            $form->update(['last_synced_at' => now()]);

            TikTokLeadSyncLog::create([
                'tenant_id' => $tenantId,
                'tiktok_business_connection_id' => $connection->id,
                'sync_type' => $syncType,
                'source_type' => 'instant_form',
                'status' => 'success',
                'fetched_count' => $totalFetched,
                'created_count' => $created,
                'duplicate_count' => $duplicates,
                'started_at' => $startedAt,
                'finished_at' => now(),
            ]);

            return ['created' => $created, 'duplicates' => $duplicates, 'total' => $totalFetched];
        } catch (RuntimeException $e) {
            TikTokLeadSyncLog::create([
                'tenant_id' => $tenantId,
                'tiktok_business_connection_id' => $connection->id,
                'sync_type' => $syncType,
                'source_type' => 'instant_form',
                'status' => 'failed',
                'fetched_count' => $totalFetched,
                'created_count' => $created,
                'duplicate_count' => $duplicates,
                'error_message' => $e->getMessage(),
                'started_at' => $startedAt,
                'finished_at' => now(),
            ]);
            throw $e;
        }
    }

    public function syncAllForTenant(int $tenantId, string $syncType = 'manual', array $advertiserIds = []): array
    {
        $advertiserConns = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'advertiser')
            ->whereNotNull('access_token')
            ->get();

        $filterAdvIds = array_values(array_filter(array_map('strval', $advertiserIds)));
        $formsSynced = 0;
        $leadsCreated = 0;
        $duplicates = 0;
        $errors = [];

        foreach ($advertiserConns as $conn) {
            try {
                $formSync = $this->syncForms($tenantId, $conn->id);
                $formsSynced += (int) ($formSync['synced'] ?? 0);
                foreach ((array) ($formSync['lead_sync_errors'] ?? []) as $err) {
                    $errors[] = "Form {$err['form_name']}: {$err['error']}";
                }
            } catch (RuntimeException $e) {
                $errors[] = "Advertiser {$conn->name}: {$e->getMessage()}";
            }
        }

        $formsQuery = TikTokLeadForm::where('tenant_id', $tenantId);
        if (!empty($filterAdvIds)) {
            $formsQuery->whereIn('advertiser_id', $filterAdvIds);
        }
        $forms = $formsQuery->get();
        foreach ($forms as $form) {
            try {
                $res = $this->syncLeads($tenantId, $form->id, $syncType);
                $leadsCreated += (int) ($res['created'] ?? 0);
                $duplicates += (int) ($res['duplicates'] ?? 0);
            } catch (RuntimeException $e) {
                $errors[] = "Form {$form->name}: {$e->getMessage()}";
            }
        }

        return [
            'forms_synced' => $formsSynced,
            'leads_created' => $leadsCreated,
            'duplicates' => $duplicates,
            'errors' => $errors,
        ];
    }

    public function deleteLead(int $tenantId, int $submissionId): void
    {
        $submission = TikTokLeadSubmission::where('tenant_id', $tenantId)->findOrFail($submissionId);
        $submission->delete();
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
        $region = $filters['region'] ?? null;
        $headers = ['Access-Token' => $connection->access_token];
        if ($region) {
            $headers['x-lead-region'] = $region;
        }

        $payload = array_filter([
            'advertiser_id' => $advertiserId,
            'page_id' => $pageId,
            'start_time' => $filters['start_time'] ?? null,
            'end_time' => $filters['end_time'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(15)
            ->withHeaders($headers)
            ->post(self::BUSINESS_API . '/page/lead/task/', $payload);

        if ($response->status() === 404) {
            $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(15)
                ->withHeaders($headers)
                ->post(self::BUSINESS_API . '/page/lead/task/create/', $payload);
        }

        $this->logLeadApiCall('/page/lead/task/', [
            'advertiser_id' => $advertiserId,
            'form_id' => $pageId,
            'region' => $region,
            'http_status' => $response->status(),
            'tiktok_code' => $response->json('code'),
            'tiktok_message' => $response->json('message'),
            'record_count' => $response->json('data.task_id') ? 1 : 0,
        ]);

        if (!$response->successful() || $response->json('code') !== 0) {
            throw new RuntimeException($response->json('message') ?: 'Failed to create TikTok lead download task.', $response->status() ?: 422);
        }

        return (array) ($response->json('data') ?? []);
    }

    public function getLeadTaskStatus(int $tenantId, int $connectionId, string $advertiserId, string $taskId, ?string $region = null): array
    {
        $connection = $this->resolveAdvertiserConnection($tenantId, $connectionId);
        $query = [
            'advertiser_id' => $advertiserId,
            'task_id' => $taskId,
        ];

        $response = $this->leadHttpGet('/page/lead/task/', $connection->access_token, $query, $region);
        if ($response->status() === 404) {
            $response = $this->leadHttpGet('/page/lead/task/get/', $connection->access_token, $query, $region);
        }

        if (!$response->successful() || $response->json('code') !== 0) {
            throw new RuntimeException($response->json('message') ?: 'Failed to check lead download task status.', $response->status() ?: 422);
        }

        return (array) ($response->json('data') ?? []);
    }

    public function downloadLeadTask(int $tenantId, int $formId, string $taskId): array
    {
        $form = TikTokLeadForm::where('tenant_id', $tenantId)->findOrFail($formId);
        $connection = $this->resolveAdvertiserConnection($tenantId, $form->tiktok_business_connection_id);
        $headers = ['Access-Token' => $connection->access_token];
        if ($form->region) {
            $headers['x-lead-region'] = $form->region;
        }

        $response = Http::withOptions(['allow_redirects' => false])->timeout(30)
            ->withHeaders($headers)
            ->get(self::BUSINESS_API . '/page/lead/task/download/', [
                'advertiser_id' => $form->advertiser_id,
                'task_id' => $taskId,
            ]);

        if (!$response->successful()) {
            throw new RuntimeException('Failed to download TikTok lead task payload.', $response->status() ?: 422);
        }

        $leads = [];
        $body = preg_replace('/^\xEF\xBB\xBF/', '', $response->body()) ?? $response->body();
        $json = json_decode($body, true);
        if (is_array($json)) {
            if (isset($json['code']) && $json['code'] !== 0) {
                throw new RuntimeException($json['message'] ?: 'TikTok rejected lead task download.', 422);
            }
            $leads = (array) ($json['data']['list'] ?? $json['data']['leads'] ?? $json['list'] ?? []);
        } else {
            $leads = $this->parseCsvLeads($body, $form);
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

    public function importLeadCsv(int $tenantId, int $formId, string $csvBody): array
    {
        $form = TikTokLeadForm::where('tenant_id', $tenantId)->findOrFail($formId);
        $leads = $this->parseCsvLeads($csvBody, $form);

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

        $form->update(['last_synced_at' => now()]);

        return ['created' => $created, 'duplicates' => $duplicates, 'total' => count($leads)];
    }

    private function parseCsvLeads(string $body, TikTokLeadForm $form): array
    {
        $body = preg_replace('/^\xEF\xBB\xBF/', '', $body) ?? $body;
        $lines = array_values(array_filter(preg_split("/\r\n|\n|\r/", trim($body))));
        if (count($lines) <= 1) {
            return [];
        }

        $rawHeaders = str_getcsv(array_shift($lines));
        $headers = array_map(fn ($h) => strtolower(str_replace([' ', '-'], '_', trim((string) $h))), $rawHeaders);
        $leads = [];

        foreach ($lines as $line) {
            $row = str_getcsv($line);
            if (count($row) !== count($headers)) {
                continue;
            }
            $assoc = array_combine($headers, $row);
            if (!is_array($assoc)) {
                continue;
            }
            $fieldData = [];
            foreach ($assoc as $k => $v) {
                $fieldData[] = ['field_name' => $k, 'field_value' => $v];
            }
            $leads[] = [
                'lead_id' => $assoc['lead_id'] ?? $assoc['id'] ?? sha1($line),
                'advertiser_id' => $assoc['advertiser_id'] ?? $assoc['حساب_إعلانات'] ?? $form->advertiser_id,
                'page_id' => $assoc['page_id'] ?? $assoc['form_id'] ?? $form->page_id,
                'campaign_id' => $assoc['campaign_id'] ?? null,
                'campaign_name' => $assoc['campaign_name'] ?? null,
                'ad_group_id' => $assoc['ad_group_id'] ?? $assoc['adgroup_id'] ?? null,
                'ad_id' => $assoc['ad_id'] ?? null,
                'ad_name' => $assoc['ad_name'] ?? null,
                'create_time' => $assoc['create_time'] ?? $assoc['created_time'] ?? null,
                'field_data' => $fieldData,
            ];
        }

        return $leads;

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

        $eventKey = 'tt_lead:' . $advertiserId . ':' . $leadId;
        $existingEvent = SocialWebhookEvent::where('platform', 'tiktok_leads')
            ->where('event_id', $eventKey)
            ->first();
        if ($existingEvent && $existingEvent->processed) {
            $existingSub = TikTokLeadSubmission::where('tenant_id', $tenantId)->where('lead_id', $leadId)->first();
            return ['processed' => true, 'duplicate' => true, 'submission_id' => $existingSub?->id];
        }

        SocialWebhookEvent::updateOrCreate(
            ['platform' => 'tiktok_leads', 'event_id' => $eventKey],
            [
                'tenant_id' => $tenantId,
                'event_type' => 'lead_submission',
                'sender_id' => $leadId,
                'recipient_id' => $advertiserId,
                'payload' => $payload,
                'processed' => true,
                'processed_at' => now(),
            ]
        );

        $ingested = $this->ingestLead($tenantId, $form, $entry, (bool) ($entry['is_test'] ?? false), $advertiserId, $pageId);

        return ['processed' => true, 'duplicate' => $ingested['duplicate'], 'submission_id' => $ingested['submission']->id];
    }

    /**
     * Unified lead ingestion for Instant Forms, Direct Messages, Messaging Ads, Organic inquiries, and Comments.
     * Deduplication priority: 1) platform_lead_id, 2) platform_user_id within account, 3) normalized phone, 4) normalized email.
     */
    public function ingestInboundLead(int $tenantId, array $data): array
    {
        $platformLeadId = trim((string) ($data['lead_id'] ?? ''));
        $platformAccountId = trim((string) ($data['platform_account_id'] ?? ''));
        $platformUserId = trim((string) ($data['platform_user_id'] ?? ''));
        $rawPhone = isset($data['phone']) ? trim((string) $data['phone']) : null;
        $rawEmail = isset($data['email']) ? strtolower(trim((string) $data['email'])) : null;
        $phoneNorm = $this->normalizePhone($rawPhone);
        $emailNorm = $rawEmail && filter_var($rawEmail, FILTER_VALIDATE_EMAIL) ? $rawEmail : null;

        // 1. Exact platform_lead_id match
        if ($platformLeadId !== '') {
            $byLeadId = TikTokLeadSubmission::where('tenant_id', $tenantId)
                ->where('lead_id', $platformLeadId)
                ->first();
            if ($byLeadId) {
                return ['duplicate' => true, 'submission' => $byLeadId, 'contact_id' => $byLeadId->contact_id];
            }
        }

        // 2. platform_user_id within connected TikTok account
        if ($platformUserId !== '' && $platformAccountId !== '') {
            $byPlatformUser = TikTokLeadSubmission::where('tenant_id', $tenantId)
                ->where('platform_account_id', $platformAccountId)
                ->where('platform_user_id', $platformUserId)
                ->first();
            if ($byPlatformUser) {
                if (!empty($data['message']) && empty($byPlatformUser->message)) {
                    $byPlatformUser->update(['message' => mb_substr((string) $data['message'], 0, 2000)]);
                }
                return ['duplicate' => true, 'submission' => $byPlatformUser, 'contact_id' => $byPlatformUser->contact_id];
            }
        }

        $submission = DB::transaction(function () use ($tenantId, $data, $platformLeadId, $platformAccountId, $platformUserId, $rawPhone, $phoneNorm, $emailNorm) {
            // 3 & 4. Match existing CRM Contact by normalized phone then normalized email (never by name alone)
            $hasPhoneNorm = Schema::hasColumn('contacts', 'phone_normalized');
            $hasEmailNorm = Schema::hasColumn('contacts', 'email_normalized');
            $hasFirstLast = Schema::hasColumn('contacts', 'first_name') && Schema::hasColumn('contacts', 'last_name');
            $hasSource = Schema::hasColumn('contacts', 'source');

            $contact = null;
            if ($phoneNorm !== '') {
                $contact = Contact::where('tenant_id', $tenantId)
                    ->where(function ($q) use ($phoneNorm, $rawPhone, $hasPhoneNorm) {
                        $q->where('phone', $rawPhone);
                        if ($hasPhoneNorm) {
                            $q->orWhere('phone_normalized', $phoneNorm);
                        }
                    })
                    ->first();
            }
            if (!$contact && $emailNorm !== null) {
                $contact = Contact::where('tenant_id', $tenantId)
                    ->where(function ($q) use ($emailNorm, $hasEmailNorm) {
                        $q->where('email', $emailNorm);
                        if ($hasEmailNorm) {
                            $q->orWhere('email_normalized', $emailNorm);
                        }
                    })
                    ->first();
            }

            $fullName = trim((string) ($data['full_name'] ?? ''));
            $leadSource = (string) ($data['lead_source'] ?? 'TikTok → Instant Form');

            if (!$contact) {
                $createAttrs = [
                    'tenant_id' => $tenantId,
                    'name' => mb_substr($fullName !== '' ? $fullName : 'TikTok Lead', 0, 255),
                    'phone' => (string) ($rawPhone ?? ''),
                    'email' => $emailNorm,
                    'notes' => 'Source: ' . $leadSource,
                ];
                if ($hasFirstLast) {
                    $createAttrs['first_name'] = isset($data['first_name']) ? mb_substr((string) $data['first_name'], 0, 120) : null;
                    $createAttrs['last_name'] = isset($data['last_name']) ? mb_substr((string) $data['last_name'], 0, 120) : null;
                }
                if ($hasPhoneNorm) {
                    $createAttrs['phone_normalized'] = $phoneNorm !== '' ? $phoneNorm : null;
                }
                if ($hasEmailNorm) {
                    $createAttrs['email_normalized'] = $emailNorm;
                }
                if ($hasSource) {
                    $createAttrs['source'] = 'tiktok';
                }
                $contact = Contact::create($createAttrs);
            } else {
                $contactUpdates = [];
                if ($fullName !== '' && ($contact->name === 'TikTok Lead' || empty($contact->name))) {
                    $contactUpdates['name'] = mb_substr($fullName, 0, 255);
                }
                if ($emailNorm && empty($contact->email)) {
                    $contactUpdates['email'] = $emailNorm;
                    if ($hasEmailNorm) {
                        $contactUpdates['email_normalized'] = $emailNorm;
                    }
                }
                if ($rawPhone && empty($contact->phone)) {
                    $contactUpdates['phone'] = $rawPhone;
                    if ($hasPhoneNorm) {
                        $contactUpdates['phone_normalized'] = $phoneNorm ?: null;
                    }
                }
                if (!empty($contactUpdates)) {
                    $contact->update($contactUpdates);
                }
            }

            $tag = Tag::firstOrCreate(['tenant_id' => $tenantId, 'name' => $leadSource]);
            $contact->tags()->syncWithoutDetaching([$tag->id]);

            $resolvedLeadId = $platformLeadId !== ''
                ? $platformLeadId
                : ('tt_' . ($data['source_type'] ?? 'lead') . '_' . sha1($tenantId . '|' . $platformAccountId . '|' . ($platformUserId ?: uniqid('', true))));

            return TikTokLeadSubmission::create([
                'tenant_id' => $tenantId,
                'platform' => 'tiktok',
                'tiktok_lead_form_id' => $data['tiktok_lead_form_id'] ?? null,
                'platform_account_id' => $platformAccountId !== '' ? $platformAccountId : null,
                'platform_user_id' => $platformUserId !== '' ? $platformUserId : null,
                'advertiser_id' => (string) ($data['advertiser_id'] ?? ''),
                'page_id' => (string) ($data['page_id'] ?? ''),
                'lead_id' => $resolvedLeadId,
                'platform_conversation_id' => $data['platform_conversation_id'] ?? null,
                'social_conversation_id' => $data['social_conversation_id'] ?? null,
                'lead_source' => $leadSource,
                'source_type' => (string) ($data['source_type'] ?? 'instant_form'),
                'campaign_id' => $data['campaign_id'] ?? null,
                'campaign_name' => $data['campaign_name'] ?? null,
                'ad_group_id' => $data['ad_group_id'] ?? null,
                'ad_id' => $data['ad_id'] ?? null,
                'ad_name' => $data['ad_name'] ?? null,
                'form_name' => $data['form_name'] ?? null,
                'full_name' => $fullName !== '' ? mb_substr($fullName, 0, 255) : null,
                'email' => $emailNorm,
                'phone' => $rawPhone ?: null,
                'country' => $data['country'] ?? null,
                'state' => $data['state'] ?? null,
                'city' => $data['city'] ?? null,
                'postal_code' => $data['postal_code'] ?? null,
                'message' => isset($data['message']) ? mb_substr((string) $data['message'], 0, 4000) : null,
                'custom_fields' => $data['custom_fields'] ?? null,
                'contact_id' => $contact->id,
                'is_test' => (bool) ($data['is_test'] ?? false),
                'payload' => (array) ($data['raw_payload'] ?? []),
                'status' => 'processed',
                'lead_status' => 'new',
                'processed_at' => now(),
            ]);
        });

        try {
            $submission = $this->qualifier->qualify($submission);
        } catch (\Throwable) {
            // Qualification failure should never block lead ingestion
        }

        return ['duplicate' => false, 'submission' => $submission, 'contact_id' => $submission->contact_id];
    }

    private function ingestLead(int $tenantId, ?TikTokLeadForm $form, array $lead, bool $isTest, ?string $advertiserId = null, ?string $pageId = null): array
    {
        $leadId = (string) ($lead['lead_id'] ?? $lead['id'] ?? '');
        if ($leadId === '') {
            throw new RuntimeException('Lead payload missing lead_id.', 422);
        }

        $extracted = $this->extractFieldsWithCustom($lead);
        $fields = $extracted['standard'];
        $phone = $fields['phone_number'] ?? $fields['phone'] ?? null;
        $email = $fields['email'] ?? null;
        $firstName = $fields['first_name'] ?? null;
        $lastName = $fields['last_name'] ?? null;
        $fullName = $fields['full_name'] ?? $fields['name'] ?? trim(($firstName ?? '') . ' ' . ($lastName ?? ''));

        $resolvedAdvId = $form?->advertiser_id ?? ($advertiserId ?: (string) ($lead['advertiser_id'] ?? ''));
        $resolvedPageId = $form?->page_id ?? ($pageId ?: (string) ($lead['page_id'] ?? ''));

        return $this->ingestInboundLead($tenantId, [
            'tiktok_lead_form_id' => $form?->id,
            'platform_account_id' => $resolvedAdvId,
            'platform_user_id' => $lead['user_id'] ?? $lead['open_id'] ?? null,
            'advertiser_id' => $resolvedAdvId,
            'page_id' => $resolvedPageId,
            'lead_id' => $leadId,
            'lead_source' => 'TikTok → Instant Form',
            'source_type' => 'instant_form',
            'campaign_id' => $lead['campaign_id'] ?? null,
            'campaign_name' => $lead['campaign_name'] ?? null,
            'ad_group_id' => $lead['adgroup_id'] ?? $lead['ad_group_id'] ?? null,
            'ad_id' => $lead['ad_id'] ?? null,
            'ad_name' => $lead['ad_name'] ?? null,
            'form_name' => $form?->name ?? ($lead['page_name'] ?? null),
            'full_name' => $fullName,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $email,
            'phone' => $phone,
            'country' => $fields['country'] ?? null,
            'state' => $fields['state'] ?? $fields['province'] ?? null,
            'city' => $fields['city'] ?? null,
            'postal_code' => $fields['postal_code'] ?? $fields['zip_code'] ?? $fields['zip'] ?? null,
            'custom_fields' => $extracted['custom'],
            'is_test' => $isTest,
            'raw_payload' => $lead,
        ]);
    }

    private function extractFieldsWithCustom(array $lead): array
    {
        $standardKeys = [
            'full_name', 'name', 'first_name', 'last_name',
            'email', 'phone_number', 'phone',
            'country', 'state', 'province', 'city',
            'postal_code', 'zip_code', 'zip',
        ];
        $localizedMap = [
            'الاسم' => 'full_name',
            'الاسم_الكامل' => 'full_name',
            'اسم_العميل' => 'full_name',
            'رقم_الهاتف' => 'phone_number',
            'رقم_الجوال' => 'phone_number',
            'الجوال' => 'phone_number',
            'الهاتف' => 'phone_number',
            'البريد_الإلكتروني' => 'email',
            'البريد_الالكتروني' => 'email',
            'الايميل' => 'email',
            'المدينة' => 'city',
            'الدولة' => 'country',
        ];
        $standard = [];
        $custom = [];

        foreach ((array) ($lead['field_data'] ?? $lead['lead_data'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $rawKey = trim((string) ($item['field_name'] ?? $item['name'] ?? ''));
            $key = strtolower(str_replace(' ', '_', $rawKey));
            $mappedKey = $localizedMap[$rawKey] ?? $localizedMap[$key] ?? $key;
            $val = $item['field_value'] ?? ($item['values'][0] ?? null);
            if ($key === '' || $val === null || $val === '') {
                continue;
            }
            if (in_array($mappedKey, $standardKeys, true)) {
                $standard[$mappedKey] = (string) $val;
            } else {
                $custom[$rawKey] = (string) $val;
            }
        }

        return ['standard' => $standard, 'custom' => $custom];
    }

    private function normalizePhone(?string $phone): string
    {
        if (!$phone) {
            return '';
        }
        return preg_replace('/[^0-9+]/', '', trim($phone)) ?? '';
    }

    public function diagnoseLeadPipeline(int $tenantId, ?int $connectionId = null): array
    {
        $connection = TikTokBusinessConnection::where('tenant_id', $tenantId)
            ->where('connection_type', 'advertiser')
            ->when($connectionId, fn ($q) => $q->where('id', $connectionId))
            ->first();

        $sandbox = (bool) config('services.tiktok_business.sandbox');
        $requests = [];
        $blockers = [];

        if ($sandbox) {
            $blockers[] = 'TIKTOK_BUSINESS_SANDBOX=true is active: syncLeads() routes to /page/lead/mock/get/ instead of production /lead/get/. Set TIKTOK_BUSINESS_SANDBOX=false for real leads.';
        }

        if (!$connection || !$connection->access_token) {
            return [
                'ok' => false,
                'sandbox' => $sandbox,
                'blockers' => array_merge($blockers, ['No authorized TikTok Advertiser connection found.']),
                'requests' => $requests,
            ];
        }

        $verified = $this->oauth->verifyAdvertiser($connection);
        $advertiserIds = (array) ($verified['advertiser_ids'] ?? $connection->advertiser_ids ?? []);
        $requests[] = [
            'endpoint' => '/oauth2/advertiser/get/',
            'advertiser_id' => $advertiserIds[0] ?? $connection->account_id,
            'http_status' => $verified['verified'] ? 200 : 422,
            'tiktok_code' => $verified['verified'] ? 0 : null,
            'tiktok_message' => $verified['message'] ?? null,
            'record_count' => count($advertiserIds),
        ];

        $advId = (string) (in_array((string) $connection->account_id, array_map('strval', $advertiserIds), true)
            ? $connection->account_id
            : ($advertiserIds[0] ?? $connection->account_id));
        $advInfo = $this->fetchAdvertiserInfo($connection->access_token, $advId);
        $region = $this->resolveLeadRegionFromCountry($advInfo['country'] ?? null);

        $requests[] = [
            'endpoint' => '/advertiser/info/',
            'advertiser_id' => $advId,
            'http_status' => $advInfo['http_status'] ?? null,
            'tiktok_code' => $advInfo['code'] ?? null,
            'tiktok_message' => $advInfo['message'] ?? null,
            'role' => $advInfo['role'] ?? null,
            'country' => $advInfo['country'] ?? null,
            'resolved_region' => $region,
        ];

        $roleUpper = strtoupper((string) ($advInfo['role'] ?? ''));
        if ($roleUpper !== '' && in_array($roleUpper, ['ROLE_OPERATOR', 'OPERATOR', 'ANALYST', 'ROLE_ANALYST'], true)) {
            $blockers[] = "Authorized TikTok user role is {$advInfo['role']} (ADMIN role required to retrieve Lead Generation PII).";
        }

        // Test /page/library/get/
        $libraries = $this->fetchPageLibraries($connection->access_token, $advId, $region, $libDiag);
        if ($libDiag) {
            $requests[] = $libDiag;
        }

        // Test /page/get/ for advertiser_id and each library_id
        $discoveredForms = [];
        $targets = [['library_id' => null]];
        foreach ($libraries as $lib) {
            $lid = (string) ($lib['library_id'] ?? $lib['id'] ?? '');
            if ($lid !== '') {
                $targets[] = ['library_id' => $lid];
            }
        }

        foreach ($targets as $t) {
            $libId = $t['library_id'];
            $pageQuery = $libId
                ? ['library_id' => $libId, 'business_type' => 'LEAD_GEN', 'page' => 1, 'page_size' => 50]
                : ['advertiser_id' => $advId, 'page' => 1, 'page_size' => 50];
            $pageRes = $this->leadHttpGet('/page/get/', $connection->access_token, $pageQuery, $region);
            if ($libId && (!$pageRes->successful() || $pageRes->json('code') !== 0)) {
                $pageRes = $this->leadHttpGet('/page/get/', $connection->access_token, [
                    'library_id' => $libId,
                    'page' => 1,
                    'page_size' => 50,
                ], $region);
            }

            $list = $pageRes->successful() && $pageRes->json('code') === 0
                ? (array) ($pageRes->json('data.list') ?? [])
                : [];
            $pageInfo = (array) ($pageRes->json('data.page_info') ?? []);

            $entry = [
                'endpoint' => '/page/get/',
                'advertiser_id' => $advId,
                'library_id' => $libId,
                'region' => $region,
                'http_status' => $pageRes->status(),
                'tiktok_code' => $pageRes->json('code'),
                'tiktok_message' => $pageRes->json('message'),
                'record_count' => count($list),
                'pagination' => $pageInfo ?: ['page' => 1, 'page_size' => 50],
            ];
            $requests[] = $entry;
            $this->logLeadApiCall('/page/get/', $entry);

            foreach ($list as $f) {
                $pid = (string) ($f['page_id'] ?? $f['id'] ?? '');
                if ($pid !== '') {
                    $discoveredForms[] = ['page_id' => $pid, 'library_id' => $libId, 'name' => $f['title'] ?? $f['name'] ?? null];
                }
            }
        }

        $firstForm = $discoveredForms[0] ?? null;
        if (!$firstForm) {
            $storedForm = TikTokLeadForm::where('tenant_id', $tenantId)->where('advertiser_id', $advId)->first();
            if ($storedForm) {
                $firstForm = ['page_id' => $storedForm->page_id, 'library_id' => $storedForm->library_id, 'name' => $storedForm->name];
            }
        }

        if ($firstForm) {
            // Test /lead/field/get/
            $fieldRes = $this->leadHttpGet('/lead/field/get/', $connection->access_token, array_filter([
                'advertiser_id' => $advId,
                'library_id' => $firstForm['library_id'],
                'page_id' => $firstForm['page_id'],
            ], fn ($v) => $v !== null && $v !== ''), $region);

            $requests[] = [
                'endpoint' => '/lead/field/get/',
                'advertiser_id' => $advId,
                'form_id' => $firstForm['page_id'],
                'library_id' => $firstForm['library_id'],
                'region' => $region,
                'http_status' => $fieldRes->status(),
                'tiktok_code' => $fieldRes->json('code'),
                'tiktok_message' => $fieldRes->json('message'),
                'record_count' => count((array) ($fieldRes->json('data.list') ?? $fieldRes->json('data') ?? [])),
            ];

            // Test /lead/get/ (with library_id fallback modes when library_id is present)
            $leadProbe = $this->fetchLeadGetFirstPage(
                '/lead/get/',
                $connection->access_token,
                (string) $advId,
                !empty($firstForm['library_id']) ? (string) $firstForm['library_id'] : null,
                (string) $firstForm['page_id'],
                $region,
                false,
                50
            );
            foreach ($leadProbe['attempts'] as $attemptEntry) {
                $requests[] = $attemptEntry;
            }
        } else {
            $blockers[] = 'No Instant Forms were returned by /page/get/ or /page/library/get/ for Advertiser ' . $advId . '.';
        }

        // Test /page/lead/task/
        $taskRes = $this->leadHttpGet('/page/lead/task/', $connection->access_token, array_filter([
            'advertiser_id' => $advId,
            'page_id' => $firstForm['page_id'] ?? null,
        ], fn ($v) => $v !== null && $v !== ''), $region);

        $requests[] = [
            'endpoint' => '/page/lead/task/',
            'advertiser_id' => $advId,
            'form_id' => $firstForm['page_id'] ?? null,
            'region' => $region,
            'http_status' => $taskRes->status(),
            'tiktok_code' => $taskRes->json('code'),
            'tiktok_message' => $taskRes->json('message'),
            'record_count' => count((array) ($taskRes->json('data.list') ?? [])),
        ];

        return [
            'ok' => empty($blockers),
            'sandbox' => $sandbox,
            'advertiser_id' => $advId,
            'role' => $advInfo['role'] ?? null,
            'country' => $advInfo['country'] ?? null,
            'region' => $region,
            'webhook_secret_configured' => filled(config('services.tiktok_business.webhook_secret')),
            'webhook_url' => url('/api/v1/social/tiktok-business/webhook/leads'),
            'discovered_forms' => $discoveredForms,
            'blockers' => $blockers,
            'requests' => $requests,
        ];
    }

    private function fetchAdvertiserInfo(#[\SensitiveParameter] string $accessToken, string $advertiserId): array
    {
        try {
            $response = $this->leadHttpGet('/advertiser/info/', $accessToken, [
                'advertiser_ids' => json_encode([$advertiserId]),
                'fields' => json_encode(['advertiser_id', 'name', 'role', 'status', 'country', 'timezone', 'company']),
            ]);

            $row = (array) ($response->json('data.list.0') ?? []);
            $this->logLeadApiCall('/advertiser/info/', [
                'advertiser_id' => $advertiserId,
                'http_status' => $response->status(),
                'tiktok_code' => $response->json('code'),
                'tiktok_message' => $response->json('message'),
                'record_count' => $row ? 1 : 0,
            ]);

            return [
                'http_status' => $response->status(),
                'code' => $response->json('code'),
                'message' => $response->json('message'),
                'role' => $row['role'] ?? null,
                'country' => $row['country'] ?? null,
                'timezone' => $row['timezone'] ?? null,
            ];
        } catch (\Throwable $e) {
            return ['http_status' => 0, 'code' => null, 'message' => $e->getMessage()];
        }
    }

    private function fetchPageLibraries(#[\SensitiveParameter] string $accessToken, string $advertiserId, ?string $region = null, ?array &$diag = null): array
    {
        try {
            $response = $this->leadHttpGet('/page/library/get/', $accessToken, [
                'advertiser_id' => $advertiserId,
                'page' => 1,
                'page_size' => 50,
            ], $region);

            $list = $response->successful() && $response->json('code') === 0
                ? (array) ($response->json('data.list') ?? $response->json('data.libraries') ?? [])
                : [];

            $diag = [
                'endpoint' => '/page/library/get/',
                'advertiser_id' => $advertiserId,
                'region' => $region,
                'http_status' => $response->status(),
                'tiktok_code' => $response->json('code'),
                'tiktok_message' => $response->json('message'),
                'record_count' => count($list),
                'pagination' => (array) ($response->json('data.page_info') ?? ['page' => 1, 'page_size' => 50]),
            ];
            $this->logLeadApiCall('/page/library/get/', $diag);

            return $list;
        } catch (\Throwable $e) {
            $diag = [
                'endpoint' => '/page/library/get/',
                'advertiser_id' => $advertiserId,
                'http_status' => 0,
                'tiktok_message' => $e->getMessage(),
                'record_count' => 0,
            ];
            return [];
        }
    }

    private function buildLeadGetQuery(
        string $advertiserId,
        ?string $libraryId,
        string $pageId,
        string $mode,
        bool $isSandbox,
        int $page,
        int $pageSize
    ): array {
        $query = ['page_id' => $pageId];
        if ($mode === 'both') {
            $query['advertiser_id'] = $advertiserId;
            if ($libraryId !== null && $libraryId !== '') {
                $query['library_id'] = $libraryId;
            }
        } elseif ($mode === 'advertiser_only') {
            $query['advertiser_id'] = $advertiserId;
        } elseif ($mode === 'library_only' && $libraryId !== null && $libraryId !== '') {
            $query['library_id'] = $libraryId;
        }

        if (!$isSandbox) {
            $query['lead_source'] = 'INSTANT_FORM';
            $query['page'] = $page;
            $query['page_size'] = $pageSize;
        }

        return array_filter($query, fn ($v) => $v !== null && $v !== '');
    }

    private function fetchLeadGetFirstPage(
        string $path,
        #[\SensitiveParameter] string $accessToken,
        string $advertiserId,
        ?string $libraryId,
        string $pageId,
        ?string $region,
        bool $isSandbox,
        int $pageSize
    ): array {
        $modes = ($libraryId !== null && $libraryId !== '' && !$isSandbox)
            ? ['both', 'advertiser_only', 'library_only']
            : ['both'];

        $attempts = [];
        $fallbackSuccess = null;
        $lastResult = null;

        foreach ($modes as $mode) {
            $query = $this->buildLeadGetQuery($advertiserId, $libraryId, $pageId, $mode, $isSandbox, 1, $pageSize);
            $response = $this->leadHttpGet($path, $accessToken, $query, $region);
            $isOk = $response->successful() && $response->json('code') === 0;
            $leads = $isOk ? (array) ($response->json('data.list') ?? $response->json('data.leads') ?? []) : [];
            $pageInfo = (array) ($response->json('data.page_info') ?? []);

            $entry = [
                'endpoint' => $path,
                'advertiser_id' => $query['advertiser_id'] ?? null,
                'form_id' => $pageId,
                'library_id' => $query['library_id'] ?? null,
                'query_mode' => $mode,
                'region' => $region,
                'http_status' => $response->status(),
                'tiktok_code' => $response->json('code'),
                'tiktok_message' => $response->json('message'),
                'record_count' => count($leads),
                'pagination' => $pageInfo ?: ['page' => 1, 'page_size' => $isSandbox ? null : $pageSize],
            ];
            $attempts[] = $entry;
            $this->logLeadApiCall($path, $entry);

            $result = [
                'mode' => $mode,
                'response' => $response,
                'leads' => $leads,
                'page_info' => $pageInfo,
                'attempts' => $attempts,
            ];
            $lastResult = $result;

            if ($response->status() === 429) {
                return $result;
            }

            if ($isOk) {
                if (!empty($leads)) {
                    return $result;
                }
                if ($fallbackSuccess === null) {
                    $fallbackSuccess = $result;
                }
            }
        }

        if ($fallbackSuccess !== null) {
            $fallbackSuccess['attempts'] = $attempts;
            return $fallbackSuccess;
        }

        return $lastResult;
    }

    private function syncLeadsViaTask(int $tenantId, TikTokLeadForm $form, ?string $region): ?array
    {
        try {
            $task = $this->createLeadTask(
                $tenantId,
                (int) $form->tiktok_business_connection_id,
                (string) $form->advertiser_id,
                (string) $form->page_id,
                ['region' => $region]
            );
            $taskId = (string) ($task['task_id'] ?? $task['id'] ?? '');
            if ($taskId === '') {
                return null;
            }

            $status = strtoupper((string) ($task['status'] ?? ''));
            $statusEndpointSupported = true;
            for ($attempt = 0; $attempt < 6; $attempt++) {
                if (in_array($status, ['SUCCEED', 'SUCCESS'], true)) {
                    break;
                }
                if (in_array($status, ['FAILED', 'FAIL', 'ERROR'], true)) {
                    return null;
                }
                if ($attempt > 0) {
                    sleep(1);
                }
                if ($statusEndpointSupported) {
                    try {
                        $statusData = $this->getLeadTaskStatus(
                            $tenantId,
                            (int) $form->tiktok_business_connection_id,
                            (string) $form->advertiser_id,
                            $taskId,
                            $region
                        );
                        $status = strtoupper((string) ($statusData['status'] ?? ''));
                        continue;
                    } catch (RuntimeException) {
                        $statusEndpointSupported = false;
                    }
                }

                // Some TikTok v1.3 environments return 405 on GET /page/lead/task/; poll download endpoint directly
                try {
                    $res = $this->downloadLeadTask($tenantId, $form->id, $taskId);
                    $form->update(['last_synced_at' => now()]);
                    return [
                        'created' => (int) ($res['created'] ?? 0),
                        'duplicates' => (int) ($res['duplicates'] ?? 0),
                        'total' => (int) ($res['total'] ?? 0),
                    ];
                } catch (RuntimeException) {
                    // Retry on next attempt if task is still generating
                }
            }

            if (!in_array($status, ['SUCCEED', 'SUCCESS'], true)) {
                return null;
            }

            $res = $this->downloadLeadTask($tenantId, $form->id, $taskId);
            $form->update(['last_synced_at' => now()]);

            return [
                'created' => (int) ($res['created'] ?? 0),
                'duplicates' => (int) ($res['duplicates'] ?? 0),
                'total' => (int) ($res['total'] ?? 0),
            ];
        } catch (RuntimeException) {
            return null;
        }
    }

    private function resolveLeadRegionFromCountry(?string $country): ?string
    {
        $c = strtoupper(trim((string) $country));
        if ($c === '') {
            return null;
        }
        $euCountries = [
            'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IS',
            'IE', 'IT', 'LV', 'LI', 'LT', 'LU', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'SK', 'SI',
            'ES', 'SE', 'GB', 'UK', 'CH',
        ];
        if (in_array($c, $euCountries, true)) {
            return 'EU';
        }
        if ($c === 'US') {
            return 'US';
        }
        return null;
    }

    private function leadHttpGet(string $path, #[\SensitiveParameter] string $accessToken, array $query, ?string $region = null): \Illuminate\Http\Client\Response
    {
        $headers = ['Access-Token' => $accessToken];
        if ($region) {
            $headers['x-lead-region'] = $region;
        }

        return Http::acceptJson()
            ->withOptions(['allow_redirects' => false])
            ->timeout(15)
            ->retry(2, 300, fn ($e) => $e instanceof \Illuminate\Http\Client\ConnectionException, throw: false)
            ->withHeaders($headers)
            ->get(self::BUSINESS_API . $path, $query);
    }

    private function logLeadApiCall(string $endpoint, array $context): void
    {
        Log::info('[TikTokLeadGen] API request', array_filter([
            'endpoint' => $endpoint,
            'advertiser_id' => $context['advertiser_id'] ?? null,
            'form_id' => $context['form_id'] ?? null,
            'library_id' => $context['library_id'] ?? null,
            'region' => $context['region'] ?? null,
            'http_status' => $context['http_status'] ?? null,
            'tiktok_code' => $context['tiktok_code'] ?? null,
            'tiktok_message' => $context['tiktok_message'] ?? null,
            'record_count' => $context['record_count'] ?? 0,
            'pagination' => $context['pagination'] ?? null,
        ], fn ($v) => $v !== null && $v !== ''));
    }
}
