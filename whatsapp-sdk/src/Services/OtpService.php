<?php

namespace Whatsapp\WhatsappSdk\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class OtpService
{
    protected MessageService $messages;

    public function __construct(?MessageService $messages = null)
    {
        $this->messages = $messages ?? new MessageService();
    }

    /**
     * Generate and send a 6-digit OTP using an approved Meta WhatsApp Authentication Template.
     *
     * @return array<string, mixed>
     */
    public function sendOtp(
        string $phoneNumber,
        ?string $templateName = null,
        ?string $languageCode = null,
        ?string $scope = null
    ): array {
        $normalizedPhone = $this->normalizeAndValidateMobile($phoneNumber);
        $scopeKey = $this->normalizeScope($scope);

        $template = trim((string) ($templateName ?: config('whatsapp.otp.template_name', '')));
        $isLocalMode = app()->environment('local');
        $allowLocalTextFallback = $isLocalMode && (bool) config('whatsapp.otp.local_text_fallback', true);
        $allowLocalDemoFallback = $isLocalMode && (bool) config('whatsapp.otp.local_demo_fallback', true);

        if ($template === '' && !$allowLocalTextFallback) {
            return [
                'success' => false,
                'status' => 422,
                'error_code' => 'OTP_TEMPLATE_NOT_CONFIGURED',
                'message' => 'Approved WhatsApp Authentication template is not configured.',
            ];
        }

        $language = trim((string) ($languageCode ?: config('whatsapp.otp.template_language', 'en_US'))) ?: 'en_US';
        $cooldownSeconds = max(1, (int) config('whatsapp.otp.resend_cooldown_seconds', 60));
        $expirySeconds = max(60, (int) config('whatsapp.otp.expiry_seconds', 300));
        $maxAttempts = max(1, (int) config('whatsapp.otp.max_attempts', 5));
        $rateLimitMax = max(1, (int) config('whatsapp.otp.rate_limit_max', 5));
        $rateDecaySeconds = max(60, (int) config('whatsapp.otp.rate_limit_decay_seconds', 900));

        // 1. Check resend cooldown against previous active OTP
        $otpKey = $this->otpCacheKey($normalizedPhone, $scopeKey);
        $existing = Cache::get($otpKey);
        if (is_array($existing) && !empty($existing['cooldown_until'])) {
            $retryAfter = (int) $existing['cooldown_until'] - time();
            if ($retryAfter > 0) {
                return [
                    'success' => false,
                    'status' => 429,
                    'error_code' => 'OTP_COOLDOWN_ACTIVE',
                    'retry_after' => $retryAfter,
                    'message' => "Please wait {$retryAfter} seconds before requesting another OTP.",
                ];
            }
        }

        // 2. Rate-limit repeated OTP requests
        $rateKey = $this->rateCacheKey($normalizedPhone, $scopeKey);
        $rateData = Cache::get($rateKey);
        $now = time();
        if (!is_array($rateData) || ($rateData['reset_at'] ?? 0) <= $now) {
            $rateData = [
                'count' => 0,
                'reset_at' => $now + $rateDecaySeconds,
            ];
        }

        if (($rateData['count'] ?? 0) >= $rateLimitMax) {
            $retryAfter = max(1, (int) $rateData['reset_at'] - $now);
            return [
                'success' => false,
                'status' => 429,
                'error_code' => 'OTP_RATE_LIMITED',
                'retry_after' => $retryAfter,
                'message' => 'Too many OTP requests. Please try again later.',
            ];
        }

        // 3. Generate cryptographically secure 6-digit OTP and store ONLY its hash (invalidating prior OTP)
        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otpHash = $this->hashOtp($normalizedPhone, $scopeKey, $otp);

        $record = [
            'hash' => $otpHash,
            'attempts' => 0,
            'max_attempts' => $maxAttempts,
            'created_at' => $now,
            'expires_at' => $now + $expirySeconds,
            'cooldown_until' => $now + $cooldownSeconds,
        ];

        // 4. Send OTP via approved Meta Authentication Template (or local dev fallback when unconfigured)
        $rateData['count'] = ($rateData['count'] ?? 0) + 1;
        Cache::put($rateKey, $rateData, max(1, (int) $rateData['reset_at'] - $now));
        Cache::put($otpKey, $record, $expirySeconds);

        $usedLocalTextFallback = false;
        if ($template !== '') {
            $components = [
                [
                    'type' => 'body',
                    'parameters' => [
                        ['type' => 'text', 'text' => $otp],
                    ],
                ],
            ];

            if (config('whatsapp.otp.copy_code_button', true)) {
                $components[] = [
                    'type' => 'button',
                    'sub_type' => 'url',
                    'index' => '0',
                    'parameters' => [
                        ['type' => 'text', 'text' => $otp],
                    ],
                ];
            }

            $apiResult = $this->messages->sendTemplateMessage(
                $normalizedPhone,
                $template,
                $language,
                $components
            );
        } else {
            $usedLocalTextFallback = true;
            $apiResult = $this->messages->sendTextMessage(
                $normalizedPhone,
                "Your verification OTP is {$otp}. Valid for 5 minutes. Do not share it with anyone."
            );
        }

        if (empty($apiResult['success'])) {
            if ($allowLocalDemoFallback && ($usedLocalTextFallback || in_array((int) ($apiResult['error']['error']['code'] ?? 0), [132001, 132015, 131030, 131047], true))) {
                $demoOtp = $otp;
                $otp = '';

                return [
                    'success' => true,
                    'status' => 200,
                    'phone' => $normalizedPhone,
                    'masked_phone' => $this->maskPhone($normalizedPhone),
                    'expires_in' => $expirySeconds,
                    'resend_after' => $cooldownSeconds,
                    'delivery_mode' => 'local_test_preview',
                    'local_test_otp' => $demoOtp,
                    'message' => "Local test OTP generated ({$demoOtp}). Configure approved WHATSAPP_OTP_TEMPLATE for live delivery.",
                ];
            }

            $otp = '';
            Cache::forget($otpKey);

            $errorCode = $apiResult['error']['error']['code'] ?? null;
            $apiMessage = $apiResult['error']['error']['message']
                ?? $apiResult['error']['message']
                ?? 'Failed to deliver WhatsApp OTP.';

            Log::warning('WhatsApp SDK OTP Send Failed', [
                'phone' => $this->maskPhone($normalizedPhone),
                'template' => $template ?: 'local_text_fallback',
                'status' => $apiResult['status'] ?? 500,
                'meta_error_code' => $errorCode,
            ]);

            return [
                'success' => false,
                'status' => (int) ($apiResult['status'] ?? 500),
                'error_code' => $this->mapMetaErrorCode($errorCode),
                'meta_error_code' => $errorCode,
                'message' => $this->friendlyMetaErrorMessage($errorCode, $apiMessage),
                'error' => $apiResult['error'] ?? null,
            ];
        }

        $otp = '';
        $messageId = $apiResult['data']['messages'][0]['id'] ?? null;

        Log::info('WhatsApp SDK OTP Dispatched', [
            'phone' => $this->maskPhone($normalizedPhone),
            'template' => $template ?: 'local_text_fallback',
            'message_id' => $messageId,
        ]);

        return [
            'success' => true,
            'status' => (int) ($apiResult['status'] ?? 200),
            'phone' => $normalizedPhone,
            'masked_phone' => $this->maskPhone($normalizedPhone),
            'expires_in' => $expirySeconds,
            'resend_after' => $cooldownSeconds,
            'message_id' => $messageId,
            'delivery_mode' => $usedLocalTextFallback ? 'local_whatsapp_text' : 'authentication_template',
            'message' => 'OTP sent to your WhatsApp number.',
        ];
    }

