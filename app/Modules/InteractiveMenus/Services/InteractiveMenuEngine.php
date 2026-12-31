<?php

namespace App\Modules\InteractiveMenus\Services;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Modules\InteractiveMenus\Models\InteractiveMenu;
use App\Modules\InteractiveMenus\Models\InteractiveMenuLog;
use App\Modules\InteractiveMenus\Models\InteractiveMenuOption;
use App\Modules\InteractiveMenus\Models\InteractiveMenuSession;
use App\Services\WhatsAppService;
use App\Services\Workflow\WorkflowTriggerManager;
use Illuminate\Support\Facades\Log;
use Throwable;

class InteractiveMenuEngine
{
    public function __construct(protected WhatsAppService $whatsapp) {}

    public function handleIncoming(
        int $tenantId,
        Contact $contact,
        Conversation $conversation,
        array $incomingMessage,
        string $messageType,
        string $messageText
    ): bool {
        $incomingMsgId = (string) ($incomingMessage['id'] ?? '');
        if ($incomingMsgId !== '') {
            $alreadyLogged = InteractiveMenuLog::forTenant($tenantId)
                ->where('incoming_message_id', $incomingMsgId)
                ->exists();
            if ($alreadyLogged) {
                return true;
            }
        }

        // Expire stale active sessions (older than 24 hours)
        InteractiveMenuSession::forTenant($tenantId)
            ->where('conversation_id', $conversation->id)
            ->where('status', InteractiveMenuSession::STATUS_ACTIVE)
            ->where('last_interaction_at', '<', now()->subHours(24))
            ->update(['status' => InteractiveMenuSession::STATUS_EXPIRED]);

        $interactive = $incomingMessage['interactive'] ?? [];
        $replyId = $interactive['list_reply']['id']
            ?? $interactive['button_reply']['id']
            ?? null;

        if ($replyId !== null && $replyId !== '') {
            return $this->processSelection($tenantId, $contact, $conversation, (string) $replyId, $incomingMsgId);
        }

        // Check if text message triggers a menu via keyword or default menu
        if ($messageType === 'text') {
            $matchedMenu = $this->findTriggeredMenu($tenantId, $conversation, $messageText);
            if ($matchedMenu) {
                $this->sendMenu($matchedMenu, $tenantId, $contact, $conversation, $incomingMsgId, true);
                return true;
            }
        }

        return false;
    }

    protected function findTriggeredMenu(int $tenantId, Conversation $conversation, string $text): ?InteractiveMenu
    {
        $normalized = mb_strtolower(trim($text));
        if ($normalized === '') {
            return null;
        }

        $activeMenus = InteractiveMenu::forTenant($tenantId)
            ->where('status', InteractiveMenu::STATUS_ACTIVE)
            ->with(['sections.options', 'options'])
            ->get();

        foreach ($activeMenus as $menu) {
            $keywords = $menu->trigger_keywords ?? [];
            foreach ($keywords as $kw) {
                $kwNorm = mb_strtolower(trim((string) $kw));
                if ($kwNorm !== '' && ($normalized === $kwNorm || str_contains($normalized, $kwNorm))) {
                    return $menu;
                }
            }
        }

        // If no active session exists yet for this conversation, check default welcome menu
        $hasActiveSession = InteractiveMenuSession::forTenant($tenantId)
            ->where('conversation_id', $conversation->id)
            ->whereIn('status', [InteractiveMenuSession::STATUS_ACTIVE, InteractiveMenuSession::STATUS_HANDED_OVER])
            ->exists();

        if (!$hasActiveSession) {
            return $activeMenus->firstWhere('is_default', true);
        }

        return null;
    }

