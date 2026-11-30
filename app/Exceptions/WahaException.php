<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Falha ao conversar com a WAHA (WhatsApp HTTP API).
 */
class WahaException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly ?int $httpStatus = null,
        private readonly array $responseBody = [],
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function notConfigured(): self
    {
        return new self('WAHA nao configurada: defina WAHA_URL e WAHA_API_KEY no ambiente.');
    }

    /**
     * Status HTTP devolvido pela WAHA, quando houve resposta.
     */
    public function httpStatus(): ?int
    {
        return $this->httpStatus;
    }

    public function responseBody(): array
    {
        return $this->responseBody;
    }

    /**
     * Status que a API deve devolver ao cliente.
     *
     * 404 e 422 da WAHA sao repassados; qualquer outra falha vira 502, por
     * ser problema de integracao e nao da requisicao do usuario.
     */
    public function apiStatus(): int
    {
        if ($this->httpStatus === null) {
            return 503;
        }

        return in_array($this->httpStatus, [404, 422], true) ? $this->httpStatus : 502;
    }
}
