<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsappMessageLog;
use App\Models\WhatsappSetting;
use App\Models\WhatsappTemplate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * WhatsApp Message Controller
 * 
 * Handles sending text messages, media, and templates via WhatsApp API.
 * All operations are integrated with Meta's Graph API and stored in the local database.
 */
class WhatsappMessageController extends Controller
{
    /**
     * Send a text message via WhatsApp
     * 
     * Validates the conversation and message, sends it to Meta's WhatsApp API,
     * stores the message record, and updates the conversation's last message.
     * 
     * @param Request $request Contains conversation_id and message
     * @return \Illuminate\Http\JsonResponse Success response with Meta's message ID
     */
    public function send(Request $request)
    {
        // Validate input
        $request->validate([
            'conversation_id' => 'required',
            'message' => 'required|string',
        ]);

        // Retrieve conversation for authenticated tenant
        $conversation = Conversation::where(
            'tenant_id',
            auth()->user()->tenant_id
        )->findOrFail($request->conversation_id);

        $lastInboundAt = Message::where('tenant_id', auth()->user()->tenant_id)
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'incoming')
            ->latest('created_at')
            ->value('created_at');
        if (!$lastInboundAt || now()->diffInHours($lastInboundAt, true) > 24) {
            return response()->json(['message' => 'The WhatsApp customer-service window is closed. Use an approved WhatsApp template.'], 422);
        }

        // Get contact from conversation
        $contact = $conversation->contact;
        if ($contact?->communicationPreference && !$contact->communicationPreference->whatsapp_allowed) return response()->json(['message'=>'This contact has opted out of WhatsApp messages.'],422);

        $recipientPhone = $contact?->phone ?: $conversation->wa_id;
        if (!$recipientPhone) {
            return response()->json(['message' => 'Recipient WhatsApp phone number is missing.'], 422);
        }

        // Retrieve WhatsApp settings for authenticated tenant
        $setting = WhatsappSetting::where(
            'tenant_id',
            auth()->user()->tenant_id
        )->first();

        // Send text message to Meta Graph API
        $response = Http::withToken($setting->access_token)
            ->post(
                "https://graph.facebook.com/v19.0/{$setting->phone_number_id}/messages",
                [
                    'messaging_product' => 'whatsapp',
                    'to' => $recipientPhone,
                    'type' => 'text',
                    'text' => [
                        'body' => $request->message,
                    ],
                ]
            )
            ->json();

        // Store message record in database
        Message::create([
            'tenant_id' => auth()->user()->tenant_id,
            'conversation_id' => $conversation->id,
            'sender_user_id' => auth()->id(),
            'message_id' => $response['messages'][0]['id'] ?? null,
            'direction' => 'outgoing',
            'origin_type' => 'human',
            'message' => $request->message,
            'type' => 'text',
            'status' => 'sent',
            'payload' => $response,
        ]);

        // Update conversation with latest message info
        $conversation->update([
            'last_message' => $request->message,
            'last_message_at' => now(),
        ]);
        app(\App\Services\InboxSlaService::class)->reconcile((int) auth()->user()->tenant_id, 'whatsapp', (int) $conversation->id);