    protected function processSelection(
        int $tenantId,
        Contact $contact,
        Conversation $conversation,
        string $replyId,
        string $incomingMsgId
    ): bool {
        $session = InteractiveMenuSession::forTenant($tenantId)
            ->where('conversation_id', $conversation->id)
            ->where('status', InteractiveMenuSession::STATUS_ACTIVE)
            ->latest('last_interaction_at')
            ->first();

        $option = null;
        if ($session && $session->current_menu_id) {
            $option = InteractiveMenuOption::where('menu_id', $session->current_menu_id)
                ->where('option_id', $replyId)
                ->first();
        }

        if (!$option) {
            $option = InteractiveMenuOption::whereHas('menu', function ($q) use ($tenantId) {
                $q->where('tenant_id', $tenantId)->where('status', InteractiveMenu::STATUS_ACTIVE);
            })->where('option_id', $replyId)->first();
        }

        if (!$option) {
            return false;
        }

        $menu = InteractiveMenu::forTenant($tenantId)->find($option->menu_id);
        if (!$menu) {
            return false;
        }

        if (!$session) {
            $session = InteractiveMenuSession::create([
                'tenant_id' => $tenantId,
                'menu_id' => $menu->id,
                'contact_id' => $contact->id,
                'conversation_id' => $conversation->id,
                'current_menu_id' => $menu->id,
                'current_state' => 'selected:' . $replyId,
                'status' => InteractiveMenuSession::STATUS_ACTIVE,
                'last_interaction_at' => now(),
            ]);
        }

        try {
            $outgoingId = $this->executeAction($option, $menu, $tenantId, $contact, $conversation, $session, $incomingMsgId);

            InteractiveMenuLog::create([
                'tenant_id' => $tenantId,
                'menu_id' => $menu->id,
                'contact_id' => $contact->id,
                'conversation_id' => $conversation->id,
                'session_id' => $session->id,
                'selected_option_id' => $replyId,
                'action_type' => $option->action_type,
                'incoming_message_id' => $incomingMsgId ?: null,
                'outgoing_message_id' => $outgoingId,
                'execution_status' => InteractiveMenuLog::STATUS_SUCCESS,
                'metadata' => ['option_title' => $option->title],
            ]);
        } catch (Throwable $e) {
            Log::warning('[InteractiveMenuEngine] Action execution failed', [
                'tenant_id' => $tenantId,
                'menu_id' => $menu->id,
                'option_id' => $replyId,
                'error' => $e->getMessage(),
            ]);

            InteractiveMenuLog::create([
                'tenant_id' => $tenantId,
                'menu_id' => $menu->id,
                'contact_id' => $contact->id,
                'conversation_id' => $conversation->id,
                'session_id' => $session->id,
                'selected_option_id' => $replyId,
                'action_type' => $option->action_type,
                'incoming_message_id' => $incomingMsgId ?: null,
                'execution_status' => InteractiveMenuLog::STATUS_FAILED,
                'error_message' => $e->getMessage(),
            ]);
        }

        return true;
    }

