<?php

namespace Whatsapp\WhatsappSdk\Services;

use Whatsapp\WhatsappSdk\Exceptions\WhatsAppException;

class ProjectService
{
    protected MessageService $messages;

    public function __construct(?MessageService $messages = null)
    {
        $this->messages = $messages ?? new MessageService();
    }

    /**
     * Normalize a URL or hostname into a clean lowercase domain without "www.".
     */
    public static function normalizeDomain(string $urlOrHost): string
    {
        $value = trim(strtolower($urlOrHost));
        if ($value === '') {
            return '';
        }

        if (!str_contains($value, '://')) {
            $value = 'https://' . $value;
        }

        $host = parse_url($value, PHP_URL_HOST) ?: '';
        $host = preg_replace('/^www\./i', '', $host) ?? $host;

        return trim($host, '.');
    }

    /**
     * Check whether an incoming Origin, Referer, or hostname matches the allowed domain.
     */
    public static function isDomainMatch(string $allowedDomain, ?string $incomingOriginOrHost): bool
    {
        $allowed = self::normalizeDomain($allowedDomain);
        $incoming = self::normalizeDomain((string) $incomingOriginOrHost);

        if ($allowed === '' || $incoming === '') {
            return false;
        }

        return $incoming === $allowed || str_ends_with($incoming, '.' . $allowed);
    }

    /**
     * Send a WhatsApp message using project rules (active check, domain lock, template permissions).
     *
     * @param  array<string, mixed>  $project
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function sendForProject(
        array $project,
        string $to,
        string $type = 'template',
        array $payload = [],
        ?string $requestDomain = null
    ): array {
        if (empty($project['is_active'])) {
            throw new WhatsAppException('This WhatsApp project is currently inactive.', 403);
        }

        $allowedDomain = (string) ($project['allowed_domain'] ?? '');
        if (!self::isDomainMatch($allowedDomain, $requestDomain)) {
            throw new WhatsAppException(
                "Unauthorized domain. This script/SDK is locked to '{$allowedDomain}'.",
                403
            );
        }

        if ($type === 'template') {
            $templateName = (string) ($payload['template_name'] ?? '');
            $allowedTemplates = is_array($project['allowed_templates'] ?? null)
                ? $project['allowed_templates']
                : [];

            if ($templateName === '' || !in_array($templateName, $allowedTemplates, true)) {
                throw new WhatsAppException(
                    "Template '{$templateName}' is not permitted for this project.",
                    403
                );
            }

            $language = (string) ($payload['language'] ?? 'en_US');
            $variables = is_array($payload['variables'] ?? null) ? $payload['variables'] : [];
            $mediaId = !empty($payload['media_id']) ? (string) $payload['media_id'] : null;

            return $this->messages->sendTemplateWithVariables(
                $to,
                $templateName,
                $language,
                $variables,
                $mediaId
            );
        }

        if ($type === 'text') {
            if (empty($project['allow_custom_message'])) {
                throw new WhatsAppException(
                    'Custom text messages are not permitted for this project.',
                    403
                );
            }

            $message = (string) ($payload['message'] ?? '');

            return $this->messages->sendTextMessage($to, $message);
        }

        throw new WhatsAppException("Unsupported message type '{$type}'.", 422);
    }
}

