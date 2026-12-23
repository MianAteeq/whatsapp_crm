<?php

namespace App\Services\Social;

use App\Events\SocialConversationUpdated;
use App\Events\SocialMessageReceived;
use App\Models\SocialConversation;
use App\Models\SocialMessage;
use App\Models\SocialWebhookEvent;
use App\Models\TikTokBusinessConnection;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TikTokBusinessMessagingService
{
    private const BUSINESS_API = 'https://business-api.tiktok.com/open_api/v1.3';

    public function __construct(
        private TikTokBusinessOAuth $oauth,
        private ?TikTokLeadGenService $leadGen = null,
    ) {
        $this->leadGen ??= app(TikTokLeadGenService::class);
    }

    public function listConversations(TikTokBusinessConnection $connection, int $limit = 20): array
    {
        $this->ensureValidToken($connection);

        $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(12)
            ->withHeaders(['Access-Token' => $connection->access_token])
            ->get(self::BUSINESS_API . '/business/message/conversation/list/', [
                'business_id' => $connection->account_id,
                'limit' => $limit,
            ]);

        if (!$response->successful() || $response->json('code') !== 0) {
            throw new RuntimeException($response->json('message') ?: 'Failed to retrieve TikTok Business conversations.', $response->status() ?: 422);
        }

        return (array) ($response->json('data.conversations') ?? $response->json('data.list') ?? []);
    }

    public function listMessages(TikTokBusinessConnection $connection, string $conversationId, int $limit = 50): array
    {
        $this->ensureValidToken($connection);

        $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(12)
            ->withHeaders(['Access-Token' => $connection->access_token])
            ->get(self::BUSINESS_API . '/business/message/list/', [
                'business_id' => $connection->account_id,
                'conversation_id' => $conversationId,
                'limit' => $limit,
            ]);

        if (!$response->successful() || $response->json('code') !== 0) {
            throw new RuntimeException($response->json('message') ?: 'Failed to retrieve TikTok Business messages.', $response->status() ?: 422);
        }

        return (array) ($response->json('data.messages') ?? $response->json('data.list') ?? []);
    }

    public function syncConversationsToInbox(int $tenantId, TikTokBusinessConnection $connection): array
    {
        $conversations = $this->listConversations($connection);
        $syncedConversations = 0;
        $syncedMessages = 0;

        foreach ($conversations as $item) {
            $convId = (string) ($item['conversation_id'] ?? '');
            if ($convId === '') {
                continue;
            }

            $participantId = (string) ($item['participant']['open_id'] ?? $item['user_openid'] ?? $convId);
            $participantName = (string) ($item['participant']['display_name'] ?? $item['participant_name'] ?? 'TikTok User');

            $conversation = SocialConversation::updateOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'platform' => 'tiktok_business',
                    'platform_conversation_id' => $convId,
                ],
                [
                    'conversation_type' => SocialConversation::TYPE_DIRECT_MESSAGE,
                    'participant_id' => $participantId,
                    'participant_name' => $participantName,
                    'status' => SocialConversation::STATUS_OPEN,
                    'metadata' => ['tiktok_business_connection_id' => $connection->id, 'business_id' => $connection->account_id],
                ]
            );
            $syncedConversations++;

            $messages = $this->listMessages($connection, $convId, 30);
            foreach ($messages as $msg) {
                $msgId = (string) ($msg['message_id'] ?? '');
                if ($msgId === '') {
                    continue;
                }
                $fromId = (string) ($msg['from_user']['open_id'] ?? $msg['sender_id'] ?? '');
                $isOutbound = $fromId === $connection->account_id;
                $text = (string) ($msg['text']['body'] ?? $msg['content'] ?? '');
                $sentAt = isset($msg['create_time']) ? now()->setTimestamp((int) $msg['create_time']) : now();

                $record = SocialMessage::firstOrCreate(
                    [
                        'tenant_id' => $tenantId,
                        'social_conversation_id' => $conversation->id,
                        'platform_message_id' => $msgId,
                    ],
                    [
                        'sender_type' => $isOutbound ? SocialMessage::SENDER_AGENT : SocialMessage::SENDER_CUSTOMER,
                        'sender_id' => $fromId ?: $participantId,
                        'sender_name' => $isOutbound ? $connection->name : $participantName,
                        'message_text' => $text,
                        'status' => SocialMessage::STATUS_DELIVERED,
                        'sent_at' => $sentAt,
                        'metadata' => $msg,
                    ]
                );

                if ($record->wasRecentlyCreated) {
                    $syncedMessages++;
                }

                if (!$conversation->last_message_at || $sentAt->gt($conversation->last_message_at)) {
                    $conversation->update([
                        'last_message_at' => $sentAt,
                        'last_message_preview' => mb_substr($text, 0, 200),
                        'last_message_sender' => $isOutbound ? 'agent' : 'customer',
                    ]);
                }
            }
        }

        return ['conversations' => $syncedConversations, 'messages' => $syncedMessages];
    }

    public function sendReply(TikTokBusinessConnection $connection, string $conversationId, string $text, ?int $userId = null): array
    {
        $this->ensureValidToken($connection);

        $response = Http::acceptJson()->withOptions(['allow_redirects' => false])->timeout(12)
            ->withHeaders(['Access-Token' => $connection->access_token])
            ->post(self::BUSINESS_API . '/business/message/send/', [
                'business_id' => $connection->account_id,
                'recipient_type' => 'CONVERSATION',
                'recipient' => $conversationId,
                'message_type' => 'TEXT',
                'text' => ['body' => $text],
            ]);

        $code = $response->json('code');
        if (!$response->successful() || $code !== 0) {
            throw new RuntimeException($response->json('message') ?: 'TikTok Business Messaging rejected the reply.', $response->status() ?: 422);
        }

        $data = (array) $response->json('data', []);
        $messageId = (string) ($data['message_id'] ?? ('tt_out_' . uniqid()));

        $conversation = SocialConversation::where('tenant_id', $connection->tenant_id)
            ->where('platform', 'tiktok_business')
            ->where('platform_conversation_id', $conversationId)
            ->first();

        if ($conversation) {
            $msg = SocialMessage::create([
                'tenant_id' => $connection->tenant_id,
                'social_conversation_id' => $conversation->id,
                'sender_type' => SocialMessage::SENDER_AGENT,
                'sender_user_id' => $userId,
                'sender_id' => $connection->account_id,
                'sender_name' => $connection->name,
                'message_text' => $text,
                'platform_message_id' => $messageId,
                'status' => SocialMessage::STATUS_SENT,
                'sent_at' => now(),
            ]);
            $conversation->update([
                'last_message_at' => now(),
                'last_message_preview' => mb_substr($text, 0, 200),
                'last_message_sender' => 'agent',
                'is_unread' => false,
            ]);
            event(new SocialMessageReceived($conversation, $msg));
            event(new SocialConversationUpdated($conversation));
        }

        return ['message_id' => $messageId, 'data' => $data];
    }

    public function handleWebhook(array $payload, ?string $signature, string $rawBody): array
    {
        $secret = config('services.tiktok_business.webhook_secret');
        if (filled($secret)) {
            $expected = hash_hmac('sha256', $rawBody, (string) $secret);
            if (!$signature || !hash_equals($expected, $signature)) {
                throw new RuntimeException('Invalid TikTok Business webhook signature.', 401);
            }
        }

        $businessId = (string) ($payload['user_openid'] ?? $payload['business_id'] ?? $payload['content']['business_id'] ?? '');
        if ($businessId === '') {
            return ['ignored' => true, 'reason' => 'missing_business_id'];
        }

        $connection = TikTokBusinessConnection::where('connection_type', 'messaging_account')
            ->where('account_id', $businessId)
            ->first();

        if (!$connection) {
            return ['ignored' => true, 'reason' => 'unknown_business_account'];
        }

        $content = is_array($payload['content'] ?? null) ? $payload['content'] : $payload;
        $convId = (string) ($content['conversation_id'] ?? '');
        $msgId = (string) ($content['message_id'] ?? '');
        if ($convId === '' || $msgId === '') {
            return ['ignored' => true, 'reason' => 'missing_message_identifiers'];
        }

        $eventKey = 'tt_msg:' . $connection->account_id . ':' . $msgId;
        $existingEvent = SocialWebhookEvent::where('platform', 'tiktok_business')
            ->where('event_id', $eventKey)
            ->first();
        if ($existingEvent && $existingEvent->processed) {
            return ['processed' => true, 'duplicate' => true, 'conversation_id' => null];
        }

        SocialWebhookEvent::updateOrCreate(
            ['platform' => 'tiktok_business', 'event_id' => $eventKey],
            [
                'tenant_id' => $connection->tenant_id,
                'event_type' => 'direct_message',
                'sender_id' => (string) ($content['from_user']['open_id'] ?? $content['from'] ?? $convId),
                'recipient_id' => $connection->account_id,
                'payload' => $payload,
                'processed' => true,
                'processed_at' => now(),
            ]
        );

        $fromId = (string) ($content['from_user']['open_id'] ?? $content['from'] ?? $convId);
        $fromName = (string) ($content['from_user']['display_name'] ?? 'TikTok User');
        $text = (string) ($content['text']['body'] ?? $content['text'] ?? '');
        $sentAt = isset($content['create_time']) ? now()->setTimestamp((int) $content['create_time']) : now();

        $conversation = SocialConversation::updateOrCreate(
            [
                'tenant_id' => $connection->tenant_id,
                'platform' => 'tiktok_business',
                'platform_conversation_id' => $convId,
            ],
            [
                'conversation_type' => SocialConversation::TYPE_DIRECT_MESSAGE,
                'participant_id' => $fromId,
                'participant_name' => $fromName,
                'status' => SocialConversation::STATUS_OPEN,
                'is_unread' => true,
                'last_message_at' => $sentAt,
                'last_message_preview' => mb_substr($text, 0, 200),
                'last_message_sender' => 'customer',
                'metadata' => ['tiktok_business_connection_id' => $connection->id, 'business_id' => $connection->account_id],
            ]
        );

        $message = SocialMessage::firstOrCreate(
            [
                'tenant_id' => $connection->tenant_id,
                'social_conversation_id' => $conversation->id,
                'platform_message_id' => $msgId,
            ],
            [
                'sender_type' => SocialMessage::SENDER_CUSTOMER,
                'sender_id' => $fromId,
                'sender_name' => $fromName,
                'message_text' => $text,
                'status' => SocialMessage::STATUS_DELIVERED,
                'sent_at' => $sentAt,
                'metadata' => $payload,
            ]
        );

        if ($message->wasRecentlyCreated) {
            $conversation->increment('unread_count');
            event(new SocialMessageReceived($conversation, $message));
            event(new SocialConversationUpdated($conversation));
            $this->captureLeadFromMessage($connection, $conversation, $fromId, $fromName, $text, $content, $payload);
        }

        return ['processed' => true, 'duplicate' => !$message->wasRecentlyCreated, 'conversation_id' => $conversation->id];
    }

    private function captureLeadFromMessage(
        TikTokBusinessConnection $connection,
        SocialConversation $conversation,
        string $fromId,
        string $fromName,
        string $text,
        array $content,
        array $rawPayload
    ): void {
        $referral = is_array($content['referral'] ?? null) ? $content['referral'] : [];
        $adId = $content['ad_id'] ?? $referral['ad_id'] ?? null;
        $campaignId = $content['campaign_id'] ?? $referral['campaign_id'] ?? null;
        $isMessagingAd = !empty($adId) || !empty($campaignId) || strtoupper((string) ($referral['source'] ?? '')) === 'AD';

        $email = $this->extractEmail($text);
        $phone = $this->extractPhone($text);
        $isInquiry = $isMessagingAd || $email !== null || $phone !== null || $this->looksLikeLeadInquiry($text);

        if (!$isInquiry) {
            return;
        }

        try {
            $res = $this->leadGen->ingestInboundLead($connection->tenant_id, [
                'platform_account_id' => $connection->account_id,
                'platform_user_id' => $fromId,
                'platform_conversation_id' => $conversation->platform_conversation_id,
                'social_conversation_id' => $conversation->id,
                'lead_source' => $isMessagingAd ? 'TikTok Ads → Messaging Ads' : 'TikTok → Direct Message',
                'source_type' => $isMessagingAd ? 'messaging_ad' : 'direct_message',
                'campaign_id' => $campaignId ? (string) $campaignId : null,
                'campaign_name' => $content['campaign_name'] ?? $referral['campaign_name'] ?? null,
                'ad_group_id' => $content['adgroup_id'] ?? $content['ad_group_id'] ?? $referral['ad_group_id'] ?? null,
                'ad_id' => $adId ? (string) $adId : null,
                'ad_name' => $content['ad_name'] ?? $referral['ad_name'] ?? null,
                'full_name' => $fromName !== 'TikTok User' ? $fromName : null,
                'email' => $email,
                'phone' => $phone,
                'message' => $text,
                'custom_fields' => array_filter([
                    'referral_source' => $referral['source'] ?? null,
                    'first_interaction_at' => $conversation->created_at?->toIso8601String(),
                ]),
                'raw_payload' => $rawPayload,
            ]);

            if (!empty($res['contact_id']) && !$conversation->contact_id) {
                $conversation->update(['contact_id' => $res['contact_id']]);
            }
        } catch (\Throwable) {
            // Never break inbox message delivery if lead ingestion fails
        }
    }

    private function extractEmail(string $text): ?string
    {
        if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text, $m)) {
            return strtolower($m[0]);
        }
        return null;
    }

    private function extractPhone(string $text): ?string
    {
        if (preg_match('/(?:\+?\d[\d\s\-()]{7,18}\d)/', $text, $m)) {
            return trim($m[0]);
        }
        return null;
    }

    private function looksLikeLeadInquiry(string $text): bool
    {
        $lower = mb_strtolower($text);
        foreach (['price', 'pricing', 'quote', 'cost', 'buy', 'order', 'book', 'demo', 'service', 'contact', 'call me', 'whatsapp', 'interested', 'details', 'info', 'سعر', 'طلب', 'تواصل', 'حجز', 'استفسار'] as $kw) {
            if (str_contains($lower, $kw)) {
                return true;
            }
        }
        return false;
    }

    private function ensureValidToken(TikTokBusinessConnection $connection): void
    {
        if (!$connection->access_token) {
            throw new RuntimeException('TikTok Business account must be authorized first.', 401);
        }
        if ($connection->expires_at && $connection->expires_at->isPast()) {
            if (!$connection->refresh_token || !$this->oauth->refreshMessagingToken($connection)) {
                throw new RuntimeException('TikTok Business token expired. Re-authorize your account.', 401);
            }
            $connection->refresh();
        }
    }
}
