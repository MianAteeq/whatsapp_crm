<?php

namespace App\Services\Social;

use App\Models\Contact;
use App\Models\SnapchatConnection;
use App\Models\SnapchatLeadForm;
use App\Models\SnapchatLeadSubmission;
use App\Models\Tag;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Snapchat Lead Ads integration.
 *
 * Verified against https://developers.snap.com/marketing-api/Ads-API/lead-generation-ads:
 *  - Lead Generation Forms are readable: GET /v1/adaccounts/{ad_account_id}/lead_generation_forms
 *  - Lead submissions have NO documented pull endpoint. Leads only arrive through a
 *    "public_webhook" integration registered per form, signed with HMAC-SHA256.
 *
 * This service therefore never polls for leads and never fabricates lead data.
 * Contact de-duplication mirrors MetaLeadAdsService so both channels behave identically.
 */
class SnapchatLeadAdsService
{
    private const API = 'https://adsapi.snapchat.com/v1';
    private const MAX_FORM_PAGES = 5;

    public function __construct(
        protected SnapchatOAuth $oauth
    ) {}

    /**
     * Read-only capability probe for a tenant's connected Snapchat accounts.
     */
    public function capabilityReport(int $tenantId): array
    {
        return SnapchatConnection::where('tenant_id', $tenantId)->get()
            ->map(function (SnapchatConnection $connection) use ($tenantId) {
                $report = [
                    'connection_id' => $connection->id,
                    'account_id' => $connection->account_id,
                    'name' => $connection->name,
                    'status' => $connection->status,
                    'token_expires_at' => $connection->expires_at?->toIso8601String(),
                    'token_state' => !$connection->access_token ? 'missing'
                        : ($connection->expires_at && $connection->expires_at->isPast() ? 'expired' : 'valid'),
                    'organizations' => [],
                    'ad_accounts' => [],
                    'lead_forms' => SnapchatLeadForm::where('tenant_id', $tenantId)
                        ->where('snapchat_connection_id', $connection->id)
                        ->count(),
                    // Snapchat documents no lead pull endpoint; delivery is webhook only.
                    'lead_retrieval' => 'webhook_only',
                    'lead_form_readable' => false,
                    'error' => null,
                ];

                if ($connection->status !== 'connected' || !$connection->access_token) {
                    $report['error'] = 'reconnect_required';
                    return $report;
                }

                try {
                    $report['organizations'] = array_map(
                        fn (array $org) => ['id' => $org['id'] ?? null, 'name' => $org['name'] ?? null],
                        $this->organizations($connection)
                    );
                    $report['ad_accounts'] = array_map(
                        fn (array $account) => [
                            'id' => $account['id'] ?? null,
                            'name' => $account['name'] ?? null,
                            'status' => $account['status'] ?? null,
                        ],
                        $this->adAccounts($connection)
                    );
                    $report['lead_form_readable'] = true;
                } catch (RuntimeException $error) {
                    $report['error'] = $this->classify($error);
                }

                return $report;
            })->all();
    }

