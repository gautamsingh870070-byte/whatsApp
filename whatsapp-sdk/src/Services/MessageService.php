<?php

namespace Whatsapp\WhatsappSdk\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;
use Whatsapp\WhatsappSdk\Exceptions\WhatsAppException;

class MessageService
{
    protected string $accessToken = '';
    protected string $phoneNumberId = '';
    protected string $apiVersion = 'v25.0';
    protected ?string $apiUrl = null;
    protected string $defaultCountryCode = '91';
    protected int $timeout = 15;
    protected int $mediaTimeout = 120;

    public function __construct()
    {
        $this->refreshConfig();
    }

    /**
     * Refresh runtime configuration from Laravel config so singleton bindings stay current.
     */
    public function refreshConfig(): void
    {
        $this->accessToken = trim((string) config('whatsapp.access_token', ''));
        $this->apiVersion = trim((string) config('whatsapp.api_version', 'v25.0')) ?: 'v25.0';
        $this->phoneNumberId = trim((string) config('whatsapp.phone_number_id', ''));
        $this->apiUrl = config('whatsapp.api_url') ? trim((string) config('whatsapp.api_url')) : null;
        $this->defaultCountryCode = preg_replace('/[^0-9]/', '', (string) config('whatsapp.default_country_code', '91')) ?? '91';
        $this->timeout = max(5, (int) config('whatsapp.timeout', 15));
        $this->mediaTimeout = max(15, (int) config('whatsapp.media_timeout', 120));

        if ($this->apiUrl && preg_match('#/(v\d+\.\d+)/(\d+)/messages#', $this->apiUrl, $matches)) {
            if (!config('whatsapp.api_version')) {
                $this->apiVersion = $matches[1];
            }
            if ($this->phoneNumberId === '') {
                $this->phoneNumberId = $matches[2];
            }
        }
    }

    /**
     * Validate that required Meta Graph API credentials are present before making API calls.
     */
    protected function ensureCredentials(): void
    {
        $this->refreshConfig();

        if ($this->accessToken === '') {
            throw new WhatsAppException('WhatsApp access token is missing.', 500);
        }

        if ($this->phoneNumberId === '' && !$this->apiUrl) {
            throw new WhatsAppException('WhatsApp Phone Number ID is missing.', 500);
        }
    }

    /**
     * Send a plain text message (requires an open 24-hour customer service window).
     */
    public function sendTextMessage(string $to, string $message, bool $previewUrl = false, ?string $replyToMessageId = null): array
    {
        if (trim($message) === '') {
            throw new InvalidArgumentException('Recipient number and message are required.');
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $this->normalizePhoneNumber($to),
            'type' => 'text',
            'text' => [
                'preview_url' => $previewUrl,
                'body' => $message,
            ],
        ];

        if ($replyToMessageId !== null && trim($replyToMessageId) !== '') {
            $payload['context'] = ['message_id' => trim($replyToMessageId)];
        }

        return $this->sendPayload($payload);
    }

    /**
     * Send an approved Meta template message (works outside the 24-hour window).
     *
     * @param  array<int, array<string, mixed>>  $components
     */
    public function sendTemplateMessage(
        string $to,
        string $templateName,
        string $languageCode = 'en_US',
        array $components = []
    ): array {
        if (trim($templateName) === '') {
            throw new InvalidArgumentException('Template name is required.');
        }

        $template = [
            'name' => $templateName,
            'language' => [
                'code' => $languageCode,
            ],
        ];

        if (!empty($components)) {
            $template['components'] = $components;
        }

        return $this->sendPayload([
            'messaging_product' => 'whatsapp',
            'to' => $this->normalizePhoneNumber($to),
            'type' => 'template',
            'template' => $template,
        ]);
    }

    /**
     * Send a template message using simple body variable strings and optional header media ID.
     *
     * @param  array<int, string>  $bodyVariables
     */
    public function sendTemplateWithVariables(
        string $to,
        string $templateName,
        string $languageCode = 'en_US',
        array $bodyVariables = [],
        ?string $mediaId = null,
        string $mediaType = 'image'
    ): array {
        $components = [];

        if (!empty($mediaId)) {
            $components[] = [
                'type' => 'header',
                'parameters' => [
                    [
                        'type' => $mediaType,
                        $mediaType => ['id' => $mediaId],
                    ],
                ],
            ];
        }

        $bodyParams = [];
        foreach ($bodyVariables as $value) {
            $trimmed = trim((string) $value);
            if ($trimmed === '') {
                continue;
            }
            $bodyParams[] = [
                'type' => 'text',
                'text' => $trimmed,
            ];
        }

        if (!empty($bodyParams)) {
            $components[] = [
                'type' => 'body',
                'parameters' => $bodyParams,
            ];
        }

        return $this->sendTemplateMessage($to, $templateName, $languageCode, $components);
    }