    protected function executeAction(
        InteractiveMenuOption $option,
        InteractiveMenu $menu,
        int $tenantId,
        Contact $contact,
        Conversation $conversation,
        InteractiveMenuSession $session,
        string $incomingMsgId
    ): ?string {
        $cfg = $option->action_configuration ?? [];
        $recipient = $contact->phone ?: $conversation->wa_id;
        $outgoingMsgId = null;

        switch ($option->action_type) {
            case InteractiveMenuOption::ACTION_OPEN_SUBMENU:
            case InteractiveMenuOption::ACTION_SEND_LIST:
            case InteractiveMenuOption::ACTION_SEND_BUTTONS:
                $targetMenuId = (int) ($cfg['target_menu_id'] ?? 0);
                $targetMenu = $targetMenuId > 0
                    ? InteractiveMenu::forTenant($tenantId)->with(['sections.options', 'options'])->find($targetMenuId)
                    : null;
                if ($targetMenu) {
                    $outgoingMsgId = $this->sendMenu($targetMenu, $tenantId, $contact, $conversation, $incomingMsgId, false);
                }
                break;

            case InteractiveMenuOption::ACTION_ASSIGN_AGENT:
                if (!empty($cfg['agent_id'])) {
                    $conversation->update(['assigned_to' => (int) $cfg['agent_id']]);
                }
                if (!empty($cfg['message'])) {
                    $outgoingMsgId = $this->sendAndStoreText($tenantId, $recipient, $conversation, $contact, (string) $cfg['message']);
                }
                break;

            case InteractiveMenuOption::ACTION_TRANSFER_HUMAN:
                $update = ['is_auto_reply_active' => false];
                if (!empty($cfg['agent_id'])) {
                    $update['assigned_to'] = (int) $cfg['agent_id'];
                }
                $conversation->update($update);
                $session->update([
                    'status' => InteractiveMenuSession::STATUS_HANDED_OVER,
                    'last_interaction_at' => now(),
                ]);
                $handoverText = (string) ($cfg['message'] ?? 'You are now being connected to a human support agent.');
                $outgoingMsgId = $this->sendAndStoreText($tenantId, $recipient, $conversation, $contact, $handoverText);
                break;

            case InteractiveMenuOption::ACTION_ADD_TAG:
                $tag = trim((string) ($cfg['tag'] ?? ''));
                if ($tag !== '') {
                    $existingTags = is_array($contact->tags) ? $contact->tags : [];
                    if (!in_array($tag, $existingTags, true)) {
                        $existingTags[] = $tag;
                        $contact->update(['tags' => $existingTags]);
                    }
                }
                if (!empty($cfg['message'])) {
                    $outgoingMsgId = $this->sendAndStoreText($tenantId, $recipient, $conversation, $contact, (string) $cfg['message']);
                }
                break;

            case InteractiveMenuOption::ACTION_UPDATE_FIELD:
                $field = (string) ($cfg['field'] ?? '');
                $value = $cfg['value'] ?? null;
                if (in_array($field, ['name', 'email', 'city', 'country', 'notes'], true) && $value !== null) {
                    $contact->update([$field => $value]);
                }
                if (!empty($cfg['message'])) {
                    $outgoingMsgId = $this->sendAndStoreText($tenantId, $recipient, $conversation, $contact, (string) $cfg['message']);
                }
                break;

            case InteractiveMenuOption::ACTION_CREATE_LEAD:
                if (class_exists(\App\Models\Lead::class)) {
                    \App\Models\Lead::create([
                        'tenant_id' => $tenantId,
                        'contact_id' => $contact->id,
                        'title' => (string) ($cfg['lead_title'] ?? "WhatsApp Menu Lead: {$option->title}"),
                        'source' => 'whatsapp_interactive_menu',
                        'status' => 'new',
                    ]);
                }
                if (!empty($cfg['message'])) {
                    $outgoingMsgId = $this->sendAndStoreText($tenantId, $recipient, $conversation, $contact, (string) $cfg['message']);
                }
                break;

            case InteractiveMenuOption::ACTION_TRIGGER_WORKFLOW:
                $event = (string) ($cfg['workflow_event'] ?? 'incoming_message');
                WorkflowTriggerManager::dispatchEvent($event, $tenantId, [
                    'contact' => $contact,
                    'conversation' => $conversation,
                    'selected_option_id' => $option->option_id,
                    'menu_id' => $menu->id,
                ]);
                if (!empty($cfg['message'])) {
                    $outgoingMsgId = $this->sendAndStoreText($tenantId, $recipient, $conversation, $contact, (string) $cfg['message']);
                }
                break;

            case InteractiveMenuOption::ACTION_END_CONVERSATION:
                $session->update([
                    'status' => InteractiveMenuSession::STATUS_COMPLETED,
                    'last_interaction_at' => now(),
                ]);
                $conversation->update(['status' => 'closed']);
                if (!empty($cfg['message'])) {
                    $outgoingMsgId = $this->sendAndStoreText($tenantId, $recipient, $conversation, $contact, (string) $cfg['message']);
                }
                break;

            case InteractiveMenuOption::ACTION_SEND_TEXT:
            default:
                $text = (string) ($cfg['message'] ?? $option->description ?? $option->title);
                $outgoingMsgId = $this->sendAndStoreText($tenantId, $recipient, $conversation, $contact, $text);
                break;
        }

        if ($session->status === InteractiveMenuSession::STATUS_ACTIVE) {
            $session->update([
                'current_state' => 'selected:' . $option->option_id,
                'last_interaction_at' => now(),
            ]);
        }

        return $outgoingMsgId;
    }