    /**
     * Verify a 6-digit OTP securely in constant time with attempt limits and single-use consumption.
     *
     * @return array<string, mixed>
     */
    public function verifyOtp(string $phoneNumber, string $otp, ?string $scope = null): array
    {
        $normalizedPhone = $this->normalizeAndValidateMobile($phoneNumber);
        $scopeKey = $this->normalizeScope($scope);
        $cleanOtp = preg_replace('/\D/', '', $otp) ?? '';

        if (strlen($cleanOtp) !== 6) {
            return [
                'success' => false,
                'verified' => false,
                'status' => 422,
                'error_code' => 'OTP_INVALID_FORMAT',
                'message' => 'Please enter a valid 6-digit OTP.',
            ];
        }

        $otpKey = $this->otpCacheKey($normalizedPhone, $scopeKey);
        $record = Cache::get($otpKey);

        if (!is_array($record) || empty($record['hash'])) {
            return [
                'success' => false,
                'verified' => false,
                'status' => 400,
                'error_code' => 'OTP_NOT_FOUND_OR_EXPIRED',
                'message' => 'OTP has expired or was not requested. Please request a new OTP.',
            ];
        }

        $now = time();
        if (($record['expires_at'] ?? 0) < $now) {
            Cache::forget($otpKey);
            return [
                'success' => false,
                'verified' => false,
                'status' => 400,
                'error_code' => 'OTP_EXPIRED',
                'message' => 'OTP has expired. Please request a new OTP.',
            ];
        }

        $attempts = (int) ($record['attempts'] ?? 0);
        $maxAttempts = max(1, (int) ($record['max_attempts'] ?? 5));

        if ($attempts >= $maxAttempts) {
            Cache::forget($otpKey);
            return [
                'success' => false,
                'verified' => false,
                'status' => 429,
                'error_code' => 'OTP_MAX_ATTEMPTS_EXCEEDED',
                'message' => 'Maximum OTP attempts exceeded. Please request a new OTP.',
            ];
        }

        $candidateHash = $this->hashOtp($normalizedPhone, $scopeKey, $cleanOtp);

        if (!hash_equals((string) $record['hash'], $candidateHash)) {
            $attempts++;
            $remaining = max(0, $maxAttempts - $attempts);

            if ($remaining === 0) {
                Cache::forget($otpKey);
                return [
                    'success' => false,
                    'verified' => false,
                    'status' => 429,
                    'error_code' => 'OTP_MAX_ATTEMPTS_EXCEEDED',
                    'remaining_attempts' => 0,
                    'message' => 'Incorrect OTP. Maximum attempts exceeded; please request a new OTP.',
                ];
            }

            $record['attempts'] = $attempts;
            $remainingTtl = max(1, (int) $record['expires_at'] - $now);
            Cache::put($otpKey, $record, $remainingTtl);

            return [
                'success' => false,
                'verified' => false,
                'status' => 422,
                'error_code' => 'OTP_INCORRECT',
                'remaining_attempts' => $remaining,
                'message' => "Incorrect OTP. {$remaining} attempt(s) remaining.",
            ];
        }

        // Single-use: consume OTP immediately so it cannot be reused
        Cache::forget($otpKey);

        $verificationToken = 'wav_' . bin2hex(random_bytes(24));
        $sessionTtl = max(300, (int) config('whatsapp.otp.verified_session_ttl_seconds', 86400));
        Cache::put($this->verifiedSessionCacheKey($verificationToken, $scopeKey), [
            'phone' => $normalizedPhone,
            'verified_at' => now()->toIso8601String(),
        ], $sessionTtl);

        Log::info('WhatsApp SDK OTP Verified', [
            'phone' => $this->maskPhone($normalizedPhone),
        ]);

        return [
            'success' => true,
            'verified' => true,
            'status' => 200,
            'phone' => $normalizedPhone,
            'verified_at' => now()->toIso8601String(),
            'verification_token' => $verificationToken,
            'message' => 'Mobile number verified successfully.',
        ];
    }

