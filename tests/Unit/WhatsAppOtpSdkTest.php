<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Tests\TestCase;
use Whatsapp\WhatsappSdk\WhatsAppClient;

class WhatsAppOtpSdkTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Config::set('whatsapp.access_token', 'test_token');
        Config::set('whatsapp.phone_number_id', '1234567890');
        Config::set('whatsapp.api_url', null);
        Config::set('whatsapp.otp.template_name', 'auth_otp_tpl');
        Config::set('whatsapp.otp.template_language', 'en_US');
        Config::set('whatsapp.otp.copy_code_button', true);
        Config::set('whatsapp.otp.expiry_seconds', 300);
        Config::set('whatsapp.otp.max_attempts', 5);
        Config::set('whatsapp.otp.resend_cooldown_seconds', 60);
        Config::set('whatsapp.otp.rate_limit_max', 5);
        Config::set('whatsapp.otp.strict_indian_mobile', true);
    }

    public function test_correct_otp_verifies_once_stores_hash_only_and_never_logs_plaintext_otp(): void
    {
        $capturedOtp = null;
        $loggedMessages = [];

        Log::listen(function ($entry) use (&$loggedMessages) {
            $loggedMessages[] = $entry->message . ' ' . json_encode($entry->context);
        });

        Http::fake(function ($request) use (&$capturedOtp) {
            $data = $request->data();
            $capturedOtp = $data['template']['components'][0]['parameters'][0]['text'] ?? null;
            return Http::response(['messages' => [['id' => 'wamid.otp_1']]], 200);
        });

        $client = app(WhatsAppClient::class);
        $send = $client->sendOtp('9876543210');

        $this->assertTrue($send['success']);
        $this->assertSame('919876543210', $send['phone']);
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $capturedOtp);

        // Verify OTP is never logged in plaintext
        foreach ($loggedMessages as $logLine) {
            $this->assertStringNotContainsString((string) $capturedOtp, $logLine);
        }

        // Verify cache never stores plaintext OTP
        $cacheKey = 'whatsapp_sdk_otp:' . sha1('default:919876543210');
        $cached = Cache::get($cacheKey);
        $this->assertIsArray($cached);
        $this->assertArrayHasKey('hash', $cached);
        $this->assertNotSame($capturedOtp, $cached['hash']);
        $this->assertStringNotContainsString((string) $capturedOtp, json_encode($cached));

        // Correct OTP succeeds
        $verify = $client->verifyOtp('9876543210', (string) $capturedOtp);
        $this->assertTrue($verify['verified']);

        // Reuse of same OTP is strictly prevented
        $reuse = $client->verifyOtp('9876543210', (string) $capturedOtp);
        $this->assertFalse($reuse['verified']);
    }

    public function test_incorrect_otp_locks_after_five_attempts(): void
    {
        $capturedOtp = null;
        Http::fake(function ($request) use (&$capturedOtp) {
            $capturedOtp = $request->data()['template']['components'][0]['parameters'][0]['text'] ?? null;
            return Http::response(['messages' => [['id' => 'wamid.otp_2']]], 200);
        });

        $client = app(WhatsAppClient::class);
        $client->sendOtp('9876543210');

        $wrongOtp = $capturedOtp === '123456' ? '654321' : '123456';

        for ($i = 1; $i <= 4; $i++) {
            $res = $client->verifyOtp('9876543210', $wrongOtp);
            $this->assertFalse($res['verified']);
            $this->assertSame('OTP_INCORRECT', $res['error_code']);
            $this->assertSame(5 - $i, $res['remaining_attempts']);
        }

        // 5th incorrect attempt invalidates OTP
        $fifth = $client->verifyOtp('9876543210', $wrongOtp);
        $this->assertFalse($fifth['verified']);
        $this->assertSame('OTP_MAX_ATTEMPTS_EXCEEDED', $fifth['error_code']);

        // Even the real OTP no longer works after lockout
        $afterLockout = $client->verifyOtp('9876543210', (string) $capturedOtp);
        $this->assertFalse($afterLockout['verified']);
    }

    public function test_expired_otp_is_rejected(): void
    {
        $capturedOtp = null;
        Http::fake(function ($request) use (&$capturedOtp) {
            $capturedOtp = $request->data()['template']['components'][0]['parameters'][0]['text'] ?? null;
            return Http::response(['messages' => [['id' => 'wamid.otp_3']]], 200);
        });

        $client = app(WhatsAppClient::class);
        $client->sendOtp('9876543210');

        $cacheKey = 'whatsapp_sdk_otp:' . sha1('default:919876543210');
        $record = Cache::get($cacheKey);
        $record['expires_at'] = time() - 10;
        Cache::put($cacheKey, $record, 60);

        $res = $client->verifyOtp('9876543210', (string) $capturedOtp);
        $this->assertFalse($res['verified']);
        $this->assertSame('OTP_EXPIRED', $res['error_code']);
    }

    public function test_resend_enforces_cooldown_invalidates_previous_otp_and_rate_limits(): void
    {
        $sentOtps = [];
        Http::fake(function ($request) use (&$sentOtps) {
            $sentOtps[] = $request->data()['template']['components'][0]['parameters'][0]['text'] ?? null;
            return Http::response(['messages' => [['id' => 'wamid.otp_r']]], 200);
        });

        $client = app(WhatsAppClient::class);
        $first = $client->sendOtp('9876543210');
        $this->assertTrue($first['success']);

        // Immediate resend blocked by 60s cooldown
        $blocked = $client->resendOtp('9876543210');
        $this->assertFalse($blocked['success']);
        $this->assertSame('OTP_COOLDOWN_ACTIVE', $blocked['error_code']);

        // Expire cooldown only, then resend -> invalidates first OTP
        $cacheKey = 'whatsapp_sdk_otp:' . sha1('default:919876543210');
        $record = Cache::get($cacheKey);
        $record['cooldown_until'] = time() - 1;
        Cache::put($cacheKey, $record, 300);

        $second = $client->resendOtp('9876543210');
        $this->assertTrue($second['success']);
        $this->assertCount(2, $sentOtps);

        if ($sentOtps[0] !== $sentOtps[1]) {
            $oldCheck = $client->verifyOtp('9876543210', (string) $sentOtps[0]);
            $this->assertFalse($oldCheck['verified']);
        }

        // Exhaust rate limit (5 max)
        for ($i = 0; $i < 3; $i++) {
            $r = Cache::get($cacheKey);
            $r['cooldown_until'] = time() - 1;
            Cache::put($cacheKey, $r, 300);
            $this->assertTrue($client->resendOtp('9876543210')['success']);
        }

        $r = Cache::get($cacheKey);
        $r['cooldown_until'] = time() - 1;
        Cache::put($cacheKey, $r, 300);
        $rateLimited = $client->resendOtp('9876543210');
        $this->assertFalse($rateLimited['success']);
        $this->assertSame('OTP_RATE_LIMITED', $rateLimited['error_code']);
    }

    public function test_invalid_indian_mobile_is_rejected(): void
    {
        $client = app(WhatsAppClient::class);

        $this->expectException(InvalidArgumentException::class);
        $client->sendOtp('1234567890');
    }

    public function test_handles_api_failure_unapproved_template_and_no_whatsapp_account(): void
    {
        $client = app(WhatsAppClient::class);

        Http::fake([
            'https://graph.facebook.com/*' => Http::sequence()
                ->push(['error' => ['code' => 132001, 'message' => 'Template name does not exist in the translation']], 404)
                ->push(['error' => ['code' => 131026, 'message' => 'Message undeliverable']], 400),
        ]);

        // 1. Unapproved template (#132001)
        $unapproved = $client->sendOtp('9876543210');
        $this->assertFalse($unapproved['success']);
        $this->assertSame('OTP_TEMPLATE_UNAPPROVED', $unapproved['error_code']);

        // 2. Customer without WhatsApp account (#131026)
        $noWa = $client->sendOtp('9876543211');
        $this->assertFalse($noWa['success']);
        $this->assertSame('RECIPIENT_NOT_ON_WHATSAPP', $noWa['error_code']);

        // 3. Missing authentication template config in non-local env (never sends plain text)
        Config::set('whatsapp.otp.template_name', '');
        $missingTpl = $client->sendOtp('9876543212');
        $this->assertFalse($missingTpl['success']);
        $this->assertSame('OTP_TEMPLATE_NOT_CONFIGURED', $missingTpl['error_code']);
    }

    public function test_local_environment_falls_back_to_text_and_local_preview_when_no_template(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        Config::set('whatsapp.otp.template_name', '');
        Config::set('whatsapp.otp.local_text_fallback', true);
        Config::set('whatsapp.otp.local_demo_fallback', true);

        Http::fake([
            'https://graph.facebook.com/*' => Http::sequence()
                ->push(['messages' => [['id' => 'wamid.local_text_1']]], 200)
                ->push(['error' => ['code' => 131047, 'message' => 'Re-engagement message']], 400),
        ]);

        $client = app(WhatsAppClient::class);

        // 1. Sends via local text fallback when Meta accepts the text message
        $textOtp = $client->sendOtp('9876543210');
        $this->assertTrue($textOtp['success']);
        $this->assertSame('local_whatsapp_text', $textOtp['delivery_mode']);
        $this->assertArrayNotHasKey('local_test_otp', $textOtp);

        // 2. If Meta rejects in local mode (e.g. closed 24h window), uses local_test_preview so UI test can continue
        $demoOtp = $client->sendOtp('9876543211');
        $this->assertTrue($demoOtp['success']);
        $this->assertSame('local_test_preview', $demoOtp['delivery_mode']);
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) ($demoOtp['local_test_otp'] ?? ''));

        // And that preview OTP actually verifies and yields a verification_token
        $verify = $client->verifyOtp('9876543211', (string) $demoOtp['local_test_otp']);
        $this->assertTrue($verify['verified']);
        $this->assertNotEmpty($verify['verification_token'] ?? null);
    }

    public function test_send_template_message_accepts_positional_parameters(): void
    {
        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.tpl_1']]], 200),
        ]);

        $client = app(WhatsAppClient::class);
        $res = $client->sendTemplateMessage('9876543210', 'panditji_inquiry_confirm', ['Aarav', 'Rudrabhishek', '2026-12-10']);

        $this->assertTrue($res['success']);
        Http::assertSent(function ($request) {
            $params = $request->data()['template']['components'][0]['parameters'] ?? [];
            return $request->data()['type'] === 'template'
                && count($params) === 3
                && $params[0]['text'] === 'Aarav';
        });
    }
}
