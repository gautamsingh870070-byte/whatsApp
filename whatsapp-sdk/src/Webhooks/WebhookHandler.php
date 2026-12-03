<?php

namespace Whatsapp\WhatsappSdk\Webhooks;

class WebhookHandler
{
    /**
     * Parse a Meta WhatsApp webhook payload into normalized messages and status events.
     *
     * @param  array<string, mixed>  $payload
     * @return array{messages: array<int, array<string, mixed>>, statuses: array<int, array<string, mixed>>}
     */
    public function parse(array $payload): array
    {
        return [
            'messages' => $this->extractMessages($payload),
            'statuses' => $this->extractStatuses($payload),
        ];
    }

    /**
     * Extract normalized incoming customer messages from a webhook payload.
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, array<string, mixed>>
     */
    public function extractMessages(array $payload): array
    {
        $parsedMessages = [];

        foreach ($this->iterChanges($payload) as $value) {
            $contactsByWaId = [];
            $defaultSenderName = $value['contacts'][0]['profile']['name'] ?? 'Customer';
            foreach ($value['contacts'] ?? [] as $contact) {
                $waId = $contact['wa_id'] ?? null;
                if ($waId) {
                    $contactsByWaId[(string) $waId] = $contact['profile']['name'] ?? 'Customer';
                }
            }
            $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;

            foreach ($value['messages'] ?? [] as $message) {
                $from = (string) ($message['from'] ?? '');
                $senderName = $contactsByWaId[$from] ?? $defaultSenderName;
                $parsedMessages[] = $this->normalizeMessage($message, $senderName, $phoneNumberId);
            }
        }

        return $parsedMessages;
    }

    /**
     * Extract message delivery/read/failed status updates (including Meta error codes).
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, array<string, mixed>>
     */
    public function extractStatuses(array $payload): array
    {
        $statuses = [];

        foreach ($this->iterChanges($payload) as $value) {
            foreach ($value['statuses'] ?? [] as $status) {
                $errors = $status['errors'] ?? [];
                $firstError = $errors[0] ?? null;

                $statuses[] = [
                    'id' => $status['id'] ?? null,
                    'status' => $status['status'] ?? null,
                    'recipient_id' => $status['recipient_id'] ?? null,
                    'timestamp' => $status['timestamp'] ?? null,
                    'error_code' => $firstError['code'] ?? null,
                    'error_title' => $firstError['title'] ?? null,
                    'error_message' => $firstError['message'] ?? null,
                    'errors' => $errors,
                ];
            }
        }

        return $statuses;
    }

    /**
     * Yield each change value object in the webhook payload.
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, array<string, mixed>>
     */
    protected function iterChanges(array $payload): array
    {
        $values = [];

        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $field = $change['field'] ?? 'messages';
                if ($field === 'messages' && isset($change['value']) && is_array($change['value'])) {
                    $values[] = $change['value'];
                }
            }
        }

        return $values;
    }

    /**
     * Normalize a single incoming Meta message payload.
     *
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    protected function normalizeMessage(array $message, string $senderName, ?string $phoneNumberId = null): array
    {
        $type = $message['type'] ?? 'text';
        $text = null;
        $media = null;
        $interactiveMeta = null;
        $buttonPayload = null;

        switch ($type) {
            case 'text':
                $text = $message['text']['body'] ?? '';
                break;

            case 'image':
            case 'video':
            case 'document':
            case 'audio':
            case 'sticker':
                $mediaData = $message[$type] ?? [];
                $media = [
                    'media_id' => $mediaData['id'] ?? null,
                    'mime_type' => $mediaData['mime_type'] ?? null,
                    'caption' => $mediaData['caption'] ?? '',
                    'filename' => $mediaData['filename'] ?? null,
                    'sha256' => $mediaData['sha256'] ?? null,
                    'voice' => $mediaData['voice'] ?? false,
                ];
                $text = $mediaData['caption'] ?? '';
                break;

            case 'location':
                $media = $message['location'] ?? [];
                $text = $media['name'] ?? trim(($media['latitude'] ?? '') . ', ' . ($media['longitude'] ?? ''), ', ');
                break;

            case 'interactive':
                $interactive = $message['interactive'] ?? [];
                $subtype = $interactive['type'] ?? null;
                $reply = $interactive['button_reply'] ?? $interactive['list_reply'] ?? [];
                $interactiveMeta = [
                    'type' => $subtype,
                    'id' => $reply['id'] ?? null,
                    'title' => $reply['title'] ?? null,
                    'description' => $reply['description'] ?? null,
                ];
                $text = $reply['title'] ?? '';
                break;

            case 'button':
                $buttonPayload = $message['button']['payload'] ?? null;
                $text = $message['button']['text'] ?? '';
                break;
        }

        return [
            'id' => $message['id'] ?? null,
            'from' => $message['from'] ?? null,
            'sender_name' => $senderName,
            'phone_number_id' => $phoneNumberId,
            'type' => $type,
            'text' => $text,
            'media' => $media,
            'interactive' => $interactiveMeta,
            'button_payload' => $buttonPayload,
            'context_message_id' => $message['context']['id'] ?? null,
            'timestamp' => $message['timestamp'] ?? null,
            'raw' => $message,
        ];
    }
}