    /**
     * Send a media message (image, video, document, audio, or sticker) by media ID or URL.
     */
    public function sendMediaMessage(
        string $to,
        string $mediaIdOrUrl,
        string $mediaType = 'image',
        ?string $caption = null,
        ?string $fileName = null,
        bool $isUrl = false
    ): array {
        $allowedTypes = ['image', 'video', 'document', 'audio', 'sticker'];
        if (!in_array($mediaType, $allowedTypes, true)) {
            throw new InvalidArgumentException("Unsupported media type: {$mediaType}");
        }

        if (trim($mediaIdOrUrl) === '') {
            throw new InvalidArgumentException('Media ID or URL is required.');
        }

        $mediaObject = [$isUrl ? 'link' : 'id' => $mediaIdOrUrl];

        if ($mediaType === 'document' && !empty($fileName)) {
            $mediaObject['filename'] = $fileName;
        }

        if (!in_array($mediaType, ['sticker', 'audio'], true) && !empty($caption)) {
            $mediaObject['caption'] = $caption;
        }

        return $this->sendPayload([
            'messaging_product' => 'whatsapp',
            'to' => $this->normalizePhoneNumber($to),
            'type' => $mediaType,
            $mediaType => $mediaObject,
        ]);
    }

    /**
     * Send an interactive reply-button message.
     *
     * @param  array<int, array{id: string, title: string}>  $buttons
     * @param  array<string, mixed>|null  $header
     */
    public function sendInteractiveButtons(
        string $to,
        string $bodyText,
        array $buttons,
        ?array $header = null,
        ?string $footerText = null,
        ?string $replyToMessageId = null
    ): array {
        if (trim($bodyText) === '') {
            throw new InvalidArgumentException('Interactive message body text is required.');
        }

        if (empty($buttons)) {
            throw new InvalidArgumentException('At least one interactive button is required.');
        }

        $formattedButtons = [];
        foreach (array_slice($buttons, 0, 3) as $index => $button) {
            $btnId = trim((string) ($button['id'] ?? ('btn_' . ($index + 1))));
            $btnTitle = trim((string) ($button['title'] ?? 'Option'));
            $formattedButtons[] = [
                'type' => 'reply',
                'reply' => [
                    'id' => mb_substr($btnId !== '' ? $btnId : ('btn_' . ($index + 1)), 0, 256),
                    'title' => mb_substr($btnTitle !== '' ? $btnTitle : 'Option', 0, 20),
                ],
            ];
        }

        $interactive = [
            'type' => 'button',
            'body' => ['text' => $bodyText],
            'action' => ['buttons' => $formattedButtons],
        ];

        if (!empty($header)) {
            $interactive['header'] = $header;
        }

        if (!empty($footerText)) {
            $interactive['footer'] = ['text' => $footerText];
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $this->normalizePhoneNumber($to),
            'type' => 'interactive',
            'interactive' => $interactive,
        ];

        if ($replyToMessageId !== null && trim($replyToMessageId) !== '') {
            $payload['context'] = ['message_id' => trim($replyToMessageId)];
        }

        return $this->sendPayload($payload);
    }

