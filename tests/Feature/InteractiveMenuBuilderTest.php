<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappSetting;
use App\Modules\InteractiveMenus\Models\InteractiveMenu;
use App\Modules\InteractiveMenus\Models\InteractiveMenuLog;
use App\Modules\InteractiveMenus\Models\InteractiveMenuOption;
use App\Modules\InteractiveMenus\Models\InteractiveMenuSession;
use App\Modules\InteractiveMenus\Services\InteractiveMenuEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InteractiveMenuBuilderTest extends TestCase
{
    use RefreshDatabase;

    protected function makeTenantUser(string $role = 'owner'): array
    {
        $tenant = Tenant::create(['name' => 'Clinic ' . uniqid(), 'plan' => 'pro']);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => $role, 'status' => 'active']);
        return [$tenant, $user];
    }

    public function test_menu_crud_validation_duplicate_and_tenant_isolation(): void
    {
        [$tenantA, $userA] = $this->makeTenantUser();
        [$tenantB, $userB] = $this->makeTenantUser();

        Sanctum::actingAs($userA);

        // Enforce max 3 reply buttons
        $this->postJson('/api/v1/whatsapp/menus', [
            'name' => 'Invalid Buttons',
            'menu_type' => 'buttons',
            'body_text' => 'Choose one',
            'buttons' => [
                ['option_id' => 'b1', 'title' => 'One', 'action_type' => 'send_text'],
                ['option_id' => 'b2', 'title' => 'Two', 'action_type' => 'send_text'],
                ['option_id' => 'b3', 'title' => 'Three', 'action_type' => 'send_text'],
                ['option_id' => 'b4', 'title' => 'Four', 'action_type' => 'send_text'],
            ],
        ])->assertStatus(422);

        $createRes = $this->postJson('/api/v1/whatsapp/menus', [
            'name' => 'Main Clinic Menu',
            'menu_type' => 'list',
            'welcome_message' => 'Welcome to our clinic. How can we help you?',
            'header_text' => 'Main Menu',
            'body_text' => 'Please choose a department:',
            'footer_text' => 'ThrobTech Clinic',
            'button_label' => 'View Options',
            'trigger_keywords' => ['menu', 'hi'],
            'status' => 'active',
            'sections' => [
                [
                    'title' => 'Departments',
                    'options' => [
                        [
                            'option_id' => 'book_appt',
                            'title' => 'Book Appointment',
                            'description' => 'Schedule your visit',
                            'action_type' => 'send_text',
                            'action_configuration' => ['message' => 'Reply with your preferred date!'],
                        ],
                    ],
                ],
            ],
        ])->assertStatus(201);

        $menuId = $createRes->json('data.id');

        $this->postJson("/api/v1/whatsapp/menus/{$menuId}/duplicate")->assertStatus(201);
        $this->patchJson("/api/v1/whatsapp/menus/{$menuId}/status", ['status' => 'inactive'])->assertOk();

        // Tenant B cannot access Tenant A's menu
        Sanctum::actingAs($userB);
        $this->getJson("/api/v1/whatsapp/menus/{$menuId}")->assertStatus(404);
        $this->deleteJson("/api/v1/whatsapp/menus/{$menuId}")->assertStatus(404);
    }

    public function test_interactive_menu_engine_handles_list_reply_submenu_and_idempotency(): void
    {
        [$tenant] = $this->makeTenantUser();

        WhatsappSetting::create([
            'tenant_id' => $tenant->id,
            'access_token' => 'wa_test_token',
            'phone_number_id' => '123456789',
            'business_account_id' => '987654321',
            'is_connected' => true,
        ]);

        $contact = Contact::create([
            'tenant_id' => $tenant->id,
            'name' => 'Amina',
            'phone' => '966501234567',
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $tenant->id,
            'contact_id' => $contact->id,
            'wa_id' => '966501234567',
            'is_auto_reply_active' => true,
        ]);

        $branchesMenu = InteractiveMenu::create([
            'tenant_id' => $tenant->id,
            'name' => 'Branches Submenu',
            'menu_type' => 'list',
            'body_text' => 'Select a branch:',
            'button_label' => 'Branches',
            'status' => InteractiveMenu::STATUS_ACTIVE,
        ]);
        $branchSec = $branchesMenu->sections()->create(['title' => 'Cities', 'sort_order' => 0]);
        InteractiveMenuOption::create([
            'menu_id' => $branchesMenu->id,
            'section_id' => $branchSec->id,
            'option_id' => 'branch_riyadh',
            'title' => 'Riyadh',
            'action_type' => InteractiveMenuOption::ACTION_SEND_TEXT,
            'action_configuration' => ['message' => 'Riyadh Branch: Al Munisiyah District.'],
            'sort_order' => 0,
        ]);

        $mainMenu = InteractiveMenu::create([
            'tenant_id' => $tenant->id,
            'name' => 'Clinic Main Menu',
            'menu_type' => 'list',
            'welcome_message' => 'Welcome to our clinic. How can we help you?',
            'body_text' => 'Choose an option:',
            'button_label' => 'Menu',
            'trigger_keywords' => ['menu'],
            'status' => InteractiveMenu::STATUS_ACTIVE,
        ]);
        $mainSec = $mainMenu->sections()->create(['title' => 'Services', 'sort_order' => 0]);
        InteractiveMenuOption::create([
            'menu_id' => $mainMenu->id,
            'section_id' => $mainSec->id,
            'option_id' => 'our_branches',
            'title' => 'Our Branches',
            'action_type' => InteractiveMenuOption::ACTION_OPEN_SUBMENU,
            'action_configuration' => ['target_menu_id' => $branchesMenu->id],
            'sort_order' => 0,
        ]);

        Http::fake([
            'https://graph.facebook.com/*' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.out.1']],
            ], 200),
        ]);

        $engine = app(InteractiveMenuEngine::class);

        // 1. Keyword triggers main menu
        $handled = $engine->handleIncoming($tenant->id, $contact, $conversation, ['id' => 'wamid.in.1'], 'text', 'menu');
        $this->assertTrue($handled);

        // 2. Customer selects "Our Branches" -> opens Branches submenu
        $handledReply = $engine->handleIncoming($tenant->id, $contact, $conversation, [
            'id' => 'wamid.in.2',
            'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => 'our_branches', 'title' => 'Our Branches']],
        ], 'interactive', 'Our Branches');
        $this->assertTrue($handledReply);

        $session = InteractiveMenuSession::where('conversation_id', $conversation->id)->firstOrFail();
        $this->assertSame($branchesMenu->id, $session->current_menu_id);

        // 3. Duplicate incoming message ID is idempotent
        $countBefore = InteractiveMenuLog::count();
        $engine->handleIncoming($tenant->id, $contact, $conversation, [
            'id' => 'wamid.in.2',
            'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => 'our_branches', 'title' => 'Our Branches']],
        ], 'interactive', 'Our Branches');
        $this->assertSame($countBefore, InteractiveMenuLog::count());
    }
}
