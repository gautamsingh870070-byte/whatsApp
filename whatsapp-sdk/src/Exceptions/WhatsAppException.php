<?php

namespace Whatsapp\WhatsappSdk\Exceptions;

use Illuminate\Http\Client\Response;
use RuntimeException;
use Throwable;

class WhatsAppException extends RuntimeException
{
    protected int $statusCode;

    /** @var array<string, mixed>|null */
    protected ?array $errorResponse;

    /**
     * Create a new WhatsApp SDK exception instance.
     *
     * @param  array<string, mixed>|null  $errorResponse
     */
    public function __construct(
        string $message,
        int $statusCode = 500,
        ?array $errorResponse = null,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $statusCode, $previous);
        $this->statusCode = $statusCode;
        $this->errorResponse = $errorResponse;
    }

    /**
     * Build an exception from a failed Meta Graph API HTTP response.
     */
    public static function fromResponse(Response $response): self
    {
        $json = $response->json();
        $error = is_array($json) ? ($json['error'] ?? []) : [];
        $message = $error['message'] ?? ('WhatsApp API request failed with HTTP ' . $response->status());

        return new self($message, $response->status(), is_array($json) ? $json : null);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getErrorResponse(): ?array
    {
        return $this->errorResponse;
    }

    public function getErrorCode(): ?int
    {
        $code = $this->errorResponse['error']['code'] ?? null;
        return is_numeric($code) ? (int) $code : null;
    }

    public function getErrorDetails(): ?string
    {
        return $this->errorResponse['error']['error_data']['details'] ?? null;
    }
}