    /**
     * Send an interactive list message (up to 10 total rows across sections).
     *
     * @param  array<int, array{title?: string, rows: array<int, array{id: string, title: string, description?: string}>}>  $sections
     * @param  array<string, mixed>|null  $header
     */
    public function sendInteractiveList(
        string $to,
        string $bodyText,
        string $buttonText,
        array $sections,
        ?array $header = null,
        ?string $footerText = null,
        ?string $replyToMessageId = null
    ): array {
        if (trim($bodyText) === '') {
            throw new InvalidArgumentException('Interactive list body text is required.');
        }

        if (empty($sections)) {
            throw new InvalidArgumentException('At least one interactive list section is required.');
        }

        $formattedSections = [];
        $remainingRows = 10;

        foreach ($sections as $section) {
            if ($remainingRows <= 0) {
                break;
            }
            $rows = [];
            foreach (($section['rows'] ?? []) as $index => $row) {
                if ($remainingRows <= 0) {
                    break;
                }
                $rowId = trim((string) ($row['id'] ?? ('row_' . ($index + 1))));
                $rowTitle = trim((string) ($row['title'] ?? 'Option'));
                $formattedRow = [
                    'id' => mb_substr($rowId !== '' ? $rowId : ('row_' . ($index + 1)), 0, 200),
                    'title' => mb_substr($rowTitle !== '' ? $rowTitle : 'Option', 0, 24),
                ];
                if (!empty($row['description'])) {
                    $formattedRow['description'] = mb_substr(trim((string) $row['description']), 0, 72);
                }
                $rows[] = $formattedRow;
                $remainingRows--;
            }

            if (!empty($rows)) {
                $formattedSection = ['rows' => $rows];
                if (!empty($section['title'])) {
                    $formattedSection['title'] = mb_substr(trim((string) $section['title']), 0, 24);
                }
                $formattedSections[] = $formattedSection;
            }
        }

        if (empty($formattedSections)) {
            throw new InvalidArgumentException('At least one interactive list row is required.');
        }

        $interactive = [
            'type' => 'list',
            'body' => ['text' => $bodyText],
            'action' => [
                'button' => mb_substr(trim($buttonText) !== '' ? trim($buttonText) : 'Select', 0, 20),
                'sections' => $formattedSections,
            ],
        ];

        if (!empty($header)) {
            $interactive['header'] = $header;
        }

        if (!empty($footerText)) {
            $interactive['footer'] = ['text' => $footerText];
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $this->normalizePhoneNumber($to),
            'type' => 'interactive',
            'interactive' => $interactive,
        ];

        if ($replyToMessageId !== null && trim($replyToMessageId) !== '') {
            $payload['context'] = ['message_id' => trim($replyToMessageId)];
        }

        return $this->sendPayload($payload);
    }

    /**
     * Send a custom text, media, or interactive campaign message.
     */
    public function sendCustomMessage(
        string $to,
        string $text = '',
        ?string $mediaId = null,
        ?string $mediaType = null,
        ?string $visitUrl = null,
        ?string $callNumber = null,
        ?string $fileName = null
    ): array {
        if ($visitUrl || $callNumber) {
            $buttons = [];
            if ($visitUrl) {
                $buttons[] = ['id' => 'btn_1', 'title' => 'Visit'];
            }
            if ($callNumber) {
                $buttons[] = ['id' => 'btn_2', 'title' => 'Call'];
            }

            $header = null;
            if ($mediaId && $mediaType) {
                $headerMedia = ['id' => $mediaId];
                if ($mediaType === 'document' && !empty($fileName)) {
                    $headerMedia['filename'] = $fileName;
                }
                $header = [
                    'type' => $mediaType,
                    $mediaType => $headerMedia,
                ];
            }

            return $this->sendInteractiveButtons($to, $text, $buttons, $header);
        }

        if ($mediaId && $mediaType) {
            return $this->sendMediaMessage($to, $mediaId, $mediaType, $text, $fileName);
        }

        return $this->sendTextMessage($to, $text);
    }

    /**
     * Send a vCard contact message.
     */
    public function sendContact(string $to, string $name, string $phone): array
    {
        return $this->sendPayload([
            'messaging_product' => 'whatsapp',
            'to' => $this->normalizePhoneNumber($to),
            'type' => 'contacts',
            'contacts' => [
                [
                    'name' => [
                        'formatted_name' => $name,
                        'first_name' => $name,
                    ],
                    'phones' => [
                        [
                            'phone' => preg_replace('/[^0-9+]/', '', $phone),
                            'type' => 'WORK',
                        ],
                    ],
                ],
            ],
        ]);
    }

