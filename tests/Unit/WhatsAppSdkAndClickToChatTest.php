<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;
use Whatsapp\WhatsappSdk\Services\MessageService;
use Whatsapp\WhatsappSdk\Webhooks\SignatureValidator;
use Whatsapp\WhatsappSdk\Webhooks\WebhookHandler;
use Whatsapp\WhatsappSdk\WhatsAppClient;

class WhatsAppSdkAndClickToChatTest extends TestCase
{
    public function test_message_service_does_not_crash_on_construct_when_credentials_missing(): void
    {
        Config::set('whatsapp.access_token', '');
        Config::set('whatsapp.phone_number_id', '');
        Config::set('whatsapp.api_url', '');

        $service = new MessageService();

        $this->assertFalse($service->isSystemConnected());
        $this->assertSame('https://wa.me/919876543210?text=Hello', $service->buildClickToChatUrl('9876543210', 'Hello'));
    }

    public function test_click_to_chat_url_validates_phone_and_encodes_message_without_graph_api(): void
    {
        Http::fake();

        $client = app(WhatsAppClient::class);
        $url = $client->clickToChatUrl('+91 98765-43210', 'Namaste! Need booking info & pricing');

        $this->assertSame(
            'https://wa.me/919876543210?text=Namaste%21%20Need%20booking%20info%20%26%20pricing',
            $url
        );

        Http::assertNothingSent();
    }

    public function test_click_to_chat_url_rejects_invalid_phone_numbers(): void
    {
        $service = new MessageService();

        $this->assertFalse($service->isValidWhatsAppPhone('123'));
        $this->assertFalse($service->isValidWhatsAppPhone('000000000'));
        $this->assertTrue($service->isValidWhatsAppPhone('09876543210'));

        $this->expectException(InvalidArgumentException::class);
        $service->buildClickToChatUrl('12345', 'Hi');
    }

    public function test_sdk_sends_text_and_interactive_list_payloads(): void
    {
        Config::set('whatsapp.access_token', 'test_token');
        Config::set('whatsapp.phone_number_id', '1234567890');
        Config::set('whatsapp.api_version', 'v25.0');
        Config::set('whatsapp.api_url', null);

        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.test123']]], 200),
        ]);

        $service = new MessageService();
        $res = $service->sendInteractiveList(
            '9876543210',
            'Choose a service',
            'Options',
            [[
                'title' => 'Main Menu',
                'rows' => [
                    ['id' => 'opt_booking', 'title' => 'Booking', 'description' => 'Book appointment'],
                ],
            ]],
            null,
            null,
            'wamid.replyto'
        );

        $this->assertTrue($res['success']);
        Http::assertSent(function ($request) {
            $data = $request->data();
            return $request->url() === 'https://graph.facebook.com/v25.0/1234567890/messages'
                && $data['to'] === '919876543210'
                && $data['type'] === 'interactive'
                && $data['interactive']['type'] === 'list'
                && $data['context']['message_id'] === 'wamid.replyto';
        });
    }

    public function test_webhook_handler_preserves_interactive_ids_and_signature_validator(): void
    {
        $handler = new WebhookHandler();
        $payload = [
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '1234567890'],
                        'contacts' => [
                            ['wa_id' => '919111111111', 'profile' => ['name' => 'First User']],
                            ['wa_id' => '919876543210', 'profile' => ['name' => 'Aarav']],
                        ],
                        'messages' => [[
                            'id' => 'wamid.abc',
                            'from' => '919876543210',
                            'type' => 'interactive',
                            'timestamp' => '1700000000',
                            'interactive' => [
                                'type' => 'button_reply',
                                'button_reply' => ['id' => 'btn_booking', 'title' => 'Booking'],
                            ],
                        ]],
                    ],
                ]],
            ]],
        ];

        $parsed = $handler->parse($payload);
        $this->assertCount(1, $parsed['messages']);
        $this->assertSame('Aarav', $parsed['messages'][0]['sender_name']);
        $this->assertSame('btn_booking', $parsed['messages'][0]['interactive']['id']);
        $this->assertSame('1234567890', $parsed['messages'][0]['phone_number_id']);

        $validator = new SignatureValidator();
        $raw = json_encode($payload);
        $sig = 'sha256=' . hash_hmac('sha256', $raw, 'my_secret');
        $this->assertTrue($validator->isValid($raw, $sig, 'my_secret'));
        $this->assertFalse($validator->isValid($raw, 'sha256=invalid', 'my_secret'));
    }
}
