<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsAppLog;
use App\Models\WhatsAppProject;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProjectSdkOtpApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        if (!Schema::hasTable('user_templates')) {
            Schema::create('user_templates', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('template_name');
                $table->timestamps();
            });
        }

        $this->artisan('migrate');
    }

    public function test_domain_locked_project_otp_send_and_verify_endpoints(): void
    {
        Config::set('whatsapp.access_token', 'test_token');
        Config::set('whatsapp.phone_number_id', '1234567890');
        Config::set('whatsapp.otp.template_name', 'pj_auth_otp');

        $capturedOtp = null;
        Http::fake(function ($request) use (&$capturedOtp) {
            $capturedOtp = $request->data()['template']['components'][0]['parameters'][0]['text'] ?? null;
            return Http::response(['messages' => [['id' => 'wamid.proj_otp_1']]], 200);
        });

        $user = User::factory()->create(['role' => 'admin']);
        $project = WhatsAppProject::create([
            'user_id' => $user->id,
            'name' => 'Pandit Ji',
            'project_key' => 'proj_pj_123',
            'api_secret' => 'sec_pj_secret_123',
            'allowed_domain' => 'panditjiapp.com',
            'whatsapp_number' => '919411019945',
            'is_active' => true,
        ]);

        // Reject invalid secret
        $this->withHeaders([
            'X-Project-Key' => $project->project_key,
            'X-Project-Secret' => 'wrong_secret',
            'X-Project-Domain' => 'panditjiapp.com',
        ])->postJson('/api/sdk/otp/send', ['phone' => '9876543210'])->assertStatus(401);

        // Send OTP
        $sendRes = $this->withHeaders([
            'X-Project-Key' => $project->project_key,
            'X-Project-Secret' => $project->api_secret,
            'X-Project-Domain' => 'panditjiapp.com',
        ])->postJson('/api/sdk/otp/send', ['phone' => '9876543210']);

        $sendRes->assertStatus(200)->assertJson(['success' => true, 'phone' => '919876543210']);

        // Ensure OTP is NEVER stored in whatsapp_logs (so admin live chat never shows [REDACTED])
        $this->assertSame(0, WhatsAppLog::where('message_type', 'authentication_otp')->count());

        // Verify OTP
        $verifyRes = $this->withHeaders([
            'X-Project-Key' => $project->project_key,
            'X-Project-Secret' => $project->api_secret,
            'X-Project-Domain' => 'panditjiapp.com',
        ])->postJson('/api/sdk/otp/verify', [
            'phone' => '9876543210',
            'otp' => $capturedOtp,
        ]);

        $verifyRes->assertStatus(200)->assertJson(['success' => true, 'verified' => true]);
        $this->assertNotEmpty($verifyRes->json('verification_token'));
    }

    public function test_widget_script_includes_otp_sdk_methods_and_origin_cors_otp_works(): void
    {
        Config::set('whatsapp.access_token', 'test_token');
        Config::set('whatsapp.phone_number_id', '1234567890');
        Config::set('whatsapp.otp.template_name', 'pj_auth_otp');

        $capturedOtp = null;
        Http::fake(function ($request) use (&$capturedOtp) {
            $capturedOtp = $request->data()['template']['components'][0]['parameters'][0]['text'] ?? null;
            return Http::response(['messages' => [['id' => 'wamid.origin_otp_1']]], 200);
        });

        $user = User::factory()->create(['role' => 'admin']);
        $project = WhatsAppProject::create([
            'user_id' => $user->id,
            'name' => 'Pandit Ji',
            'project_key' => 'proj_a1qpmjsvf9blqtponl5enjgd',
            'api_secret' => 'sec_pj_secret_123',
            'allowed_domain' => 'panditjiapp.com',
            'whatsapp_number' => '919411019945',
            'is_active' => true,
        ]);

        $widgetRes = $this->withHeaders(['Origin' => 'https://panditjiapp.com'])
            ->get('/api/sdk/widget.js?key=' . $project->project_key);

        $widgetRes->assertStatus(200);
        $js = $widgetRes->getContent();
        $this->assertStringContainsString('sendOtp', $js);
        $this->assertStringContainsString('verifyOtp', $js);
        $this->assertStringContainsString('/api/sdk/otp/send', $js);
        $this->assertStringContainsString('OTP Verify', $js);

        // Unauthorized origin without secret must be blocked
        $this->withHeaders(['Origin' => 'https://evil-site.com'])
            ->postJson('/api/sdk/otp/send', ['project_key' => $project->project_key, 'phone' => '9876543210'])
            ->assertStatus(401);

        // Allowed domain origin without secret works with CORS header
        $corsSend = $this->withHeaders(['Origin' => 'https://panditjiapp.com'])
            ->postJson('/api/sdk/otp/send', ['project_key' => $project->project_key, 'phone' => '9876543210']);

        $corsSend->assertStatus(200)
            ->assertHeader('Access-Control-Allow-Origin')
            ->assertJson(['success' => true]);

        $verifyRes = $this->withHeaders(['Origin' => 'https://panditjiapp.com'])
            ->postJson('/api/sdk/otp/verify', [
                'project_key' => $project->project_key,
                'phone' => '9876543210',
                'otp' => $capturedOtp,
            ])
            ->assertStatus(200)
            ->assertJson(['verified' => true]);

        $token = $verifyRes->json('verification_token');
        $this->assertNotEmpty($token);

        // Unverified chat send must be rejected
        $this->withHeaders(['Origin' => 'https://panditjiapp.com'])
            ->postJson('/api/sdk/chat/send', [
                'project_key' => $project->project_key,
                'message' => 'Hello without OTP',
            ])->assertStatus(401);

        // Verified chat send stores customer_incoming in whatsapp_logs and returns both customer & admin messages
        $chatSend = $this->withHeaders([
            'Origin' => 'https://panditjiapp.com',
            'X-Verification-Token' => $token,
        ])->postJson('/api/sdk/chat/send', [
            'project_key' => $project->project_key,
            'message' => 'Namaste Pandit Ji, Puja booking chahiye',
            'sender_name' => 'Aarav',
        ]);
        $chatSend->assertStatus(201)->assertJson(['success' => true]);

        // Simulate an admin reply in Live Chat AND a legacy authentication_otp log row
        WhatsAppLog::create([
            'user_id' => $user->id,
            'phone_number' => '919876543210',
            'template_name' => 'live_chat_reply',
            'message_type' => 'text',
            'status' => 'success',
            'api_response' => ['sent_text' => 'Ji Aarav, kaunsi Puja karwani hai?', 'sender' => 'outgoing'],
        ]);
        WhatsAppLog::create([
            'user_id' => $user->id,
            'phone_number' => '919876543210',
            'template_name' => 'pj_auth_otp',
            'message_type' => 'authentication_otp',
            'status' => 'success',
            'api_response' => ['sent_text' => 'WhatsApp OTP Authentication Message [REDACTED]'],
        ]);

        $messagesRes = $this->withHeaders([
            'Origin' => 'https://panditjiapp.com',
            'X-Verification-Token' => $token,
        ])->getJson('/api/sdk/chat/messages?project_key=' . $project->project_key);

        $messagesRes->assertStatus(200)
            ->assertJson(['success' => true, 'phone' => '919876543210']);
        $texts = collect($messagesRes->json('messages'))->pluck('text')->all();
        $this->assertContains('Namaste Pandit Ji, Puja booking chahiye', $texts);
        $this->assertContains('Ji Aarav, kaunsi Puja karwani hai?', $texts);
        $this->assertNotContains('WhatsApp OTP Authentication Message [REDACTED]', $texts);

        // Admin Live Chat fetch endpoint also excludes authentication_otp [REDACTED] rows
        $jwtToken = auth('api')->login($user);
        $liveChatData = $this->withoutMiddleware(\App\Http\Middleware\CheckPermission::class)
            ->actingAs($user, 'api')
            ->withSession(['jwt_token' => $jwtToken])
            ->getJson('/live-chat/fetch');
        $liveChatData->assertStatus(200);
        $this->assertStringNotContainsString('[REDACTED]', json_encode($liveChatData->json()));
        $this->assertStringContainsString('Namaste Pandit Ji, Puja booking chahiye', json_encode($liveChatData->json()));
    }
}