    /**
     * Upload a local file or UploadedFile to WhatsApp Media API and return its media ID.
     */
    public function uploadMedia(string|UploadedFile $file, string $mimeType): ?string
    {
        $this->ensureCredentials();

        try {
            $isPath = is_string($file);
            $filePath = $isPath ? $file : $file->getRealPath();
            $fileName = $isPath ? basename($file) : $file->getClientOriginalName();

            if (!$filePath || !file_exists($filePath)) {
                Log::error('WhatsApp SDK Media Upload Error: File does not exist.', ['path' => $filePath]);
                return null;
            }

            if ($mimeType === 'application/pdf' && !str_ends_with(strtolower($fileName), '.pdf')) {
                $fileName = 'document.pdf';
            }

            if (str_starts_with($mimeType, 'image/') && !preg_match('/\.(jpe?g|png|gif|webp)$/i', $fileName)) {
                $fileName .= '.jpeg';
            }

            if (str_starts_with($mimeType, 'video/')) {
                if (!preg_match('/\.(mp4|3gp|3gpp)$/i', $fileName)) {
                    $fileName .= '.mp4';
                }
                if (!in_array($mimeType, ['video/mp4', 'video/3gpp'], true)) {
                    $mimeType = 'video/mp4';
                }
            }

            $uploadUrl = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/media";

            $response = Http::withToken($this->accessToken)
                ->timeout($this->mediaTimeout)
                ->attach('file', file_get_contents($filePath), $fileName, ['Content-Type' => $mimeType])
                ->post($uploadUrl, ['messaging_product' => 'whatsapp']);

            if ($response->successful()) {
                return $response->json('id');
            }

            Log::error('WhatsApp SDK Media Upload Error', [
                'status' => $response->status(),
                'body' => $response->json() ?? $response->body(),
            ]);

            return null;
        } catch (Throwable $e) {
            Log::error('WhatsApp SDK Media Upload Exception: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Retrieve a temporary download URL for a WhatsApp media ID.
     */
    public function getMediaUrl(string $mediaId): ?string
    {
        $this->ensureCredentials();

        try {
            $response = Http::withToken($this->accessToken)
                ->timeout($this->timeout)
                ->acceptJson()
                ->get("https://graph.facebook.com/{$this->apiVersion}/{$mediaId}");

            if ($response->successful()) {
                return $response->json('url');
            }

            Log::warning('WhatsApp SDK Media URL Lookup Failed', [
                'media_id' => $mediaId,
                'status' => $response->status(),
            ]);
        } catch (Throwable $e) {
            Log::error('WhatsApp SDK Media URL Exception: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Download binary media content from Meta WhatsApp Cloud API using a media ID.
     *
     * @return array{content: string, mime_type: ?string}|null
     */
    public function downloadMedia(string $mediaId): ?array
    {
        $url = $this->getMediaUrl($mediaId);
        if (!$url) {
            return null;
        }

        try {
            $response = Http::withToken($this->accessToken)
                ->timeout($this->mediaTimeout)
                ->get($url);

            if ($response->successful()) {
                return [
                    'content' => $response->body(),
                    'mime_type' => $response->header('Content-Type'),
                ];
            }
        } catch (Throwable $e) {
            Log::error('WhatsApp SDK Media Download Exception: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Mark an incoming WhatsApp message as read.
     */
    public function markAsRead(string $messageId): array
    {
        return $this->sendPayload([
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $messageId,
        ]);
    }

    /**
     * Fetch the active WhatsApp Business phone number metadata from Meta Graph API.
     *
     * @return array{phone_number_id: string, display_phone_number: ?string, digits: string, verified_name: ?string}
     */
    public function getBusinessPhoneInfo(): array
    {
        $this->refreshConfig();

        $fallback = [
            'phone_number_id' => $this->phoneNumberId,
            'display_phone_number' => null,
            'digits' => preg_replace('/[^0-9]/', '', (string) config('whatsapp.business_phone', '')) ?? '',
            'verified_name' => null,
        ];

        if ($this->accessToken === '' || $this->phoneNumberId === '') {
            return $fallback;
        }

        $cacheKey = 'whatsapp_sdk_business_phone_' . $this->phoneNumberId;

        return Cache::remember($cacheKey, 3600, function () use ($fallback) {
            try {
                $response = Http::withToken($this->accessToken)
                    ->timeout($this->timeout)
                    ->acceptJson()
                    ->get("https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}", [
                        'fields' => 'id,display_phone_number,verified_name',
                    ]);

                if ($response->successful()) {
                    $display = $response->json('display_phone_number');
                    $digits = preg_replace('/[^0-9]/', '', (string) $display) ?? '';

                    return [
                        'phone_number_id' => $this->phoneNumberId,
                        'display_phone_number' => $display,
                        'digits' => $digits !== '' ? $digits : $fallback['digits'],
                        'verified_name' => $response->json('verified_name'),
                    ];
                }
            } catch (Throwable $e) {
                Log::warning('WhatsApp SDK Business Phone Lookup Failed: ' . $e->getMessage());
            }

            return $fallback;
        });
    }

    /**
     * Get the active WhatsApp Business phone number in digit-only format (e.g. 919411019945).
     */
    public function getBusinessPhoneNumber(): string
    {
        return $this->getBusinessPhoneInfo()['digits'] ?? '';
    }

    /**
     * Verify (cached for 2 minutes) whether the system's WhatsApp Business token is connected.
     */
    public function isSystemConnected(): bool
    {
        $this->refreshConfig();

        if ($this->accessToken === '' || $this->phoneNumberId === '') {
            return false;
        }

        $cacheKey = 'whatsapp_sdk_system_connected_' . md5($this->phoneNumberId . $this->accessToken);

        return (bool) Cache::remember($cacheKey, 120, function () {
            try {
                $response = Http::withToken($this->accessToken)
                    ->timeout(5)
                    ->acceptJson()
                    ->get("https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}", [
                        'fields' => 'id',
                    ]);

                return $response->successful();
            } catch (Throwable $e) {
                return false;
            }
        });
    }

    /**
     * Normalize phone number to international digit-only format.
     */
    public function normalizePhoneNumber(string $phone): string
    {
        $this->refreshConfig();

        $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';

        if ($digits === '') {
            throw new InvalidArgumentException('A valid recipient phone number is required.');
        }

        if (strlen($digits) === 11 && str_starts_with($digits, '0') && $this->defaultCountryCode !== '') {
            $digits = substr($digits, 1);
        }

        if (strlen($digits) === 10 && $this->defaultCountryCode !== '') {
            return $this->defaultCountryCode . $digits;
        }

        return $digits;
    }

    /**
     * Validate whether a phone number normalizes to a valid E.164 WhatsApp number (7-15 digits, non-zero start).
     */
    public function isValidWhatsAppPhone(?string $phone): bool
    {
        if ($phone === null || trim($phone) === '') {
            return false;
        }

        try {
            $normalized = $this->normalizePhoneNumber($phone);
        } catch (InvalidArgumentException) {
            return false;
        }

        return preg_match('/^[1-9]\d{6,14}$/', $normalized) === 1;
    }

    /**
     * Build a WhatsApp Click-to-Chat URL (never calls Graph API).
     * Format: https://wa.me/PHONE_NUMBER?text=ENCODED_MESSAGE
     */
    public function buildClickToChatUrl(string $phone, ?string $message = null): string
    {
        $normalized = $this->normalizePhoneNumber($phone);

        if (preg_match('/^[1-9]\d{6,14}$/', $normalized) !== 1) {
            throw new InvalidArgumentException('A valid WhatsApp phone number (7-15 digits with country code) is required.');
        }

        $url = 'https://wa.me/' . $normalized;
        $trimmedMessage = $message !== null ? trim($message) : '';

        if ($trimmedMessage !== '') {
            $url .= '?text=' . rawurlencode($trimmedMessage);
        }

        return $url;
    }

    /**
     * Send a JSON payload to the WhatsApp Cloud API messages endpoint.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function sendPayload(array $payload): array
    {
        $this->ensureCredentials();

        try {
            $response = Http::withToken($this->accessToken)
                ->timeout($this->timeout)
                ->acceptJson()
                ->asJson()
                ->post($this->messagesUrl(), $payload);

            $body = $response->json() ?? ['raw' => $response->body()];

            if ($response->failed()) {
                Log::warning('WhatsApp SDK API Error', [
                    'status' => $response->status(),
                    'to' => $payload['to'] ?? null,
                    'type' => $payload['type'] ?? null,
                    'error' => $body,
                ]);

                return [
                    'success' => false,
                    'status' => $response->status(),
                    'error' => $body,
                ];
            }

            return [
                'success' => true,
                'status' => $response->status(),
                'data' => $body,
            ];
        } catch (Throwable $e) {
            Log::error('WhatsApp SDK Request Exception: ' . $e->getMessage());

            return [
                'success' => false,
                'status' => 500,
                'error' => ['message' => $e->getMessage()],
            ];
        }
    }

    protected function messagesUrl(): string
    {
        return $this->apiUrl ?: "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/messages";
    }
}
