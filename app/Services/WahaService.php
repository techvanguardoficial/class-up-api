<?php

namespace App\Services;

use App\Exceptions\WahaException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Cliente da WAHA (WhatsApp HTTP API - https://waha.devlike.pro).
 *
 * Toda chamada usa o header X-Api-Key e tem timeout: a WAHA fala com o
 * WhatsApp, e sem limite de tempo uma sessao travada penduraria a
 * requisicao do usuario.
 */
class WahaService
{
    /** Status que a WAHA reporta para uma sessao. */
    public const STATUS_STOPPED = 'STOPPED';
    public const STATUS_STARTING = 'STARTING';
    public const STATUS_SCAN_QR_CODE = 'SCAN_QR_CODE';
    public const STATUS_WORKING = 'WORKING';
    public const STATUS_FAILED = 'FAILED';

    public function __construct(
        private readonly ?string $baseUrl = null,
        private readonly ?string $apiKey = null,
    ) {
    }

    public function isConfigured(): bool
    {
        return (bool) ($this->url() && $this->key());
    }

    private function url(): ?string
    {
        return rtrim((string) ($this->baseUrl ?? config('services.waha.url')), '/') ?: null;
    }

    private function key(): ?string
    {
        return $this->apiKey ?? config('services.waha.key');
    }

    private function client(int $timeout = 15): PendingRequest
    {
        if (! $this->isConfigured()) {
            throw WahaException::notConfigured();
        }

        return Http::baseUrl($this->url())
            ->withHeaders([
                'X-Api-Key' => $this->key(),
                'Accept' => 'application/json',
            ])
            ->connectTimeout(5)
            ->timeout($timeout)
            ->acceptJson();
    }

    /**
     * Executa a chamada e normaliza erro de conexao e resposta de erro.
     */
    private function send(string $method, string $path, array $options = [], int $timeout = 15): array
    {
        try {
            $response = $this->client($timeout)->send($method, $path, $options);
        } catch (ConnectionException $e) {
            throw new WahaException(
                'Nao foi possivel conectar a WAHA: ' . $e->getMessage(),
                null,
                [],
                $e
            );
        }

        return $this->decode($response, $method . ' ' . $path);
    }

    private function decode(Response $response, string $context): array
    {
        if ($response->failed()) {
            $body = is_array($response->json()) ? $response->json() : [];

            throw new WahaException(
                sprintf(
                    'WAHA respondeu %d em %s: %s',
                    $response->status(),
                    $context,
                    Str::limit((string) ($body['message'] ?? $response->body()), 300)
                ),
                $response->status(),
                $body
            );
        }

        $decoded = $response->json();

        if (is_array($decoded)) {
            return $decoded;
        }

        // Endpoints como stop e logout podem responder vazio.
        return [];
    }

    // ----------------------------------------------------------------- sessoes

    /**
     * Cria a sessao e ja a inicia, com os webhooks configurados.
     *
     * @param  array<string, mixed>  $config  Config extra da sessao (proxy, ignore, ...)
     */
    public function createSession(string $session, array $config = [], bool $start = true): array
    {
        $payload = [
            'name' => $session,
            'start' => $start,
            'config' => array_merge($this->defaultSessionConfig(), $config),
        ];

        return $this->send('POST', '/api/sessions', ['json' => $payload], 30);
    }

    /**
     * Webhook que a WAHA deve chamar, quando configurado no ambiente.
     *
     * @return array<string, mixed>
     */
    public function defaultSessionConfig(): array
    {
        $webhookUrl = config('services.waha.webhook_url');

        if (! $webhookUrl) {
            return [];
        }

        $webhook = [
            'url' => $webhookUrl,
            'events' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) config('services.waha.webhook_events'))
            ))),
        ];

        if ($hmacKey = config('services.waha.webhook_hmac_key')) {
            $webhook['hmac'] = ['key' => $hmacKey];
        }

        return ['webhooks' => [$webhook]];
    }

    public function getSession(string $session): array
    {
        return $this->send('GET', '/api/sessions/' . urlencode($session));
    }

    public function listSessions(bool $includeStopped = true): array
    {
        return $this->send('GET', '/api/sessions', [
            'query' => $includeStopped ? ['all' => 'true'] : [],
        ]);
    }

    public function startSession(string $session): array
    {
        return $this->send('POST', '/api/sessions/' . urlencode($session) . '/start', [], 30);
    }

    public function stopSession(string $session): array
    {
        return $this->send('POST', '/api/sessions/' . urlencode($session) . '/stop', [], 30);
    }

    public function restartSession(string $session): array
    {
        return $this->send('POST', '/api/sessions/' . urlencode($session) . '/restart', [], 30);
    }

    /**
     * Desconecta o aparelho: remove a autenticacao e mantem a configuracao.
     */
    public function logoutSession(string $session): array
    {
        return $this->send('POST', '/api/sessions/' . urlencode($session) . '/logout', [], 30);
    }

    /**
     * Remove a sessao por completo (desloga, apaga config e dados).
     */
    public function deleteSession(string $session): array
    {
        return $this->send('DELETE', '/api/sessions/' . urlencode($session), [], 30);
    }

    /**
     * Conta logada na sessao, ou null quando parada / nao autenticada.
     */
    public function getMe(string $session): ?array
    {
        $me = $this->send('GET', '/api/sessions/' . urlencode($session) . '/me');

        return $me === [] ? null : $me;
    }

    // ---------------------------------------------------------------- pareamento

    /**
     * QR code em base64: ['mimetype' => 'image/png', 'data' => '...'].
     *
     * O primeiro QR expira em 60s e os seguintes em 20s, portanto deve ser
     * buscado de novo a cada status SCAN_QR_CODE.
     */
    public function getQrCode(string $session): array
    {
        return $this->send('GET', '/api/' . urlencode($session) . '/auth/qr', [], 30);
    }

    /**
     * Codigo de pareamento por numero, alternativa ao QR.
     */
    public function requestPairingCode(string $session, string $phone): array
    {
        return $this->send('POST', '/api/' . urlencode($session) . '/auth/request-code', [
            'json' => ['phoneNumber' => $this->digits($phone)],
        ], 30);
    }

    // ------------------------------------------------------------------- envio

    public function sendText(string $session, string $chatId, string $text, array $options = []): array
    {
        return $this->send('POST', '/api/sendText', [
            'json' => array_merge([
                'session' => $session,
                'chatId' => $chatId,
                'text' => $text,
            ], $options),
        ], 30);
    }

    public function sendImage(string $session, string $chatId, array $file, ?string $caption = null): array
    {
        return $this->send('POST', '/api/sendImage', [
            'json' => array_filter([
                'session' => $session,
                'chatId' => $chatId,
                'file' => $file,
                'caption' => $caption,
            ], fn ($value) => $value !== null),
        ], 60);
    }

    public function sendFile(string $session, string $chatId, array $file, ?string $caption = null): array
    {
        return $this->send('POST', '/api/sendFile', [
            'json' => array_filter([
                'session' => $session,
                'chatId' => $chatId,
                'file' => $file,
                'caption' => $caption,
            ], fn ($value) => $value !== null),
        ], 60);
    }

    public function sendSeen(string $session, string $chatId): array
    {
        return $this->send('POST', '/api/sendSeen', [
            'json' => ['session' => $session, 'chatId' => $chatId],
        ]);
    }

    /**
     * Verifica se o numero existe no WhatsApp e devolve o chatId correto.
     */
    public function checkNumberExists(string $session, string $phone): array
    {
        return $this->send('GET', '/api/contacts/check-exists', [
            'query' => ['session' => $session, 'phone' => $this->digits($phone)],
        ]);
    }

    /**
     * Resolve o chatId de um numero, consultando a WAHA quando possivel.
     *
     * Numeros brasileiros tem a questao do nono digito, por isso o chatId
     * devolvido pela WAHA tem precedencia sobre a montagem local.
     */
    public function resolveChatId(string $session, string $phone): ?string
    {
        $result = $this->checkNumberExists($session, $phone);

        if (! ($result['numberExists'] ?? false)) {
            return null;
        }

        return $result['chatId'] ?? ($result['pn'] ?? $this->digits($phone) . '@c.us');
    }

    public function chatIdFromPhone(string $phone): string
    {
        return $this->digits($phone) . '@c.us';
    }

    private function digits(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone) ?? '';
    }
}
