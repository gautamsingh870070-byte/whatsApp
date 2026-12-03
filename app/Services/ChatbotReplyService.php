<?php

namespace App\Services;

use Whatsapp\WhatsappSdk\WhatsAppClient;

class ChatbotReplyService
{
    public function __construct(
        protected WhatsAppClient $whatsAppClient,
        protected WhatsAppWebSessionService $sessionService
    ) {
    }

    /**
     * Send a chatbot text reply ONLY after fresh Chrome WhatsApp Web ACTIVE verification.
     * Fails closed: never queues, retries, or falls back to wa.me/Desktop/Mobile.
     *
     * @return array{sent: bool, blocked: bool, status: string, reason: string, data?: array<string, mixed>, error?: array<string, mixed>}
     */
    public function sendTextReply(string $to, string $message, ?int $adminUserId = null): array
    {
        $verification = $this->sessionService->verifyFreshForSending($adminUserId, $to);

        if (!$verification['allowed']) {
            return [
                'sent' => false,
                'blocked' => true,
                'status' => $verification['status'],
                'reason' => $verification['reason'],
            ];
        }

        $result = $this->whatsAppClient->sendMessage($to, $message);

        return [
            'sent' => !empty($result['success']),
            'blocked' => false,
            'status' => $verification['status'],
            'reason' => !empty($result['success'])
                ? 'Sent via WhatsApp SDK after ACTIVE session verification.'
                : ($result['error']['error']['message'] ?? $result['error']['message'] ?? 'WhatsApp API error.'),
            'data' => $result['data'] ?? [],
            'error' => $result['error'] ?? [],
        ];
    }
}