    /**
     * Resolve a verified phone session from a verification token issued by verifyOtp().
     *
     * @return array{phone: string, verified_at: string}|null
     */
    public function resolveVerifiedSession(string $verificationToken, ?string $scope = null): ?array
    {
        $token = trim($verificationToken);
        if ($token === '') {
            return null;
        }

        $data = Cache::get($this->verifiedSessionCacheKey($token, $this->normalizeScope($scope)));

        return is_array($data) && !empty($data['phone']) ? $data : null;
    }

    /**
     * Resend an OTP (enforces 60-second cooldown and invalidates previous OTP).
     *
     * @return array<string, mixed>
     */
    public function resendOtp(
        string $phoneNumber,
        ?string $templateName = null,
        ?string $languageCode = null,
        ?string $scope = null
    ): array {
        return $this->sendOtp($phoneNumber, $templateName, $languageCode, $scope);
    }

    /**
     * Normalize and validate phone number (enforcing Indian mobile rules for +91 numbers).
     */
    public function normalizeAndValidateMobile(string $phoneNumber): string
    {
        $normalized = $this->messages->normalizePhoneNumber($phoneNumber);

        if (!$this->messages->isValidWhatsAppPhone($normalized)) {
            throw new InvalidArgumentException('Please enter a valid mobile number with country code.');
        }

        $strictIndian = (bool) config('whatsapp.otp.strict_indian_mobile', true);
        if (($strictIndian || str_starts_with($normalized, '91')) && str_starts_with($normalized, '91')) {
            if (preg_match('/^91[6-9]\d{9}$/', $normalized) !== 1) {
                throw new InvalidArgumentException('Please enter a valid 10-digit Indian mobile number.');
            }
        }

        return $normalized;
    }

