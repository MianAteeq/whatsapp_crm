<?php

namespace App\Services\Builder;

use App\Models\BuilderForm;
use App\Models\BuilderPage;
use App\Models\BuilderSubmission;
use App\Models\Contact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Exception;

class SubmissionService
{
    public function __construct(
        protected CrmLeadSyncService $crmSync
    ) {}

    /**
     * Get paginated submissions for a tenant
     */
    public function getSubmissions(int $tenantId, array $filters = [])
    {
        $query = BuilderSubmission::forTenant($tenantId)
            ->with(['form:id,title,slug,form_type', 'page:id,title,slug', 'contact:id,name,email,phone']);

        $testMode = $filters['test_mode'] ?? 'exclude';
        if ($testMode === 'only') {
            $query->where('is_test', true);
        } elseif ($testMode !== 'all') {
            $query->where('is_test', false);
        }

        if (!empty($filters['form_id']) && $filters['form_id'] !== 'all') {
            $query->where('form_id', $filters['form_id']);
        }

        if (!empty($filters['page_id']) && $filters['page_id'] !== 'all') {
            $query->where('page_id', $filters['page_id']);
        }

        if (!empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('data', 'like', "%{$search}%")
                  ->orWhereHas('contact', function ($cq) use ($search) {
                      $cq->where('name', 'like', "%{$search}%")
                         ->orWhere('email', 'like', "%{$search}%")
                         ->orWhere('phone', 'like', "%{$search}%");
                  });
            });
        }

        if (!empty($filters['date_from'])) {
            $query->where('created_at', '>=', $filters['date_from'] . ' 00:00:00');
        }

        if (!empty($filters['date_to'])) {
            $query->where('created_at', '<=', $filters['date_to'] . ' 23:59:59');
        }

        return $query->latest()->paginate($filters['per_page'] ?? 15);
    }

    /**
     * Process public submission from landing page or standalone form
     */
    public function processPublicSubmission(
        string $formSlug,
        array $submittedData,
        ?string $pageSlug = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?string $referer = null,
        array $utmParams = [],
        bool $isTest = false
    ): array {
        // 1. Resolve Form and/or Page (never substitute a default form)
        $form = null;
        $page = null;

        if (!empty($pageSlug)) {
            $page = BuilderPage::where('slug', $pageSlug)->first();
        }

        if (!empty($submittedData['form_id'])) {
            $formQuery = BuilderForm::query();
            if ($page) {
                $formQuery->where('tenant_id', $page->tenant_id);
            }
            $form = $formQuery->find((int) $submittedData['form_id']);
        }

        if (!$form) {
            $form = BuilderForm::where('slug', $formSlug)->first();
        }

        if (!$form && is_numeric($formSlug)) {
            $form = BuilderForm::find((int) $formSlug);
        }

        // If $formSlug is a page slug, resolve its explicitly connected form from sections or relation
        if (!$form) {
            $candidatePage = $page ?: BuilderPage::where('slug', $formSlug)->first();
            if ($candidatePage) {
                $page = $candidatePage;
                $pageSlug = $page->slug;

                $sectionFormId = collect($page->sections ?? [])
                    ->filter(fn($sec) => ($sec['type'] ?? '') === 'contact_form' && !empty($sec['visible']) && !empty($sec['content']['form_id']))
                    ->pluck('content.form_id')
                    ->first();

                if ($sectionFormId) {
                    $form = BuilderForm::where('tenant_id', $page->tenant_id)->find((int) $sectionFormId);
                }

                if (!$form) {
                    $form = $page->forms()->first();
                }
            }
        }

        if (!$form) {
            throw new Exception("Connected form not found or is currently unavailable.");
        }

        if (!$page && $form->page_id) {
            $page = $form->page;
        }

        $isTest = $isTest || !empty($form->settings['test_mode']);

        if (!$isTest && $form->status !== BuilderForm::STATUS_PUBLISHED) {
            throw new Exception("This form is currently unpublished.");
        }

        // 3. Spam Detection & Honeypot Check
        // If hidden honeypot field is filled, silently discard spam
        if (!empty($submittedData['_hp_name']) || !empty($submittedData['website_hp'])) {
            Log::warning("[SubmissionService] Honeypot triggered for form {$formSlug} from IP {$ipAddress}");
            return [
                'success' => true,
                'message' => $form->settings['thank_you_message'] ?? 'Thank you for your submission.',
                'redirect_url' => $form->settings['redirect_url'] ?? null,
            ];
        }

        // Rate limiting check: 15 submissions per 5 minutes per IP
        $throttleKey = 'builder-sub:' . ($ipAddress ?: 'guest');
        if (RateLimiter::tooManyAttempts($throttleKey, 15)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            throw new Exception("Too many submissions. Please wait {$seconds} seconds before trying again.");
        }
        RateLimiter::hit($throttleKey, 300);

        // 4. Sanitize Input Data (strip tags, remove honeypot & internal keys)
        $cleanData = [];
        foreach ($submittedData as $key => $val) {
            if (str_starts_with($key, '_') || str_ends_with($key, '_hp') || $key === 'form_id') continue;
            if (is_array($val)) {
                $cleanData[$key] = array_values(array_filter(
                    array_map(fn($item) => is_string($item) ? strip_tags(trim($item)) : $item, $val),
                    fn($item) => $item !== '' && $item !== null
                ));
            } elseif (is_string($val)) {
                $cleanData[$key] = strip_tags(trim($val));
            } else {
                $cleanData[$key] = $val;
            }
        }

        // 4b. Validate schema fields (required, conditional visibility, email/phone/options)
        $this->validateSubmittedFields($form, $cleanData);

        // 5. Survey-specific analytics calculation
        $surveyResults = null;
        if ($form->form_type === BuilderForm::TYPE_SURVEY) {
            $surveyResults = $this->calculateSurveyResults($cleanData);
        }

        // Extract UTM parameters if present
        if (empty($utmParams)) {
            foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'] as $utm) {
                if (!empty($submittedData[$utm])) {
                    $utmParams[$utm] = strip_tags($submittedData[$utm]);
                }
            }
        }

        // 6. Separate anonymous surveys from leads & isolate test mode
        $hasContactInfo = $this->crmSync->hasValidContactInfo($form, $cleanData);
        $isSurveyOnly = $form->form_type === BuilderForm::TYPE_SURVEY && !$hasContactInfo;
        $submissionType = $isSurveyOnly ? BuilderSubmission::TYPE_SURVEY : BuilderSubmission::TYPE_LEAD;

        $contact = null;
        if (!$isTest && !$isSurveyOnly) {
            $contact = $this->crmSync->syncSubmissionToContact(
                $form->tenant_id,
                $form,
                $cleanData,
                $page,
                [
                    'ip_address' => $ipAddress,
                    'referer' => $referer,
                    'utm_params' => $utmParams,
                ]
            );
        }

        $status = $isTest
            ? BuilderSubmission::STATUS_TEST
            : ($contact ? BuilderSubmission::STATUS_CONTACT_CREATED : BuilderSubmission::STATUS_NEW);

        // 7. Store Submission Record
        $submission = BuilderSubmission::create([
            'tenant_id' => $form->tenant_id,
            'form_id' => $form->id,
            'page_id' => $page?->id,
            'contact_id' => $contact?->id,
            'submission_type' => $submissionType,
            'is_test' => $isTest,
            'data' => $cleanData,
            'survey_results' => $surveyResults,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
            'referer' => $referer,
            'utm_params' => !empty($utmParams) ? $utmParams : null,
            'status' => $status,
        ]);

        // 8. Increment live counters & dispatch chosen workflow once (only when NOT in test mode)
        if (!$isTest) {
            $form->increment('submission_count');
            if ($page) {
                $page->increment('submission_count');
            }

            if ($contact && $submission->workflow_dispatched_at === null) {
                $this->dispatchLeadWorkflowOnce($form, $submission, $contact, $page);
            }
        }

        return [
            'success' => true,
            'is_test' => $isTest,
            'submission_type' => $submissionType,
            'thank_you_message' => $form->settings['thank_you_message'] ?? 'Thank you! Your submission has been received.',
            'message' => $form->settings['thank_you_message'] ?? 'Thank you! Your submission has been received.',
            'redirect_url' => $isTest ? null : ($form->settings['redirect_url'] ?? null),
            'submission_id' => $submission->id,
        ];
    }

    /**
     * Validate submitted values against the form schema, respecting conditional rules
     */
    protected function validateSubmittedFields(BuilderForm $form, array $cleanData): void
    {
        $steps = $form->schema['steps'] ?? [];
        if (empty($steps) && !empty($form->schema['fields'])) {
            $steps = [['fields' => $form->schema['fields']]];
        }

        $allFields = [];
        foreach ($steps as $step) {
            foreach ($step['fields'] ?? [] as $field) {
                $allFields[] = $field;
            }
        }

        $fieldsById = [];
        foreach ($allFields as $field) {
            if (!empty($field['id'])) {
                $fieldsById[$field['id']] = $field;
            }
        }

        foreach ($allFields as $field) {
            if (!$this->isFieldVisible($field, $fieldsById, $cleanData)) {
                continue;
            }

            $name = $field['name'] ?? null;
            if (!$name) continue;

            $label = $field['label'] ?? $name;
            $val = $cleanData[$name] ?? null;
            $isEmpty = is_null($val)
                || (is_string($val) && trim($val) === '')
                || (is_array($val) && count($val) === 0);

            if (!empty($field['required']) && $isEmpty) {
                throw new Exception("The field \"{$label}\" is required.");
            }

            if ($isEmpty) continue;

            $type = $field['type'] ?? 'text';
            if ($type === 'email' && filter_var((string) $val, FILTER_VALIDATE_EMAIL) === false) {
                throw new Exception("Please enter a valid email address for \"{$label}\".");
            }

            if ($type === 'phone') {
                $digits = preg_replace('/\D+/', '', (string) $val);
                if (strlen($digits) < 7) {
                    throw new Exception("Please enter a valid phone number for \"{$label}\".");
                }
            }
        }
    }

    protected function isFieldVisible(array $field, array $fieldsById, array $data): bool
    {
        $rule = $field['conditional_rule'] ?? null;
        if (empty($rule) || empty($rule['field_id'])) {
            return true;
        }

        $targetField = $fieldsById[$rule['field_id']] ?? null;
        if (!$targetField || empty($targetField['name'])) {
            return true;
        }

        $rawVal = $data[$targetField['name']] ?? '';
        $actual = is_array($rawVal) ? implode(',', $rawVal) : (string) $rawVal;
        $expected = (string) ($rule['value'] ?? '');
        $op = $rule['operator'] ?? 'equals';

        return match ($op) {
            'not_equals' => mb_strtolower(trim($actual)) !== mb_strtolower(trim($expected)),
            'contains' => str_contains(mb_strtolower($actual), mb_strtolower($expected)),
            default => mb_strtolower(trim($actual)) === mb_strtolower(trim($expected)),
        };
    }

    /**
     * Dispatch the configured follow-up workflow at most once per valid lead submission
     */
    protected function dispatchLeadWorkflowOnce(
        BuilderForm $form,
        BuilderSubmission $submission,
        Contact $contact,
        ?BuilderPage $page
    ): void {
        try {
            $workflowId = $form->crm_mapping['workflow_id'] ?? null;
            $sourcePayload = [
                'contact' => $contact,
                'submission_id' => $submission->id,
                'form_id' => $form->id,
                'form_title' => $form->title,
                'page_id' => $page?->id,
                'page_title' => $page?->title,
                'source' => 'Page & Form Builder: ' . ($form->title ?: 'Form'),
                'data' => $submission->data,
            ];

            if (!empty($workflowId)) {
                $workflow = \App\Models\AutomationWorkflow::where('tenant_id', $form->tenant_id)
                    ->where('status', 'active')
                    ->find((int) $workflowId);
                if ($workflow && ($version = $workflow->activeVersion())) {
                    $execution = \App\Models\AutomationExecution::create([
                        'workflow_id' => $workflow->id,
                        'workflow_version_id' => $version->id,
                        'contact_id' => $contact->id,
                        'status' => 'running',
                        'context_data' => [
                            'submission_id' => $submission->id,
                            'form_id' => $form->id,
                            'form_title' => $form->title,
                            'page_id' => $page?->id,
                            'page_title' => $page?->title,
                            'source' => $sourcePayload['source'],
                        ],
                    ]);
                    \App\Jobs\ExecuteWorkflowJob::dispatch($execution->id);
                }
            } else {
                \App\Services\Workflow\WorkflowTriggerManager::dispatchEvent('form_submitted', $form->tenant_id, $sourcePayload);
            }

            $submission->update(['workflow_dispatched_at' => now()]);
        } catch (\Throwable $e) {
            Log::warning('[SubmissionService] Workflow dispatch skipped/failed: ' . $e->getMessage());
        }
    }

    /**
     * Compute survey scores, ratings, and analytics
     */
    protected function calculateSurveyResults(array $data): array
    {
        $ratings = [];
        $totalRating = 0;
        $ratingCount = 0;

        foreach ($data as $key => $val) {
            if (str_contains($key, 'rating') || str_contains($key, 'satisfaction') || str_contains($key, 'nps')) {
                if (is_numeric($val)) {
                    $score = (float) $val;
                    $ratings[$key] = $score;
                    $totalRating += $score;
                    $ratingCount++;
                }
            }
        }

        return [
            'ratings' => $ratings,
            'average_rating' => $ratingCount > 0 ? round($totalRating / $ratingCount, 2) : null,
            'fields_answered' => count($data),
            'completed_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Generate CSV export string for a tenant's submissions
     */
    public function exportSubmissionsCsv(int $tenantId, array $filters = []): string
    {
        $query = BuilderSubmission::forTenant($tenantId)
            ->with(['form:id,title,form_type', 'page:id,title', 'contact:id,name,email,phone']);

        $testMode = $filters['test_mode'] ?? 'exclude';
        if ($testMode === 'only') {
            $query->where('is_test', true);
        } elseif ($testMode !== 'all') {
            $query->where('is_test', false);
        }

        if (!empty($filters['form_id']) && $filters['form_id'] !== 'all') {
            $query->where('form_id', $filters['form_id']);
        }

        $submissions = $query->latest()->take(2000)->get();

        $output = fopen('php://temp', 'r+');

        // CSV Header
        fputcsv($output, [
            'Submission ID',
            'Type',
            'Test Mode',
            'Status',
            'Form Title',
            'Form Type',
            'Source Page',
            'Contact Name',
            'Contact Email',
            'Contact Phone',
            'Submission Date',
            'IP Address',
            'Submitted Data (JSON)',
        ]);

        foreach ($submissions as $sub) {
            fputcsv($output, [
                $sub->id,
                $sub->submission_type ?? 'lead',
                $sub->is_test ? 'Yes' : 'No',
                $sub->status,
                $sub->form?->title ?? 'N/A',
                $sub->form?->form_type ?? 'N/A',
                $sub->page?->title ?? 'Standalone Form',
                $sub->contact?->name ?? 'N/A',
                $sub->contact?->email ?? 'N/A',
                $sub->contact?->phone ?? 'N/A',
                $sub->created_at->toDateTimeString(),
                $sub->ip_address ?? 'N/A',
                json_encode($sub->data),
            ]);
        }

        rewind($output);
        $csvContent = stream_get_contents($output);
        fclose($output);

        return $csvContent;
    }

    /**
     * Compute high-level dashboard metrics for the tenant
     */
    public function getDashboardMetrics(int $tenantId): array
    {
        $totalPages = BuilderPage::forTenant($tenantId)->count();
        $publishedPages = BuilderPage::forTenant($tenantId)->where('status', BuilderPage::STATUS_PUBLISHED)->count();

        $totalForms = BuilderForm::forTenant($tenantId)->count();
        $publishedForms = BuilderForm::forTenant($tenantId)->where('status', BuilderForm::STATUS_PUBLISHED)->count();

        $totalSubmissions = BuilderSubmission::forTenant($tenantId)->where('is_test', false)->count();

        // Total leads generated (live submissions linked to a contact)
        $leadsGenerated = BuilderSubmission::forTenant($tenantId)
            ->where('is_test', false)
            ->whereNotNull('contact_id')
            ->distinct('contact_id')
            ->count('contact_id');

        // Total page views across published assets
        $totalPageViews = BuilderPage::forTenant($tenantId)->sum('view_count');
        $totalFormViews = BuilderForm::forTenant($tenantId)->sum('view_count');
        $totalTraffic = $totalPageViews + $totalFormViews;

        $conversionRate = $totalTraffic > 0 
            ? round(($totalSubmissions / $totalTraffic) * 100, 2) 
            : 0;

        // Recent activity feed (latest 5 live submissions and latest 5 updated pages)
        $recentSubmissions = BuilderSubmission::forTenant($tenantId)
            ->where('is_test', false)
            ->with(['form:id,title,form_type', 'contact:id,name,email'])
            ->latest()
            ->take(5)
            ->get();

        $recentPages = BuilderPage::forTenant($tenantId)
            ->select(['id', 'title', 'slug', 'status', 'view_count', 'submission_count', 'updated_at'])
            ->latest('updated_at')
            ->take(5)
            ->get();

        return [
            'total_pages' => $totalPages,
            'published_pages' => $publishedPages,
            'total_forms' => $totalForms,
            'published_forms' => $publishedForms,
            'total_submissions' => $totalSubmissions,
            'leads_generated' => $leadsGenerated,
            'total_views' => $totalTraffic,
            'conversion_rate' => $conversionRate,
            'recent_submissions' => $recentSubmissions,
            'recent_pages' => $recentPages,
        ];
    }
}