    /**
     * Pull lead generation forms for one connection and persist them tenant-scoped.
     * The forms endpoint is not paginated (Snap docs), so one call per ad account is expected.
     */
    public function syncForms(int $tenantId, int $connectionId): array
    {
        $connection = SnapchatConnection::where('tenant_id', $tenantId)->findOrFail($connectionId);
        if ($connection->status !== 'connected' || !$connection->access_token) {
            throw new RuntimeException('Snapchat connection must be reconnected before syncing forms.', 409);
        }

        $created = 0;
        $updated = 0;
        $adAccounts = $this->adAccounts($connection);

        foreach ($adAccounts as $adAccount) {
            $adAccountId = (string) ($adAccount['id'] ?? '');
            if ($adAccountId === '') {
                continue;
            }

            foreach ($this->formsFor($connection, $adAccountId) as $remote) {
                $formId = (string) ($remote['id'] ?? '');
                if ($formId === '') {
                    continue;
                }

                $attributes = [
                    'snapchat_connection_id' => $connection->id,
                    'ad_account_id' => $adAccountId,
                    'name' => mb_substr((string) ($remote['name'] ?? "Lead Form #{$formId}"), 0, 255),
                    'title' => mb_substr((string) ($remote['title'] ?? ''), 0, 255) ?: null,
                    'description' => $remote['description'] ?? null,
                    'privacy_policy_url' => $remote['privacy_policy_url'] ?? null,
                    'strategy_type' => $remote['strategy_type'] ?? null,
                    'form_fields' => is_array($remote['form_fields'] ?? null) ? $remote['form_fields'] : [],
                    'last_synced_at' => now(),
                ];

                $form = SnapchatLeadForm::where('tenant_id', $tenantId)->where('form_id', $formId)->first();
                if ($form) {
                    $form->update($attributes);
                    $updated++;
                    continue;
                }

                SnapchatLeadForm::create($attributes + [
                    'tenant_id' => $tenantId,
                    'form_id' => $formId,
                    'crm_mapping' => $this->generateDefaultFieldMapping($attributes['form_fields']),
                    'rules' => [
                        'duplicate_strategy' => 'update',
                        'auto_tags' => ['Snapchat Lead', 'Lead Ads'],
                        'assigned_user_id' => null,
                        'pipeline_id' => null,
                        'stage_id' => null,
                    ],
                    'is_active' => true,
                    'auto_sync' => true,
                ]);
                $created++;
            }
        }

        return ['created' => $created, 'updated' => $updated, 'ad_accounts' => count($adAccounts)];
    }

    /**
     * Register (or replace) the public webhook integration for a form.
     * Snap allows one webhook integration per form.
     */
    public function registerWebhook(SnapchatLeadForm $form, string $webhookUrl): SnapchatLeadForm
    {
        $connection = $form->connection;
        if (!$connection || $connection->status !== 'connected' || !$connection->access_token) {
            throw new RuntimeException('Snapchat connection must be reconnected before registering a webhook.', 409);
        }

        if ($form->webhook_integration_id) {
            $this->deleteWebhook($form);
        }

        $response = $this->call($connection, 'POST', '/lead_gen/integrations/public_webhook', [
            'webhook_integrations' => [[
                'form_id' => $form->form_id,
                'webhook_url' => $webhookUrl,
            ]],
        ]);

        $integration = $response['webhookIntegrations'][0]['webhookIntegration'] ?? null;
        if (!is_array($integration) || empty($integration['integrationId']) || empty($integration['hmacSecret'])) {
            throw new RuntimeException('Snapchat did not return a webhook integration for this form.', 502);
        }

        $form->update([
            'webhook_integration_id' => mb_substr((string) $integration['integrationId'], 0, 100),
            'webhook_hmac_secret' => (string) $integration['hmacSecret'],
            'webhook_url' => $webhookUrl,
            'webhook_registered_at' => now(),
        ]);

        return $form;
    }

    public function deleteWebhook(SnapchatLeadForm $form): void
    {
        $connection = $form->connection;
        if (!$connection || !$form->webhook_integration_id) {
            return;
        }

        $this->call($connection, 'DELETE', '/lead_gen/integrations/' . $form->webhook_integration_id);

        $form->update([
            'webhook_integration_id' => null,
            'webhook_hmac_secret' => null,
            'webhook_url' => null,
            'webhook_registered_at' => null,
        ]);
    }

    /**
     * Validate Snap's HMAC-SHA256 webhook signature: HMAC("{t}.{raw body}") as hex.
     */
    public function verifySignature(string $rawBody, ?string $timestamp, ?string $signature, string $secret): bool
    {
        if ($rawBody === '' || !$timestamp || !$signature || $secret === '') {
            return false;
        }

        if (!preg_match('/^[0-9]{1,13}$/D', $timestamp)) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);