    public function sendMenu(
        InteractiveMenu $menu,
        int $tenantId,
        Contact $contact,
        Conversation $conversation,
        ?string $incomingMsgId = null,
        bool $includeWelcome = false
    ): ?string {
        $recipient = $contact->phone ?: $conversation->wa_id;
        if (!$recipient) {
            return null;
        }

        if ($contact->communicationPreference && !$contact->communicationPreference->whatsapp_allowed) {
            return null;
        }

        if ($includeWelcome && !empty($menu->welcome_message)) {
            $this->sendAndStoreText($tenantId, $recipient, $conversation, $contact, (string) $menu->welcome_message);
        }

        $menu->loadMissing(['sections.options', 'options']);
        $response = [];
        $summaryText = $this->interpolate((string) $menu->body_text, $contact);

        if ($menu->menu_type === InteractiveMenu::TYPE_BUTTONS) {
            $buttons = [];
            foreach ($menu->options->take(3) as $opt) {
                $buttons[] = [
                    'id' => $opt->option_id,
                    'title' => $opt->title,
                ];
            }
            $response = $this->whatsapp->sendReplyButtons($tenantId, $recipient, [
                'header_text' => $menu->header_text,
                'body_text' => $summaryText,
                'footer_text' => $menu->footer_text,
                'buttons' => $buttons,
            ]);
        } elseif ($menu->menu_type === InteractiveMenu::TYPE_TEXT) {
            $response = $this->whatsapp->sendText($tenantId, $recipient, $summaryText);
        } else {
            $sections = [];
            foreach ($menu->sections->take(10) as $sec) {
                $rows = [];
                foreach ($sec->options as $opt) {
                    $row = [
                        'id' => mb_substr((string) $opt->option_id, 0, 200),
                        'title' => mb_substr((string) $opt->title, 0, 24),
                    ];
                    if (!empty($opt->description)) {
                        $row['description'] = mb_substr((string) $opt->description, 0, 72);
                    }
                    $rows[] = $row;
                }
                if (!empty($rows)) {
                    $sections[] = [
                        'title' => mb_substr((string) $sec->title, 0, 24),
                        'rows' => $rows,
                    ];
                }
            }

            $response = $this->whatsapp->sendInteractiveList($tenantId, $recipient, [
                'header_text' => $menu->header_text,
                'body_text' => $summaryText,
                'footer_text' => $menu->footer_text,
                'button_label' => $menu->button_label ?: 'Select Option',
                'sections' => $sections,
            ]);
        }

        $outgoingMsgId = $response['messages'][0]['id'] ?? null;

        Message::create([
            'tenant_id' => $tenantId,
            'conversation_id' => $conversation->id,
            'message_id' => $outgoingMsgId,
            'direction' => 'outgoing',
            'origin_type' => 'bot',
            'message' => $summaryText,
            'type' => $menu->menu_type === InteractiveMenu::TYPE_TEXT ? 'text' : 'interactive',
            'status' => 'sent',
            'payload' => $response,
        ]);

        $conversation->update([
            'last_message' => $summaryText,
            'last_message_at' => now(),
        ]);

        $session = InteractiveMenuSession::updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'conversation_id' => $conversation->id,
                'status' => InteractiveMenuSession::STATUS_ACTIVE,
            ],
            [
                'menu_id' => $menu->id,
                'contact_id' => $contact->id,
                'current_menu_id' => $menu->id,
                'current_state' => 'awaiting_selection',
                'last_interaction_at' => now(),
            ]
        );

        InteractiveMenuLog::create([
            'tenant_id' => $tenantId,
            'menu_id' => $menu->id,
            'contact_id' => $contact->id,
            'conversation_id' => $conversation->id,
            'session_id' => $session->id,
            'action_type' => 'menu_sent',
            'incoming_message_id' => $incomingMsgId ?: null,
            'outgoing_message_id' => $outgoingMsgId,
            'execution_status' => $outgoingMsgId ? InteractiveMenuLog::STATUS_SUCCESS : InteractiveMenuLog::STATUS_FAILED,
            'error_message' => $outgoingMsgId ? null : ($response['error']['message'] ?? null),
        ]);

        return $outgoingMsgId;
    }

    protected function sendAndStoreText(
        int $tenantId,
        string $recipient,
        Conversation $conversation,
        Contact $contact,
        string $rawText
    ): ?string {
        $text = $this->interpolate($rawText, $contact);
        $response = $this->whatsapp->sendText($tenantId, $recipient, $text);
        $msgId = $response['messages'][0]['id'] ?? null;

        Message::create([
            'tenant_id' => $tenantId,
            'conversation_id' => $conversation->id,
            'message_id' => $msgId,
            'direction' => 'outgoing',
            'origin_type' => 'bot',
            'message' => $text,
            'type' => 'text',
            'status' => 'sent',
            'payload' => $response,
        ]);

        $conversation->update([
            'last_message' => $text,
            'last_message_at' => now(),
        ]);

        return $msgId;
    }

    protected function interpolate(string $text, Contact $contact): string
    {
        return str_replace(
            ['{{name}}', '{{phone}}', '{{email}}'],
            [(string) ($contact->name ?? ''), (string) ($contact->phone ?? ''), (string) ($contact->email ?? '')],
            $text
        );
    }
}
