<?php

namespace Whatsapp\WhatsappSdk;

use Whatsapp\WhatsappSdk\Services\MessageService;
use Whatsapp\WhatsappSdk\Services\OtpService;
use Whatsapp\WhatsappSdk\Services\ProjectService;
use Whatsapp\WhatsappSdk\Services\TemplateService;
use Whatsapp\WhatsappSdk\Webhooks\SignatureValidator;
use Whatsapp\WhatsappSdk\Webhooks\WebhookHandler;

class WhatsAppClient
{
    protected MessageService $messages;
    protected TemplateService $templates;
    protected ProjectService $projects;
    protected WebhookHandler $webhooks;
    protected SignatureValidator $signatureValidator;
    protected OtpService $otp;

    public function __construct(
        ?MessageService $messages = null,
        ?TemplateService $templates = null,
        ?WebhookHandler $webhooks = null,
        ?SignatureValidator $signatureValidator = null,
        ?ProjectService $projects = null,
        ?OtpService $otp = null
    ) {
        $this->messages = $messages ?? new MessageService();
        $this->templates = $templates ?? new TemplateService();
        $this->webhooks = $webhooks ?? new WebhookHandler();
        $this->signatureValidator = $signatureValidator ?? new SignatureValidator();
        $this->projects = $projects ?? new ProjectService($this->messages);
        $this->otp = $otp ?? new OtpService($this->messages);
    }

    public function messages(): MessageService
    {
        return $this->messages;
    }

    public function otp(): OtpService
    {
        return $this->otp;
    }

    public function templates(): TemplateService
    {
        return $this->templates;
    }

    public function projects(): ProjectService
    {
        return $this->projects;
    }

    public function webhooks(): WebhookHandler
    {
        return $this->webhooks;
    }

    public function signatureValidator(): SignatureValidator
    {
        return $this->signatureValidator;
    }

    /**
     * Send a plain text WhatsApp message.
     *
     * @return array<string, mixed>
     */
    public function sendMessage(string $to, string $message, bool $previewUrl = false, ?string $replyToMessageId = null): array
    {
        return $this->messages->sendTextMessage($to, $message, $previewUrl, $replyToMessageId);
    }

    /**
     * Send an approved WhatsApp template message.
     *
     * @param  array<int, array<string, mixed>>  $components
     * @return array<string, mixed>
     */
    public function sendTemplate(
        string $to,
        string $templateName,
        string $languageCode = 'en_US',
        array $components = []
    ): array {
        return $this->messages->sendTemplateMessage($to, $templateName, $languageCode, $components);
    }

    /**
     * Send a template message with positional body parameters (or full component arrays).
     *
     * @param  array<int, mixed>  $parameters
     * @return array<string, mixed>
     */
    public function sendTemplateMessage(
        string $phoneNumber,
        string $templateName,
        array $parameters = [],
        string $languageCode = 'en_US'
    ): array {
        if (!empty($parameters) && isset($parameters[0]) && is_array($parameters[0]) && isset($parameters[0]['type'])) {
            return $this->messages->sendTemplateMessage($phoneNumber, $templateName, $languageCode, $parameters);
        }

        $stringVars = array_map(static fn ($val) => (string) $val, $parameters);
        return $this->messages->sendTemplateWithVariables($phoneNumber, $templateName, $languageCode, $stringVars);
    }

    /**
     * Send a 6-digit WhatsApp OTP using an approved Meta Authentication template.
     *
     * @return array<string, mixed>
     */
    public function sendOtp(
        string $phoneNumber,
        ?string $templateName = null,
        ?string $languageCode = null,
        ?string $scope = null
    ): array {
        return $this->otp->sendOtp($phoneNumber, $templateName, $languageCode, $scope);
    }

    /**
     * Verify a 6-digit WhatsApp OTP.
     *
     * @return array<string, mixed>
     */
    public function verifyOtp(string $phoneNumber, string $otp, ?string $scope = null): array
    {
        return $this->otp->verifyOtp($phoneNumber, $otp, $scope);
    }

    /**
     * Resend a 6-digit WhatsApp OTP (respects cooldown and rate limits).
     *
     * @return array<string, mixed>
     */
    public function resendOtp(
        string $phoneNumber,
        ?string $templateName = null,
        ?string $languageCode = null,
        ?string $scope = null
    ): array {
        return $this->otp->resendOtp($phoneNumber, $templateName, $languageCode, $scope);
    }

    /**
     * Build a WhatsApp Click-to-Chat URL (does not call Graph API).
     */
    public function clickToChatUrl(string $phone, ?string $message = null): string
    {
        return $this->messages->buildClickToChatUrl($phone, $message);
    }
}
