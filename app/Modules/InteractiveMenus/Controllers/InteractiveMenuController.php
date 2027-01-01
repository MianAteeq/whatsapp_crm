<?php

namespace App\Modules\InteractiveMenus\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\InteractiveMenus\Models\InteractiveMenu;
use App\Modules\InteractiveMenus\Models\InteractiveMenuCategory;
use App\Modules\InteractiveMenus\Models\InteractiveMenuLog;
use App\Modules\InteractiveMenus\Models\InteractiveMenuOption;
use App\Modules\InteractiveMenus\Models\InteractiveMenuSection;
use App\Modules\InteractiveMenus\Models\InteractiveMenuSession;
use App\Modules\InteractiveMenus\Services\InteractiveMenuAiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class InteractiveMenuController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $query = InteractiveMenu::forTenant($tenantId)
            ->with(['category:id,name', 'sections.options', 'options'])
            ->withCount('logs');

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('category_id')) {
            $query->where('category_id', (int) $request->input('category_id'));
        }
        if ($request->filled('search')) {
            $s = trim((string) $request->input('search'));
            $query->where(function ($q) use ($s) {
                $q->where('name', 'like', "%{$s}%")
                    ->orWhere('description', 'like', "%{$s}%");
            });
        }

        return response()->json([
            'success' => true,
            'data' => $query->latest('updated_at')->get(),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $menu = InteractiveMenu::forTenant($tenantId)
            ->with(['category:id,name', 'sections.options', 'options'])
            ->findOrFail($id);

        return response()->json(['success' => true, 'data' => $menu]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $validated = $this->validateMenuPayload($request, $tenantId);

        $menu = DB::transaction(function () use ($tenantId, $validated) {
            if (!empty($validated['is_default'])) {
                InteractiveMenu::forTenant($tenantId)->update(['is_default' => false]);
            }

            $menu = InteractiveMenu::create([
                'tenant_id' => $tenantId,
                'category_id' => $validated['category_id'] ?? null,
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'menu_type' => $validated['menu_type'],
                'welcome_message' => $validated['welcome_message'] ?? null,
                'header_text' => $validated['header_text'] ?? null,
                'body_text' => $validated['body_text'],
                'footer_text' => $validated['footer_text'] ?? null,
                'button_label' => $validated['button_label'] ?? 'Select Option',
                'trigger_keywords' => $validated['trigger_keywords'] ?? [],
                'is_default' => (bool) ($validated['is_default'] ?? false),
                'status' => $validated['status'] ?? InteractiveMenu::STATUS_DRAFT,
                'settings' => $validated['settings'] ?? [],
            ]);

            $this->syncSectionsAndOptions($menu, $validated);

            return $menu->load(['category:id,name', 'sections.options', 'options']);
        });

        return response()->json(['success' => true, 'data' => $menu], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $menu = InteractiveMenu::forTenant($tenantId)->findOrFail($id);
        $validated = $this->validateMenuPayload($request, $tenantId);

        $updated = DB::transaction(function () use ($tenantId, $menu, $validated) {
            if (!empty($validated['is_default'])) {
                InteractiveMenu::forTenant($tenantId)->where('id', '!=', $menu->id)->update(['is_default' => false]);
            }

            $menu->update([
                'category_id' => $validated['category_id'] ?? null,
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'menu_type' => $validated['menu_type'],
                'welcome_message' => $validated['welcome_message'] ?? null,
                'header_text' => $validated['header_text'] ?? null,
                'body_text' => $validated['body_text'],
                'footer_text' => $validated['footer_text'] ?? null,
                'button_label' => $validated['button_label'] ?? 'Select Option',
                'trigger_keywords' => $validated['trigger_keywords'] ?? [],
                'is_default' => (bool) ($validated['is_default'] ?? false),
                'status' => $validated['status'] ?? $menu->status,
                'settings' => $validated['settings'] ?? $menu->settings,
            ]);

            $menu->options()->delete();
            $menu->sections()->delete();
            $this->syncSectionsAndOptions($menu, $validated);

            return $menu->fresh(['category:id,name', 'sections.options', 'options']);
        });

        return response()->json(['success' => true, 'data' => $updated]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $menu = InteractiveMenu::forTenant($tenantId)->findOrFail($id);
        $menu->delete();

        return response()->json(['success' => true, 'message' => 'Menu deleted.']);
    }

    public function duplicate(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $original = InteractiveMenu::forTenant($tenantId)->with(['sections.options', 'options'])->findOrFail($id);

        $copy = DB::transaction(function () use ($original) {
            $clone = $original->replicate(['is_default']);
            $clone->name = $original->name . ' (Copy)';
            $clone->is_default = false;
            $clone->status = InteractiveMenu::STATUS_DRAFT;
            $clone->save();

            $sectionMap = [];
            foreach ($original->sections as $sec) {
                $newSec = $clone->sections()->create([
                    'title' => $sec->title,
                    'sort_order' => $sec->sort_order,
                ]);
                $sectionMap[$sec->id] = $newSec->id;
            }

            foreach ($original->options as $opt) {
                $clone->options()->create([
                    'section_id' => $opt->section_id ? ($sectionMap[$opt->section_id] ?? null) : null,
                    'option_id' => $opt->option_id,
                    'title' => $opt->title,
                    'description' => $opt->description,
                    'action_type' => $opt->action_type,
                    'action_configuration' => $opt->action_configuration,
                    'sort_order' => $opt->sort_order,
                ]);
            }

            return $clone->load(['category:id,name', 'sections.options', 'options']);
        });

        return response()->json(['success' => true, 'data' => $copy], 201);
    }

    public function toggleStatus(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $menu = InteractiveMenu::forTenant($tenantId)->findOrFail($id);
        $status = $request->validate([
            'status' => ['required', Rule::in([InteractiveMenu::STATUS_DRAFT, InteractiveMenu::STATUS_ACTIVE, InteractiveMenu::STATUS_INACTIVE])],
        ])['status'];

        $menu->update(['status' => $status]);

        return response()->json(['success' => true, 'data' => $menu->fresh()]);
    }

    public function generateWithAi(Request $request, InteractiveMenuAiService $ai): JsonResponse
    {
        $validated = $request->validate([
            'prompt' => 'required|string|min:5|max:2000',
            'menu_type' => ['nullable', Rule::in([InteractiveMenu::TYPE_LIST, InteractiveMenu::TYPE_BUTTONS])],
            'language' => ['nullable', Rule::in(['auto', 'en', 'ar'])],
        ]);

        try {
            $menu = $ai->generateMenu(
                (string) $validated['prompt'],
                (string) ($validated['menu_type'] ?? 'list'),
                (string) ($validated['language'] ?? 'auto')
            );

            return response()->json(['success' => true, 'data' => $menu]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function categories(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $categories = InteractiveMenuCategory::forTenant($tenantId)
            ->withCount('menus')
            ->orderBy('sort_order')
            ->get();

        return response()->json(['success' => true, 'data' => $categories]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'description' => 'nullable|string|max:255',
            'sort_order' => 'nullable|integer|min:0',
        ]);

        $cat = InteractiveMenuCategory::create([
            'tenant_id' => $tenantId,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'sort_order' => $data['sort_order'] ?? 0,
        ]);

        return response()->json(['success' => true, 'data' => $cat], 201);
    }

    public function destroyCategory(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $cat = InteractiveMenuCategory::forTenant($tenantId)->findOrFail($id);
        $cat->delete();

        return response()->json(['success' => true]);
    }

    public function analytics(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;

        $totalInteractions = InteractiveMenuLog::forTenant($tenantId)->count();
        $uniqueCustomers = InteractiveMenuLog::forTenant($tenantId)
            ->whereNotNull('contact_id')
            ->distinct('contact_id')
            ->count('contact_id');
        $submenuNavigations = InteractiveMenuLog::forTenant($tenantId)
            ->whereIn('action_type', [
                InteractiveMenuOption::ACTION_OPEN_SUBMENU,
                InteractiveMenuOption::ACTION_SEND_LIST,
                InteractiveMenuOption::ACTION_SEND_BUTTONS,
            ])->count();
        $completedInteractions = InteractiveMenuSession::forTenant($tenantId)
            ->where('status', InteractiveMenuSession::STATUS_COMPLETED)
            ->count();
        $humanHandovers = InteractiveMenuSession::forTenant($tenantId)
            ->where('status', InteractiveMenuSession::STATUS_HANDED_OVER)
            ->count();
        $failedDeliveries = InteractiveMenuLog::forTenant($tenantId)
            ->where('execution_status', InteractiveMenuLog::STATUS_FAILED)
            ->count();

        $topOptions = InteractiveMenuLog::forTenant($tenantId)
            ->select('selected_option_id', DB::raw('COUNT(*) as total'))
            ->whereNotNull('selected_option_id')
            ->groupBy('selected_option_id')
            ->orderByDesc('total')
            ->limit(10)
            ->get();

        $recentLogs = InteractiveMenuLog::forTenant($tenantId)
            ->with(['menu:id,name', 'contact:id,name,phone'])
            ->latest('id')
            ->limit(25)
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'kpis' => [
                    'total_interactions' => $totalInteractions,
                    'unique_customers' => $uniqueCustomers,
                    'submenu_navigations' => $submenuNavigations,
                    'completed_interactions' => $completedInteractions,
                    'human_handovers' => $humanHandovers,
                    'failed_deliveries' => $failedDeliveries,
                ],
                'top_options' => $topOptions,
                'recent_logs' => $recentLogs,
            ],
        ]);
    }

    protected function validateMenuPayload(Request $request, int $tenantId): array
    {
        $menuType = (string) $request->input('menu_type', 'list');

        $rules = [
            'category_id' => [
                'nullable',
                'integer',
                Rule::exists('interactive_menu_categories', 'id')->where('tenant_id', $tenantId),
            ],
            'name' => 'required|string|max:160',
            'description' => 'nullable|string|max:1000',
            'menu_type' => ['required', Rule::in([InteractiveMenu::TYPE_LIST, InteractiveMenu::TYPE_BUTTONS, InteractiveMenu::TYPE_TEXT])],
            'welcome_message' => 'nullable|string|max:1024',
            'header_text' => 'nullable|string|max:60',
            'body_text' => 'required|string|max:1024',
            'footer_text' => 'nullable|string|max:60',
            'button_label' => 'nullable|string|max:20',
            'trigger_keywords' => 'nullable|array',
            'trigger_keywords.*' => 'string|max:80',
            'is_default' => 'nullable|boolean',
            'status' => ['nullable', Rule::in([InteractiveMenu::STATUS_DRAFT, InteractiveMenu::STATUS_ACTIVE, InteractiveMenu::STATUS_INACTIVE])],
            'settings' => 'nullable|array',
        ];

        if ($menuType === InteractiveMenu::TYPE_LIST) {
            $rules = array_merge($rules, [
                'sections' => 'required|array|min:1|max:10',
                'sections.*.title' => 'required|string|max:24',
                'sections.*.options' => 'required|array|min:1|max:10',
                'sections.*.options.*.option_id' => 'required|string|max:200',
                'sections.*.options.*.title' => 'required|string|max:24',
                'sections.*.options.*.description' => 'nullable|string|max:72',
                'sections.*.options.*.action_type' => 'required|string|max:60',
                'sections.*.options.*.action_configuration' => 'nullable|array',
            ]);
        } elseif ($menuType === InteractiveMenu::TYPE_BUTTONS) {
            $rules = array_merge($rules, [
                'buttons' => 'required|array|min:1|max:3',
                'buttons.*.option_id' => 'required|string|max:200',
                'buttons.*.title' => 'required|string|max:20',
                'buttons.*.action_type' => 'required|string|max:60',
                'buttons.*.action_configuration' => 'nullable|array',
            ]);
        }

        $validated = $request->validate($rules);

        if ($menuType === InteractiveMenu::TYPE_LIST) {
            $totalRows = 0;
            $seenIds = [];
            foreach ($validated['sections'] ?? [] as $sec) {
                foreach ($sec['options'] ?? [] as $opt) {
                    $totalRows++;
                    if (in_array($opt['option_id'], $seenIds, true)) {
                        abort(422, "Duplicate option_id [{$opt['option_id']}] in list menu.");
                    }
                    $seenIds[] = $opt['option_id'];
                }
            }
            if ($totalRows > 10) {
                abort(422, 'WhatsApp Interactive List messages allow a maximum of 10 rows across all sections.');
            }
        }

        return $validated;
    }

    protected function syncSectionsAndOptions(InteractiveMenu $menu, array $validated): void
    {
        if ($menu->menu_type === InteractiveMenu::TYPE_BUTTONS) {
            foreach ($validated['buttons'] ?? [] as $idx => $btn) {
                InteractiveMenuOption::create([
                    'menu_id' => $menu->id,
                    'section_id' => null,
                    'option_id' => $btn['option_id'],
                    'title' => $btn['title'],
                    'description' => null,
                    'action_type' => $btn['action_type'],
                    'action_configuration' => $btn['action_configuration'] ?? [],
                    'sort_order' => $idx,
                ]);
            }
            return;
        }

        foreach ($validated['sections'] ?? [] as $sIdx => $secData) {
            $section = InteractiveMenuSection::create([
                'menu_id' => $menu->id,
                'title' => $secData['title'],
                'sort_order' => $sIdx,
            ]);

            foreach ($secData['options'] ?? [] as $oIdx => $optData) {
                InteractiveMenuOption::create([
                    'menu_id' => $menu->id,
                    'section_id' => $section->id,
                    'option_id' => $optData['option_id'],
                    'title' => $optData['title'],
                    'description' => $optData['description'] ?? null,
                    'action_type' => $optData['action_type'],
                    'action_configuration' => $optData['action_configuration'] ?? [],
                    'sort_order' => $oIdx,
                ]);
            }
        }
    }
}
