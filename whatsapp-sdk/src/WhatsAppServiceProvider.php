<?php

namespace Whatsapp\WhatsappSdk;

use Illuminate\Support\ServiceProvider;
use Whatsapp\WhatsappSdk\Services\MessageService;
use Whatsapp\WhatsappSdk\Services\OtpService;
use Whatsapp\WhatsappSdk\Services\ProjectService;
use Whatsapp\WhatsappSdk\Services\TemplateService;
use Whatsapp\WhatsappSdk\Webhooks\SignatureValidator;
use Whatsapp\WhatsappSdk\Webhooks\WebhookHandler;

class WhatsAppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/whatsapp.php',
            'whatsapp'
        );

        $this->app->singleton(MessageService::class, fn () => new MessageService());
        $this->app->singleton(OtpService::class, fn ($app) => new OtpService($app->make(MessageService::class)));
        $this->app->singleton(TemplateService::class, fn () => new TemplateService());
        $this->app->singleton(ProjectService::class, fn ($app) => new ProjectService($app->make(MessageService::class)));
        $this->app->singleton(WebhookHandler::class, fn () => new WebhookHandler());
        $this->app->singleton(SignatureValidator::class, fn () => new SignatureValidator());

        $this->app->singleton(WhatsAppClient::class, function ($app) {
            return new WhatsAppClient(
                $app->make(MessageService::class),
                $app->make(TemplateService::class),
                $app->make(WebhookHandler::class),
                $app->make(SignatureValidator::class),
                $app->make(ProjectService::class),
                $app->make(OtpService::class)
            );
        });
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/whatsapp.php' => config_path('whatsapp.php'),
        ], 'whatsapp-config');
    }
}
