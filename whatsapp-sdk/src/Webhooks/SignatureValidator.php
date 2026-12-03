<?php

namespace Whatsapp\WhatsappSdk\Webhooks;

class SignatureValidator
{
    /**
     * Validate Meta's X-Hub-Signature-256 header against the raw request body.
     */
    public function isValid(string $rawPayload, ?string $signatureHeader, ?string $appSecret = null): bool
    {
        $secret = $appSecret ?? (string) config('whatsapp.app_secret');

        if ($secret === '' || empty($signatureHeader)) {
            return false;
        }

        if (!str_starts_with($signatureHeader, 'sha256=')) {
            return false;
        }

        $expectedHash = 'sha256=' . hash_hmac('sha256', $rawPayload, $secret);

        return hash_equals($expectedHash, $signatureHeader);
    }

    /**
     * Validate Meta webhook GET subscription verification and return the challenge token.
     */
    public function verifyChallenge(
        ?string $mode,
        ?string $token,
        ?string $challenge,
        ?string $verifyToken = null
    ): ?string {
        $expectedToken = $verifyToken ?? (string) config('whatsapp.verify_token');

        if ($mode === 'subscribe' && $expectedToken !== '' && hash_equals($expectedToken, (string) $token)) {
            return $challenge;
        }

        return null;
    }
}