        return hash_equals($expected, strtolower(trim($signature)));
    }

    /**
     * Resolve the local form owning an inbound payload without trusting the payload for tenancy.
     */
    public function resolveForm(array $payload): ?SnapchatLeadForm
    {
        $formId = trim((string) ($payload['form_id'] ?? ''));
        if ($formId === '') {
            return null;
        }

        $query = SnapchatLeadForm::where('form_id', $formId);
        $adAccountId = trim((string) ($payload['ad_account_id'] ?? ''));
        if ($adAccountId !== '') {
            $query->where('ad_account_id', $adAccountId);
        }

        return $query->first();
    }

    /**
     * Persist a delivered lead as a submission and (optionally) a CRM contact.
     */
    public function handleInboundLead(array $payload): ?SnapchatLeadSubmission
    {
        $leadId = trim((string) ($payload['lead_id'] ?? ''));
        $form = $this->resolveForm($payload);

        if ($leadId === '' || !$form) {
            Log::warning('[SnapchatLeadAds] Ignoring webhook with unknown form or missing lead_id.', [
                'form_id' => $payload['form_id'] ?? null,
                'lead_id' => $payload['lead_id'] ?? null,
            ]);
            return null;
        }

        // Tenancy always comes from the stored form, never from the webhook body.
        $tenantId = (int) $form->tenant_id;

        $existing = SnapchatLeadSubmission::where('tenant_id', $tenantId)
            ->where('lead_id', $leadId)
            ->first();
        if ($existing) {
            Log::info("[SnapchatLeadAds] Lead {$leadId} already ingested. Skipping duplicate delivery.");
            return $existing;
        }

        $mappedData = $this->mapPayloadToContact($payload, $form->crm_mapping ?? []);
        $shouldSync = $form->is_active && $form->auto_sync;

        return DB::transaction(function () use ($payload, $form, $tenantId, $leadId, $mappedData, $shouldSync) {
            $submission = SnapchatLeadSubmission::create([
                'tenant_id' => $tenantId,
                'snapchat_lead_form_id' => $form->id,
                'lead_id' => mb_substr($leadId, 0, 100),
                'form_id' => mb_substr((string) $form->form_id, 0, 100),
                'ad_account_id' => $payload['ad_account_id'] ?? $form->ad_account_id,
                'campaign_id' => $payload['campaign_id'] ?? null,
                'campaign_name' => $payload['campaign_name'] ?? null,
                'ad_squad_id' => $payload['ad_squad_id'] ?? null,
                'ad_squad_name' => $payload['ad_squad_name'] ?? null,
                'ad_id' => $payload['ad_id'] ?? null,
                'ad_name' => $payload['ad_name'] ?? null,
                'platform' => 'snapchat',
                'raw_payload' => $payload,
                'mapped_data' => $mappedData,
                'sync_status' => SnapchatLeadSubmission::STATUS_PENDING,
                'submitted_at' => $this->submittedAt($payload['create_time'] ?? null) ?? now(),
            ]);

            if (!$shouldSync) {
                Log::info("[SnapchatLeadAds] Form {$form->form_id} sync is paused. Submission stored as pending.");
                return $submission;
            }

            $rules = $form->rules ?? [];
            $contact = $this->syncToCrmContact(
                $tenantId,
                $mappedData,
                (string) ($rules['duplicate_strategy'] ?? 'update'),
                $form,
                $payload
            );

            if (!$contact) {
                $submission->update([
                    'sync_status' => SnapchatLeadSubmission::STATUS_FAILED,
                    'error_message' => 'CRM Contact creation failed during field mapping.',
                ]);
                return $submission;
            }

            $autoTags = is_array($rules['auto_tags'] ?? null) ? $rules['auto_tags'] : ['Snapchat Lead'];
            $autoTags[] = "Form: {$form->name}";
            $this->attachTagsToContact($contact, $autoTags);

            $submission->update([
                'crm_contact_id' => $contact->id,
                'sync_status' => SnapchatLeadSubmission::STATUS_SYNCED,
                'synced_at' => now(),
            ]);

            $form->increment('submissions_count');
            $form->update(['last_synced_at' => now()]);

            // contact_created automations are dispatched by ContactObserver; triggering here would double-fire them.
            Log::info("[SnapchatLeadAds] Synced lead {$leadId} to Contact #{$contact->id}");

            return $submission;
        });
    }

    /**
     * Map a flat Snapchat lead payload onto Contact columns.
     */
    public function mapPayloadToContact(array $payload, array $crmMapping): array
    {
        $contact = [];

        foreach ($crmMapping as $payloadKey => $column) {
            if (!empty($column) && isset($payload[$payloadKey]) && $payload[$payloadKey] !== '') {
                $contact[$column] = $payload[$payloadKey];
            }
        }

        $heuristics = [
            'first_name' => ['first_name'],
            'last_name' => ['last_name'],
            'email' => ['email'],
            'phone' => ['phone_number'],
            'company' => ['company_name'],
            'job_title' => ['job_title'],
            'address' => ['address_line_1', 'address_line_2', 'address_level_1', 'address_level_2', 'postal_code'],
        ];

        foreach ($heuristics as $column => $candidates) {
            if (!empty($contact[$column])) {
                continue;
            }
            foreach ($candidates as $candidate) {
                if (!empty($payload[$candidate])) {
                    $contact[$column] = $payload[$candidate];
                    break;
                }
            }
        }

        if (empty($contact['name'])) {
            if (!empty($contact['first_name']) || !empty($contact['last_name'])) {
                $contact['name'] = trim(($contact['first_name'] ?? '') . ' ' . ($contact['last_name'] ?? ''));
            } elseif (!empty($contact['email'])) {
                $contact['name'] = explode('@', (string) $contact['email'])[0];
            } elseif (!empty($contact['phone'])) {
                $contact['name'] = 'Lead ' . substr((string) $contact['phone'], -4);
            } else {
                // Deterministic placeholder keeps re-processing idempotent.
                $contact['name'] = 'Snapchat Lead';
            }
        }

        if (empty($contact['phone'])) {
            $contact['phone'] = 'N/A';
        }

        return $contact;
    }

    /**
     * Snap custom fields carry no key names, so index them for user-visible mapping.
     */
    protected function generateDefaultFieldMapping(array $formFields): array
    {
        $mapping = [];
        $custom = 0;

        foreach ($formFields as $field) {
            $type = strtoupper((string) ($field['type'] ?? ''));
            if ($type === 'CUSTOM') {
                $custom++;
                $mapping["custom_field_{$custom}"] = null;
                continue;
            }

            $column = match ($type) {
                'FIRST_NAME' => 'first_name',
                'LAST_NAME' => 'last_name',
                'EMAIL' => 'email',
                'PHONE_NUMBER' => 'phone',
                'COMPANY_NAME' => 'company',
                'JOB_TITLE' => 'job_title',
                'ADDRESS' => 'address',
                default => null,
            };

            if ($column) {
                $mapping[$this->payloadKeyFor($type)] = $column;
            }
        }

        return array_filter($mapping, fn ($value) => $value !== null);
    }

    protected function payloadKeyFor(string $type): string
    {
        return match ($type) {
            'FIRST_NAME' => 'first_name',
            'LAST_NAME' => 'last_name',
            'EMAIL' => 'email',
            'PHONE_NUMBER' => 'phone_number',
            'COMPANY_NAME' => 'company_name',
            'JOB_TITLE' => 'job_title',
            'ADDRESS' => 'address_line_1',
            'POSTAL_CODE' => 'postal_code',
            'BIRTHDAY_DATE' => 'birthday',
            default => strtolower($type),
        };
    }

    protected function syncToCrmContact(
        int $tenantId,
        array $mappedData,
        string $duplicateStrategy,
        SnapchatLeadForm $form,
        array $payload
    ): ?Contact {
        $email = $mappedData['email'] ?? null;
        $phone = $mappedData['phone'] ?? null;

        $existingContact = $duplicateStrategy !== 'create_always'
            ? $this->findExistingContact($tenantId, $email, $phone)
            : null;

        if ($existingContact && $duplicateStrategy === 'skip') {
            Log::info("[SnapchatLeadAds] Skipping existing contact #{$existingContact->id} per skip strategy.");
            return $existingContact;
        }

        $sourceMeta = [
            'lead_id' => $payload['lead_id'] ?? null,
            'form_id' => $payload['form_id'] ?? null,
            'form_name' => $payload['form_name'] ?? $form->name,
            'ad_account_id' => $payload['ad_account_id'] ?? $form->ad_account_id,
            'campaign_id' => $payload['campaign_id'] ?? null,
            'campaign_name' => $payload['campaign_name'] ?? null,
            'ad_squad_id' => $payload['ad_squad_id'] ?? null,
            'ad_id' => $payload['ad_id'] ?? null,
            'raw_fields' => $payload,
        ];

        $attributes = [
            'name' => $mappedData['name'],
            'first_name' => $mappedData['first_name'] ?? null,
            'last_name' => $mappedData['last_name'] ?? null,
            'email' => $email,
            'email_normalized' => $email ? strtolower(trim((string) $email)) : null,
            'phone' => $phone,
            'phone_normalized' => $this->normalizePhone($phone),
            'company' => $mappedData['company'] ?? null,
            'job_title' => $mappedData['job_title'] ?? null,
            'address' => $mappedData['address'] ?? null,
            'contact_type' => 'Lead',
            'status' => 'active',
            'source' => 'Snapchat Lead Ads: ' . $form->name,
            'source_details' => $sourceMeta,
        ];

        if ($existingContact) {
            $details = is_array($existingContact->source_details) ? $existingContact->source_details : [];
            $details['last_snapchat_lead'] = $sourceMeta;
            $attributes['source_details'] = $details;

            $existingContact->update(array_filter($attributes, fn ($value) => !is_null($value)));
            return $existingContact;
        }

        $attributes['tenant_id'] = $tenantId;

        return Contact::create($attributes);
    }

    protected function findExistingContact(int $tenantId, ?string $email, ?string $phone): ?Contact
    {
        if (!empty($email)) {
            $normalized = strtolower(trim((string) $email));
            $found = Contact::where('tenant_id', $tenantId)
                ->where(function ($query) use ($email, $normalized) {
                    $query->where('email', $email)->orWhere('email_normalized', $normalized);
                })
                ->first();
            if ($found) {
                return $found;
            }
        }

        if (!empty($phone) && $phone !== 'N/A') {
            $normalized = $this->normalizePhone($phone);
            if ($normalized) {
                $found = Contact::where('tenant_id', $tenantId)
                    ->where(function ($query) use ($phone, $normalized) {
                        $query->where('phone', $phone)->orWhere('phone_normalized', $normalized);
                    })
                    ->first();
                if ($found) {
                    return $found;
                }
            }
        }

        return null;
    }

    protected function normalizePhone(?string $phone): ?string
    {
        if (empty($phone) || $phone === 'N/A') {
            return null;
        }

        $digits = preg_replace('/[^0-9]/', '', (string) $phone);

        return $digits ?: null;
    }

    protected function attachTagsToContact(Contact $contact, array $tagNames): void
    {
        $tagIds = [];
        foreach (array_unique(array_filter(array_map(fn ($tag) => trim((string) $tag), $tagNames))) as $name) {
            $tagIds[] = Tag::firstOrCreate(['name' => $name])->id;
        }

        if ($tagIds) {
            $contact->tags()->syncWithoutDetaching($tagIds);
        }
    }

    protected function submittedAt(mixed $createTime): ?\DateTimeInterface
    {
        if (!is_numeric($createTime)) {
            return null;
        }

        $milliseconds = (int) $createTime;

        // Snap documents create_time as a millisecond UNIX timestamp.
        return $milliseconds > 0 ? now()->setTimestamp(intdiv($milliseconds, 1000)) : null;
    }

    protected function organizations(SnapchatConnection $connection): array
    {
        $body = $this->call($connection, 'GET', '/me/organizations?limit=50');

        return array_values(array_map(
            fn (array $row) => is_array($row['organization'] ?? null) ? $row['organization'] : [],
            $body['organizations'] ?? []
        ));
    }

    protected function adAccounts(SnapchatConnection $connection): array
    {
        $accounts = [];

        foreach ($this->organizations($connection) as $organization) {
            $organizationId = (string) ($organization['id'] ?? '');
            if ($organizationId === '') {
                continue;
            }

            $body = $this->call($connection, 'GET', "/organizations/{$organizationId}/adaccounts?limit=50");
            foreach ($body['adaccounts'] ?? [] as $row) {
                if (is_array($row['adaccount'] ?? null)) {
                    $accounts[] = $row['adaccount'];
                }
            }
        }

        return $accounts;
    }

    /**
     * GET /v1/adaccounts/{ad_account_id}/lead_generation_forms
     * Not in Snap's paginated-endpoint list, but next_link is honoured defensively.
     */
    protected function formsFor(SnapchatConnection $connection, string $adAccountId): array
    {
        $forms = [];
        $path = "/adaccounts/{$adAccountId}/lead_generation_forms";
        $pages = 0;

        while ($path && $pages < self::MAX_FORM_PAGES) {
            $body = $this->call($connection, 'GET', $path);
            foreach ($body['lead_generation_forms'] ?? [] as $row) {
                if (is_array($row['lead_generation_form'] ?? null)) {
                    $forms[] = $row['lead_generation_form'];
                }
            }

            $next = $body['paging']['next_link'] ?? null;
            $path = is_string($next) && str_starts_with($next, self::API)
                ? substr($next, strlen(self::API))
                : null;
            $pages++;
        }

        return $forms;
    }

    /**
     * Authenticated Ads API call. Returns the decoded body, throws on failure.
     * Provider messages are logged without credentials and never rethrown verbatim.
     */
    protected function call(SnapchatConnection $connection, string $method, string $path, array $body = []): array
    {
        $response = $this->send($connection, $method, $path, $body);

        if ($response['status'] === 401) {
            $this->refreshQuietly($connection);
            $response = $this->send($connection, $method, $path, $body);
        }

        if ($response['status'] >= 400) {
            Log::warning('[SnapchatLeadAds] Ads API call rejected.', [
                'method' => $method,
                'path' => $path,
                'status' => $response['status'],
                'reason' => $response['body']['sub_request_error_reason']
                    ?? $response['body']['error']
                    ?? $response['body']['message']
                    ?? null,
            ]);
            throw new RuntimeException('Snapchat Ads API request failed.', $response['status']);
        }

        return $response['body'];
    }

    protected function send(SnapchatConnection $connection, string $method, string $path, array $body = []): array
    {
        $request = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(15)
            ->withToken((string) $connection->access_token);
        $url = self::API . $path;

        $response = match ($method) {
            'POST' => $request->post($url, $body),
            'DELETE' => $request->delete($url),
            default => $request->get($url),
        };

        $decoded = $response->json();

        return [
            'status' => $response->status(),
            'body' => is_array($decoded) ? $decoded : [],
        ];
    }

    protected function refreshQuietly(SnapchatConnection $connection): void
    {
        try {
            $this->oauth->refresh($connection);
            $connection->refresh();
        } catch (Throwable) {
            // Refresh failures surface as the original 401 to the caller.
        }
    }

    protected function classify(RuntimeException $error): string
    {
        return match ($error->getCode()) {
            401 => 'authentication_failure',
            403 => 'access_denied',
            404 => 'not_found',
            409 => 'reconnect_required',
            429 => 'rate_limited',
            default => 'temporary_failure',
        };
    }
}
