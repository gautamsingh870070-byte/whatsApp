<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsAppLog;
use App\Models\WhatsAppProject;
use App\Models\WhatsAppWebDevice;
use App\Models\WhatsAppWebSessionLog;
use App\Services\ChatbotReplyService;
use App\Services\WhatsAppWebSessionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WhatsAppFloatingWidgetAndSessionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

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

    public function test_floating_widget_works_independently_of_graph_api_and_uses_wa_me_click_to_chat(): void
    {
        Config::set('whatsapp.access_token', '');
        Config::set('whatsapp.phone_number_id', '');
        Http::fake();

        $user = User::factory()->create(['role' => 'admin']);
        $project = WhatsAppProject::create([
            'user_id' => $user->id,
            'name' => 'Pandit Ji',
            'project_key' => 'proj_test_widget_123',
            'api_secret' => 'sec_test_123',
            'allowed_domain' => 'panditjiapp.com',
            'whatsapp_number' => '919411019945',
            'icon_color' => '#25D366',
            'button_position' => 'right',
            'button_text' => 'Chat with us',
            'welcome_message' => 'Hello! How can we help you today?',
            'allowed_templates' => [],
            'allow_custom_message' => true,
            'is_active' => true,
        ]);

        $response = $this->withHeaders([
            'Origin' => 'https://panditjiapp.com',
        ])->get('/api/sdk/widget.js?key=' . $project->project_key);

        $response->assertStatus(200);
        $js = $response->getContent();

        $this->assertStringContainsString('https://wa.me/919411019945?text=Hello%21%20How%20can%20we%20help%20you%20today%3F', $js);
        $this->assertStringContainsString('msgInput.value = cfg.welcomeMessage', $js);
        $this->assertStringContainsString('function buildClickToChatUrl', $js);
        $this->assertStringContainsString('"phoneValid":true', $js);
        Http::assertNothingSent();
    }

    public function test_floating_widget_handles_invalid_phone_with_fallback_error_and_no_broken_url(): void
    {
        Config::set('whatsapp.access_token', '');
        Config::set('whatsapp.phone_number_id', '');
        Http::fake();

        $user = User::factory()->create(['role' => 'admin']);
        $project = WhatsAppProject::create([
            'user_id' => $user->id,
            'name' => 'Invalid Phone Project',
            'project_key' => 'proj_invalid_phone',
            'api_secret' => 'sec_invalid',
            'allowed_domain' => 'example.com',
            'whatsapp_number' => '123',
            'icon_color' => '#25D366',
            'button_position' => 'right',
            'button_text' => 'Chat with us',
            'welcome_message' => 'Hello',
            'allowed_templates' => [],
            'allow_custom_message' => false,
            'is_active' => true,
        ]);

        $response = $this->withHeaders([
            'Origin' => 'https://example.com',
        ])->get('/api/sdk/widget.js?key=' . $project->project_key);

        $response->assertStatus(200);
        $js = $response->getContent();
        $this->assertStringContainsString('"phoneValid":false', $js);
        $this->assertStringContainsString('"clickToChatUrl":""', $js);
        Http::assertNothingSent();
    }

    public function test_extension_auth_and_session_gate_blocks_all_inactive_states_and_timeouts(): void
    {
        Config::set('whatsapp.access_token', 'test_token');
        Config::set('whatsapp.phone_number_id', '1234567890');
        Config::set('whatsapp.web_challenge_wait_ms', 60);
        Config::set('whatsapp.web_challenge_poll_interval_ms', 15);
        Http::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $sessionService = app(WhatsAppWebSessionService::class);
        $chatbotService = app(ChatbotReplyService::class);

        // 1. No paired device -> fail closed
        $blocked = $chatbotService->sendTextReply('919876543210', 'Hi there', $admin->id);
        $this->assertTrue($blocked['blocked']);
        $this->assertFalse($blocked['sent']);

        // 2. Pair device and test invalid token rejection
        $paired = $sessionService->registerDevice($admin, 'Admin Chrome', isPrimary: true);
        $plainToken = $paired['plain_token'];

        $this->postJson('/api/extension/whatsapp-web/status', ['status' => 'ACTIVE'])
            ->assertStatus(401);

        // 3. Report each non-active status during fresh challenge verification -> strictly blocked
        foreach ([
            WhatsAppWebDevice::STATUS_NOT_OPEN,
            WhatsAppWebDevice::STATUS_NOT_LOGGED_IN,
            WhatsAppWebDevice::STATUS_CONNECTING,
            WhatsAppWebDevice::STATUS_DISCONNECTED,
            WhatsAppWebDevice::STATUS_UNKNOWN,
        ] as $nonActiveStatus) {
            $this->withToken($plainToken)
                ->postJson('/api/extension/whatsapp-web/status', ['status' => $nonActiveStatus])
                ->assertStatus(200);

            $partialService = \Mockery::mock(WhatsAppWebSessionService::class)->makePartial();
            $partialService->shouldReceive('createChallenge')
                ->once()
                ->andReturnUsing(function (WhatsAppWebDevice $dev) use ($sessionService, $nonActiveStatus) {
                    $challenge = $sessionService->createChallenge($dev);
                    $sessionService->submitChallengeResponse($dev, $challenge->nonce, $nonActiveStatus);
                    return $challenge->fresh();
                });

            $gatedSender = new ChatbotReplyService(app(\Whatsapp\WhatsappSdk\WhatsAppClient::class), $partialService);
            $res = $gatedSender->sendTextReply('919876543210', 'Auto reply', $admin->id);

            $this->assertTrue($res['blocked'], "Expected {$nonActiveStatus} to block sending");
            $this->assertFalse($res['sent']);
            $this->assertSame($nonActiveStatus, $res['status']);
        }

        // 4. Timeout on fresh challenge (no response from extension) -> fail closed
        $timeoutRes = $chatbotService->sendTextReply('919876543210', 'Auto reply', $admin->id);
        $this->assertTrue($timeoutRes['blocked']);
        $this->assertSame(WhatsAppWebDevice::STATUS_UNKNOWN, $timeoutRes['status']);

        Http::assertNothingSent();
        $this->assertGreaterThanOrEqual(7, WhatsAppWebSessionLog::where('event_type', 'send_blocked')->count());
    }

    public function test_multi_admin_devices_are_isolated(): void
    {
        Config::set('whatsapp.web_challenge_wait_ms', 50);
        Config::set('whatsapp.web_challenge_poll_interval_ms', 15);

        $adminA = User::factory()->create(['role' => 'admin']);
        $adminB = User::factory()->create(['role' => 'admin']);

        $sessionService = app(WhatsAppWebSessionService::class);
        $pairedA = $sessionService->registerDevice($adminA, 'Admin A Chrome', isPrimary: true);

        $this->withToken($pairedA['plain_token'])
            ->postJson('/api/extension/whatsapp-web/status', ['status' => 'ACTIVE'])
            ->assertStatus(200);

        // Admin B has no paired device -> must be blocked even though Admin A is ACTIVE
        $checkB = $sessionService->verifyFreshForSending($adminB->id, '919876543210');
        $this->assertFalse($checkB['allowed']);
    }

    public function test_fresh_active_challenge_allows_sdk_chatbot_reply_and_webhook_deduplicates(): void
    {
        Config::set('whatsapp.access_token', 'test_token');
        Config::set('whatsapp.phone_number_id', '1234567890');
        Config::set('whatsapp.app_secret', '');

        Http::fake([
            'https://graph.facebook.com/*' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.outbound_1']],
            ], 200),
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $sessionService = app(WhatsAppWebSessionService::class);
        $paired = $sessionService->registerDevice($admin, 'Primary Admin Chrome', isPrimary: true);

        $this->withToken($paired['plain_token'])
            ->postJson('/api/extension/whatsapp-web/status', ['status' => 'ACTIVE'])
            ->assertStatus(200);

        $partialService = \Mockery::mock(WhatsAppWebSessionService::class)->makePartial();
        $partialService->shouldReceive('createChallenge')
            ->once()
            ->andReturnUsing(function (WhatsAppWebDevice $dev) use ($sessionService) {
                $challenge = $sessionService->createChallenge($dev);
                $sessionService->submitChallengeResponse($dev, $challenge->nonce, WhatsAppWebDevice::STATUS_ACTIVE);
                return $challenge->fresh();
            });
        $this->app->instance(WhatsAppWebSessionService::class, $partialService);

        $webhookPayload = [
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'contacts' => [['wa_id' => '919876543210', 'profile' => ['name' => 'Rohan']]],
                        'messages' => [[
                            'id' => 'wamid.inbound_1',
                            'from' => '919876543210',
                            'type' => 'text',
                            'timestamp' => '1700000100',
                            'text' => ['body' => 'Hello'],
                        ]],
                    ],
                ]],
            ]],
        ];

        $this->postJson('/api/whatsapp/webhook', $webhookPayload)->assertStatus(200);
        // Duplicate retry with same wamid should be ignored cleanly
        $this->postJson('/api/whatsapp/webhook', $webhookPayload)->assertStatus(200);

        Http::assertSentCount(1);
        $this->assertSame(1, WhatsAppLog::where('template_name', 'customer_incoming')->count());
        $this->assertSame(1, WhatsAppLog::where('template_name', 'auto_reply')->count());
    }

    public function test_revoked_device_cannot_authenticate_and_blocks_sending(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $sessionService = app(WhatsAppWebSessionService::class);
        $paired = $sessionService->registerDevice($admin, 'Old Laptop');

        $sessionService->revokeDevice($paired['device'], $admin);

        $this->withToken($paired['plain_token'])
            ->postJson('/api/extension/whatsapp-web/status', ['status' => 'ACTIVE'])
            ->assertStatus(401);

        $check = $sessionService->verifyFreshForSending($admin->id, '919876543210');
        $this->assertFalse($check['allowed']);
    }
}