    protected function hashOtp(string $normalizedPhone, string $scope, string $otp): string
    {
        $secret = (string) config('app.key', 'whatsapp-sdk-otp-fallback-key');
        return hash_hmac('sha256', $normalizedPhone . '|' . $scope . '|' . $otp, $secret);
    }

    protected function normalizeScope(?string $scope): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9_\-:]/', '', (string) $scope) ?? '';
        return $clean !== '' ? $clean : 'default';
    }

    protected function otpCacheKey(string $normalizedPhone, string $scope): string
    {
        return 'whatsapp_sdk_otp:' . sha1($scope . ':' . $normalizedPhone);
    }

    protected function rateCacheKey(string $normalizedPhone, string $scope): string
    {
        return 'whatsapp_sdk_otp_rate:' . sha1($scope . ':' . $normalizedPhone);
    }

    protected function verifiedSessionCacheKey(string $token, string $scope): string
    {
        return 'whatsapp_sdk_verified_session:' . sha1($scope . ':' . hash('sha256', $token));
    }

    protected function maskPhone(string $phone): string
    {
        $len = strlen($phone);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }
        return substr($phone, 0, 2) . str_repeat('*', max(0, $len - 6)) . substr($phone, -4);
    }

    protected function mapMetaErrorCode(mixed $code): string
    {
        return match ((int) $code) {
            132001, 132015, 132000 => 'OTP_TEMPLATE_UNAPPROVED',
            131026 => 'RECIPIENT_NOT_ON_WHATSAPP',
            131030 => 'RECIPIENT_NOT_IN_ALLOWED_LIST',
            131056 => 'META_RATE_LIMITED',
            default => 'WHATSAPP_API_FAILURE',
        };
    }

    protected function friendlyMetaErrorMessage(mixed $code, string $fallback): string
    {
        return match ((int) $code) {
            132001, 132015 => 'WhatsApp OTP template is missing or not approved in Meta Business Manager.',
            131026 => 'This mobile number is not registered on WhatsApp or cannot receive WhatsApp messages.',
            131030 => 'This number is not added to the Meta test allowed recipient list.',
            131056 => 'Too many WhatsApp messages sent to this number. Please try again later.',
            default => $fallback,
        };
    }
}
