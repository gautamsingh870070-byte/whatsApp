<?php

namespace Whatsapp\WhatsappSdk\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;
use Whatsapp\WhatsappSdk\Exceptions\WhatsAppException;

class TemplateService
{
    protected string $accessToken;
    protected string $wabaId;
    protected string $appId;
    protected string $apiVersion;

    public function __construct()
    {
        $this->accessToken = (string) config('whatsapp.access_token');
        $this->wabaId = (string) config('whatsapp.waba_id');
        $this->appId = (string) config('whatsapp.app_id');
        $this->apiVersion = (string) config('whatsapp.api_version', 'v25.0');
    }

    /**
     * Fetch message templates from the Meta WhatsApp Business Account.
     *
     * @param  array<string, mixed>  $query
     * @return array<int, array<string, mixed>>
     */
    public function listTemplates(array $query = []): array
    {
        $this->ensureCredentials(requireWaba: true);

        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->wabaId}/message_templates";

        try {
            $response = Http::withToken($this->accessToken)
                ->acceptJson()
                ->get($url, $query);

            if ($response->successful()) {
                return $response->json('data', []);
            }

            Log::error('WhatsApp SDK Fetch Templates Error', [
                'status' => $response->status(),
                'body' => $response->json() ?? $response->body(),
            ]);

            return [];
        } catch (Throwable $e) {
            Log::error('WhatsApp SDK Fetch Templates Exception: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Find a single template by exact name.
     *
     * @return array<string, mixed>|null
     */
    public function getTemplateByName(string $name): ?array
    {
        $templates = $this->listTemplates(['name' => $name]);

        foreach ($templates as $template) {
            if (($template['name'] ?? '') === $name) {
                return $template;
            }
        }

        return null;
    }

    /**
     * Create a new WhatsApp message template in Meta Business Manager.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createTemplate(array $data): array
    {
        $this->ensureCredentials(requireWaba: true);

        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->wabaId}/message_templates";
        $components = $this->buildComponents($data);
        $formattedName = strtolower(preg_replace('/[^a-z0-9_]/', '_', (string) ($data['name'] ?? '')) ?? '');

        $payload = [
            'name' => $formattedName,
            'language' => $data['language'] ?? 'en_US',
            'category' => strtoupper((string) ($data['category'] ?? 'UTILITY')),
            'components' => $components,
        ];

        try {
            $response = Http::withToken($this->accessToken)
                ->acceptJson()
                ->asJson()
                ->post($url, $payload);

            $body = $response->json() ?? ['raw' => $response->body()];

            if ($response->failed()) {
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
            Log::error('WhatsApp SDK Create Template Exception: ' . $e->getMessage());

            return [
                'success' => false,
                'status' => 500,
                'error' => ['message' => $e->getMessage()],
            ];
        }
    }

    /**
     * Delete a template by name from the WhatsApp Business Account.
     *
     * @return array<string, mixed>
     */
    public function deleteTemplate(string $name): array
    {
        $this->ensureCredentials(requireWaba: true);

        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->wabaId}/message_templates";

        try {
            $response = Http::withToken($this->accessToken)
                ->acceptJson()
                ->delete($url, ['name' => $name]);

            $body = $response->json() ?? ['raw' => $response->body()];

            if ($response->failed()) {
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
            Log::error('WhatsApp SDK Delete Template Exception: ' . $e->getMessage());

            return [
                'success' => false,
                'status' => 500,
                'error' => ['message' => $e->getMessage()],
            ];
        }
    }

    /**
     * Upload media via Meta's Resumable Upload API to get a template header_handle.
     */
    public function uploadTemplateMedia(string|UploadedFile $file, string $mimeType): ?string
    {
        $this->ensureCredentials(requireAppId: true);

        try {
            $isPath = is_string($file);
            $filePath = $isPath ? $file : $file->getRealPath();
            if (!$filePath || !file_exists($filePath)) {
                Log::error('WhatsApp SDK Template Media Upload Error: File does not exist.');
                return null;
            }
            $fileSize = $isPath ? filesize($filePath) : $file->getSize();

            $sessionUrl = "https://graph.facebook.com/{$this->apiVersion}/{$this->appId}/uploads"
                . "?file_length={$fileSize}&file_type=" . urlencode($mimeType);

            $sessionResponse = Http::withToken($this->accessToken)->post($sessionUrl);

            if (!$sessionResponse->successful()) {
                Log::error('WhatsApp SDK Upload Session Error', [
                    'status' => $sessionResponse->status(),
                    'body' => $sessionResponse->json() ?? $sessionResponse->body(),
                ]);

                return null;
            }

            $sessionId = $sessionResponse->json('id');
            $uploadUrl = "https://graph.facebook.com/{$this->apiVersion}/{$sessionId}";
            $fileContent = file_get_contents($filePath);

            $uploadResponse = Http::withToken($this->accessToken)
                ->withHeaders(['file_offset' => '0'])
                ->withBody($fileContent, $mimeType)
                ->post($uploadUrl);

            if ($uploadResponse->successful()) {
                return $uploadResponse->json('h');
            }

            Log::error('WhatsApp SDK Resumable Upload Error', [
                'status' => $uploadResponse->status(),
                'body' => $uploadResponse->json() ?? $uploadResponse->body(),
            ]);

            return null;
        } catch (Throwable $e) {
            Log::error('WhatsApp SDK Template Media Upload Exception: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Build Meta template components array from simplified input data.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    protected function buildComponents(array $data): array
    {
        $components = [];

        if (($data['header_type'] ?? null) === 'IMAGE' && !empty($data['header_handle'])) {
            $components[] = [
                'type' => 'HEADER',
                'format' => 'IMAGE',
                'example' => [
                    'header_handle' => [$data['header_handle']],
                ],
            ];
        } elseif (!empty($data['header_text'])) {
            $components[] = [
                'type' => 'HEADER',
                'format' => 'TEXT',
                'text' => $data['header_text'],
            ];
        }

        $bodyText = (string) ($data['body_text'] ?? '');
        $bodyComponent = [
            'type' => 'BODY',
            'text' => $bodyText,
        ];

        preg_match_all('/\{\{(\d+)\}\}/', $bodyText, $matches);
        if (!empty($matches[1])) {
            $maxVar = (int) max(array_map('intval', $matches[1]));
            $examples = [];
            for ($i = 1; $i <= $maxVar; $i++) {
                $examples[] = !empty($data['example_values'][$i])
                    ? $data['example_values'][$i]
                    : ('ExampleText' . $i);
            }
            $bodyComponent['example'] = [
                'body_text' => [$examples],
            ];
        }

        $components[] = $bodyComponent;

        if (!empty($data['footer_text'])) {
            $components[] = [
                'type' => 'FOOTER',
                'text' => $data['footer_text'],
            ];
        }

        if (($data['button_type'] ?? null) === 'URL' && !empty($data['button_text']) && !empty($data['button_url'])) {
            $components[] = [
                'type' => 'BUTTONS',
                'buttons' => [
                    [
                        'type' => 'URL',
                        'text' => $data['button_text'],
                        'url' => $data['button_url'],
                    ],
                ],
            ];
        }

        return $components;
    }

    protected function ensureCredentials(bool $requireWaba = false, bool $requireAppId = false): void
    {
        if (empty($this->accessToken)) {
            throw new WhatsAppException('WhatsApp access token is missing.', 500);
        }

        if ($requireWaba && empty($this->wabaId)) {
            throw new WhatsAppException('WhatsApp WABA ID is missing.', 500);
        }

        if ($requireAppId && empty($this->appId)) {
            throw new WhatsAppException('WhatsApp App ID is missing.', 500);
        }
    }
}