        return response()->json([
            'success' => true,
            'response' => $response,
        ]);
    }

    /**
     * Send a media message via WhatsApp
     * 
     * Handles file uploads, detects media type (image, video, audio, document),
     * uploads to Meta, and sends as a media message. Stores the file locally and in database.
     * 
     * @param Request $request Contains conversation_id and file
     * @return \Illuminate\Http\JsonResponse Success/failure response
     */
    public function sendMedia(Request $request)
    {
        // Validate input
        $request->validate([
            'conversation_id' => 'required',
            'file' => 'required|file|max:20480',
        ]);

        // Retrieve conversation for authenticated tenant
        $conversation = Conversation::where(
            'tenant_id',
            auth()->user()->tenant_id
        )->findOrFail($request->conversation_id);

        $lastInboundAt = Message::where('tenant_id', auth()->user()->tenant_id)
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'incoming')
            ->latest('created_at')
            ->value('created_at');
        if (!$lastInboundAt || now()->diffInHours($lastInboundAt, true) > 24) {
            return response()->json(['message' => 'The WhatsApp customer-service window is closed. Use an approved WhatsApp template.'], 422);
        }

        // Get contact from conversation
        $contact = $conversation->contact;
        $recipientPhone = $contact?->phone ?: $conversation->wa_id;
        if (!$recipientPhone) {
            return response()->json(['message' => 'Recipient WhatsApp phone number is missing.'], 422);
        }

        // Retrieve WhatsApp settings for authenticated tenant
        $setting = WhatsappSetting::where(
            'tenant_id',
            auth()->user()->tenant_id
        )->first();

        // Get uploaded file
        $file = $request->file('file');

        // Store file locally in public storage
        $path = $file->store('whatsapp-media', 'public');
        $fileUrl = asset('storage/' . $path);

        // Extract file details
        $mimeType = $file->getMimeType();
        $fileName = $file->getClientOriginalName();

        // Detect media type from MIME type
        $type = 'document';
        if (str_contains($mimeType, 'image')) {
            $type = 'image';
        } elseif (str_contains($mimeType, 'video')) {
            $type = 'video';
        } elseif (str_contains($mimeType, 'audio')) {
            $type = 'audio';
        }

        // Upload media file to Meta's WhatsApp API
        $uploadResponse = Http::withToken($setting->access_token)
            ->attach(
                'file',
                file_get_contents($file->getRealPath()),
                $fileName
            )
            ->post(
                "https://graph.facebook.com/v19.0/{$setting->phone_number_id}/media",
                [
                    'messaging_product' => 'whatsapp',
                ]
            )
            ->json();

        // Check if media upload failed
        if (isset($uploadResponse['error'])) {
            return response()->json([
                'success' => false,
                'message' => 'Media upload failed',
                'error' => $uploadResponse,
            ], 422);
        }

        // Extract media ID from upload response
        $mediaId = $uploadResponse['id'];

        // Build payload for media message
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $recipientPhone,
            'type' => $type,
            $type => [
                'id' => $mediaId,
            ],
        ];

        // Send media message to Meta's WhatsApp API
        $response = Http::withToken($setting->access_token)
            ->post(
                "https://graph.facebook.com/v19.0/{$setting->phone_number_id}/messages",
                $payload
            )
            ->json();

        // Store message record in database
        Message::create([
            'tenant_id' => auth()->user()->tenant_id,
            'conversation_id' => $conversation->id,
            'sender_user_id' => auth()->id(),
            'message_id' => $response['messages'][0]['id'] ?? null,
            'direction' => 'outgoing',
            'origin_type' => 'human',
            'message' => null,
            'type' => $type,
            'status' => 'sent',
            'media_url' => $fileUrl,
            'media_type' => $type,
            'mime_type' => $mimeType,
            'file_name' => $fileName,
            'payload' => $response,
        ]);

        // Update conversation with latest message info
        $conversation->update([
            'last_message' => '📎 Attachment',
            'last_message_at' => now(),
        ]);
        app(\App\Services\InboxSlaService::class)->reconcile((int) auth()->user()->tenant_id, 'whatsapp', (int) $conversation->id);

        return response()->json([
            'success' => true,
            'message' => 'Media message sent successfully',
            'response' => $response,
        ]);
    }

    public function sendTemplate(Request $request)
    {
        $request->validate([
            'template_id' => 'required',
            'phone'       => 'required',
            'parameters'  => 'nullable|array',
            'components'  => 'nullable|array',
        ]);

        $template = WhatsappTemplate::where(
            'tenant_id',
            auth()->user()->tenant_id
        )->findOrFail($request->template_id);

        $setting = WhatsappSetting::where(
            'tenant_id',
            auth()->user()->tenant_id
        )->first();

        $components = $template->components;

        $headerText = '';
        $bodyText = '';
        $footerText = '';

        foreach ($components as $component) {

            $type = $component['type'] ?? '';

            if ($type === 'HEADER') {
                $headerText = $component['text'] ?? '';
            }

            if ($type === 'BODY') {
                $bodyText = $component['text'] ?? '';
            }

            if ($type === 'FOOTER') {
                $footerText = $component['text'] ?? '';
            }
        }

        $messageText = trim(
            $headerText . "\n\n" .
                $bodyText . "\n\n" .
                $footerText
        );

        if (!empty($request->parameters)) {

            foreach ($request->parameters as $index => $parameter) {

                $placeholder = '{{' . ($index + 1) . '}}';

                $messageText = str_replace(
                    $placeholder,
                    $parameter,
                    $messageText
                );
            }
        }

        // return $messageText;

        $storedComponents = is_array($template->components)
            ? $template->components
            : json_decode($template->components, true);

        $components = [];

        /*
    |--------------------------------------------------------------------------
    | HEADER COMPONENT
    |--------------------------------------------------------------------------
    */

        $header = collect($storedComponents)
            ->firstWhere('type', 'HEADER');

        if ($header) {

            /*
        |--------------------------------------------------------------------------
        | IMAGE HEADER
        |--------------------------------------------------------------------------
        */

            if (($header['format'] ?? '') === 'IMAGE') {

                $imageLink =
                    $template->media_url
                    ?? ($header['example']['header_handle'][0] ?? null);

                if ($imageLink) {

                    $components[] = [
                        'type' => 'header',
                        'parameters' => [
                            [
                                'type'  => 'image',
                                'image' => [
                                    'link' => $imageLink,
                                ],
                            ],
                        ],
                    ];
                }
            }

            /*
        |--------------------------------------------------------------------------
        | VIDEO HEADER
        |--------------------------------------------------------------------------
        */

            if (($header['format'] ?? '') === 'VIDEO') {

                $videoLink =
                    $template->media_url
                    ?? ($header['example']['header_handle'][0] ?? null);

                if ($videoLink) {

                    $components[] = [
                        'type' => 'header',
                        'parameters' => [
                            [
                                'type'  => 'video',
                                'video' => [
                                    'link' => $videoLink,
                                ],
                            ],
                        ],
                    ];
                }
            }

            /*
        |--------------------------------------------------------------------------
        | DOCUMENT HEADER
        |--------------------------------------------------------------------------
        */

            if (($header['format'] ?? '') === 'DOCUMENT') {

                $documentLink =
                    $template->media_url
                    ?? ($header['example']['header_handle'][0] ?? null);

                if ($documentLink) {

                    $components[] = [
                        'type' => 'header',
                        'parameters' => [
                            [
                                'type'     => 'document',
                                'document' => [
                                    'link'     => $documentLink,
                                    'filename' => 'document.pdf',
                                ],
                            ],
                        ],
                    ];
                }
            }
        }

        /*
    |--------------------------------------------------------------------------
    | BODY COMPONENT
    |--------------------------------------------------------------------------
    */

        $body = collect($storedComponents)
            ->firstWhere('type', 'BODY');

        if ($body) {

            $bodyParameters = [];

            /*
        |--------------------------------------------------------------------------
        | 1. USE COMPONENTS FROM REQUEST
        |--------------------------------------------------------------------------
        */

            if (!empty($request->components)) {

                foreach ($request->components as $component) {

                    if (($component['type'] ?? '') === 'body') {

                        $bodyParameters = $component['parameters'] ?? [];
                    }
                }
            }

            /*
        |--------------------------------------------------------------------------
        | 2. USE SIMPLE PARAMETERS ARRAY
        |--------------------------------------------------------------------------
        */ elseif (!empty($request->parameters)) {

                foreach ($request->parameters as $parameter) {

                    $bodyParameters[] = [
                        'type' => 'text',
                        'text' => $parameter,
                    ];
                }
            }

            /*
        |--------------------------------------------------------------------------
        | 3. FALLBACK TO TEMPLATE EXAMPLES
        |--------------------------------------------------------------------------
        */ else {

                $examples = $body['example']['body_text'][0] ?? [];

                foreach ($examples as $parameter) {

                    $bodyParameters[] = [
                        'type' => 'text',
                        'text' => $parameter,
                    ];
                }
            }

            if (!empty($bodyParameters)) {

                $components[] = [
                    'type'       => 'body',
                    'parameters' => $bodyParameters,
                ];
            }
        }

        /*
    |--------------------------------------------------------------------------
    | FINAL PAYLOAD
    |--------------------------------------------------------------------------
    */

        $payload = [
            'messaging_product' => 'whatsapp',
            'to'                => $request->phone,
            'type'              => 'template',
            'template'          => [
                'name'       => $template->name,
                'language'   => [
                    'code' => $template->language ?? 'en_US',
                ],
                'components' => $components,
            ],
        ];

        $response = Http::withToken($setting->access_token)
            ->post(
                "https://graph.facebook.com/v19.0/{$setting->phone_number_id}/messages",
                $payload
            )
            ->json();

        /*
    |--------------------------------------------------------------------------
    | CONTACT
    |--------------------------------------------------------------------------
    */

        $cleanPhone = preg_replace('/[^0-9]/', '', (string)$request->phone);
        $wa_id = $response['contacts'][0]['wa_id'] ?? (!empty($cleanPhone) ? $cleanPhone : (string)$request->phone);

        $withoutContact = $request->boolean('without_contact');
        $conversationId = $request->input('conversation_id');
        $contact = null;
        $conversation = null;

        if ($conversationId) {
            $conversation = Conversation::where('tenant_id', auth()->user()->tenant_id)
                ->find($conversationId);
            if ($conversation && $conversation->contact_id) {
                $contact = $conversation->contact;
            }
        }

        if (!$conversation && $withoutContact) {
            $conversation = Conversation::where('tenant_id', auth()->user()->tenant_id)
                ->where('wa_id', $wa_id)
                ->first();

            if (!$conversation) {
                $conversation = Conversation::create([
                    'tenant_id'       => auth()->user()->tenant_id,
                    'contact_id'      => null,
                    'wa_id'           => $wa_id,
                    'last_message'    => $messageText,
                    'last_message_at' => now(),
                ]);
            } elseif ($conversation->contact_id) {
                $contact = $conversation->contact;
            }
        }

        if (!$conversation) {
            $contact = app(\App\Services\WhatsAppContactResolver::class)->resolve(
                (int) auth()->user()->tenant_id,
                (string) $request->phone,
                (string) $request->phone
            );

            /*
            |--------------------------------------------------------------------------
            | CONVERSATION
            |--------------------------------------------------------------------------
            */

            $conversation = Conversation::firstOrCreate(
                [
                    'tenant_id'  => auth()->user()->tenant_id,
                    'contact_id' => $contact->id,
                ],
                [
                    'wa_id'           => $wa_id,
                    'last_message'    => $messageText,
                    'last_message_at' => now(),
                ]
            );
        }

        if (empty($conversation->wa_id) && !empty($wa_id)) {
            $conversation->update(['wa_id' => $wa_id]);
        }

        $conversation->update([
            'last_message'    => $messageText,
            'last_message_at' => now(),
        ]);

        /*
        |--------------------------------------------------------------------------
        | SAVE MESSAGE & LOG
        |--------------------------------------------------------------------------
        */

        $isSuccess = isset($response['messages']) && !empty($response['messages']);
        $errorMessage = $response['error']['message'] ?? null;
        if (!empty($response['error']['error_data']['details'])) {
            $errorMessage .= ': ' . $response['error']['error_data']['details'];
        }

        Message::create([
            'tenant_id'       => auth()->user()->tenant_id,
            'conversation_id' => $conversation->id,
            'sender_user_id'  => auth()->id(),
            'message_id'      => $response['messages'][0]['id'] ?? null,
            'direction'       => 'outgoing',
            'origin_type'     => 'human',
            'message'         => $messageText,
            'type'            => 'template',
            'status'          => $isSuccess ? 'sent' : 'failed',
            'payload'         => $response,
        ]);

        WhatsappMessageLog::create([
            'tenant_id'     => auth()->user()->tenant_id,
            'campaign_id'   => null,
            'contact_id'    => $contact?->id,
            'message_id'    => $response['messages'][0]['id'] ?? null,
            'template_name' => $template->name,
            'recipient'     => $contact?->phone ?: $wa_id,
            'status'        => $isSuccess ? 'sent' : 'failed',
            'sent_at'       => now(),
            'error_message' => $errorMessage,
            'payload'       => json_encode($response),
        ]);

        return response()->json([
            'success'  => $isSuccess,
            'message'  => $isSuccess ? 'Template message sent successfully' : ($errorMessage ?? 'Failed to send template message via WhatsApp'),
            'payload'  => $payload,
            'response' => $response,
        ], $isSuccess ? 200 : 400);
    }

    /**
     * Simulate an incoming message from a contact for auto-reply features.
     */
    public function simulateIncoming(Request $request)
    {
        $request->validate([
            'conversation_id' => 'required',
            'user_message' => 'nullable|string',
        ]);

        $conversation = Conversation::where(
            'tenant_id',
            auth()->user()->tenant_id
        )->findOrFail($request->conversation_id);

        $contact = $conversation->contact;

        $userMsg = strtolower(trim($request->user_message ?? ''));
        
        // Contextual auto-reply generator
        if (str_contains($userMsg, 'hello') || str_contains($userMsg, 'hi') || str_contains($userMsg, 'hey')) {
            $replyText = "Hi {$contact->name}! Hope you are having a wonderful day. How can I help you today?";
        } elseif (str_contains($userMsg, 'price') || str_contains($userMsg, 'cost') || str_contains($userMsg, 'how much') || str_contains($userMsg, 'plan')) {
            $replyText = "Our pricing plans start from just $49/month! You can find the details on the SaaS CRM Plans page.";
        } elseif (str_contains($userMsg, 'support') || str_contains($userMsg, 'help') || str_contains($userMsg, 'issue')) {
            $replyText = "Sure, I can connect you to support. Please describe your issue in detail.";
        } elseif (str_contains($userMsg, 'thank') || str_contains($userMsg, 'thx') || str_contains($userMsg, 'thanks')) {
            $replyText = "You're very welcome! Let me know if there's anything else I can do for you.";
        } else {
            $replyText = "This is a simulated automatic reply from {$contact->name}. Thank you for messaging: \"" . ($request->user_message ?? '') . "\"!";
        }

        $incomingMessage = Message::create([
            'tenant_id' => auth()->user()->tenant_id,
            'conversation_id' => $conversation->id,
            'message_id' => 'sim_' . uniqid(),
            'direction' => 'incoming',
            'message' => $replyText,
            'type' => 'text',
            'status' => 'delivered',
            'payload' => ['simulated' => true],
        ]);

        $conversation->update([
            'last_message' => $replyText,
            'last_message_at' => now(),
        ]);

        // Broadcast event for real-time UI updates
        broadcast(new \App\Events\MessageReceived($incomingMessage));

        // AUTOMATIC RESPONSE SYSTEM for simulator (Universal OpenAI Key for all vendors)
        $setting = WhatsappSetting::where('tenant_id', auth()->user()->tenant_id)->first();
        $activeOpenAiKey = \App\Services\OpenAiService::resolveApiKey($setting?->openai_key);
        if ($conversation->is_auto_reply_active && $setting && !empty($activeOpenAiKey) && !empty($setting->company_prompt)) {
            try {
                $openAiService = new \App\Services\OpenAiService();
                $aiReplyText = $openAiService->generateResponse(
                    $activeOpenAiKey,
                    $setting->company_prompt,
                    $conversation->id,
                    $replyText,
                    $setting->reply_language ?? 'ar-SA'
                );

                $autoReplyMsg = Message::create([
                    'tenant_id' => auth()->user()->tenant_id,
                    'conversation_id' => $conversation->id,
                    'message_id' => 'auto_sim_' . uniqid(),
                    'direction' => 'outgoing',
                    'origin_type' => 'ai',
                    'message' => $aiReplyText,
                    'type' => 'text',
                    'status' => 'sent',
                    'payload' => ['simulated' => true],
                ]);

                $conversation->update([
                    'last_message' => $aiReplyText,
                    'last_message_at' => now(),
                ]);

                broadcast(new \App\Events\MessageReceived($autoReplyMsg));
            } catch (\Exception $autoReplyEx) {
                \Log::error('Simulator Auto-Reply Error: ' . $autoReplyEx->getMessage());
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Simulated incoming message created successfully',
            'data' => $incomingMessage,
        ]);
    }
}
