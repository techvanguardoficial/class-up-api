<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WhatsAppInstance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Recebe os eventos da WAHA.
 *
 * A rota e publica (a WAHA chama de fora), por isso a autenticidade vem do
 * HMAC configurado em WAHA_WEBHOOK_HMAC_KEY. Sem chave configurada o corpo
 * nao e confiavel, e so o status da sessao e aplicado.
 */
class WhatsAppWebhookController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        $hmacKey = config('services.waha.webhook_hmac_key');

        if ($hmacKey && ! $this->signatureIsValid($request, $hmacKey)) {
            return response()->json(['error' => 'Invalid signature'], 401);
        }

        $event = (string) $request->input('event');
        $sessionName = (string) $request->input('session');

        if ($sessionName === '') {
            return response()->json(['success' => true, 'ignored' => 'sem sessao']);
        }

        $session = WhatsAppInstance::withoutGlobalScopes()
            ->where('session_name', $sessionName)
            ->first();

        if (! $session) {
            return response()->json(['success' => true, 'ignored' => 'sessao desconhecida']);
        }

        match ($event) {
            'session.status' => $this->applyStatus($request, $session),
            default => null,
        };

        return response()->json(['success' => true]);
    }

    /**
     * Atualiza o status local a partir do evento session.status.
     */
    private function applyStatus(Request $request, WhatsAppInstance $session): void
    {
        $status = $request->input('payload.status');

        if (! is_string($status) || $status === '') {
            return;
        }

        $session->update([
            'status' => $status,
            'me_id' => $request->input('me.id'),
            'me_push_name' => $request->input('me.pushName'),
            'engine' => is_string($request->input('engine')) ? $request->input('engine') : $session->engine,
            'last_status_at' => now(),
        ]);

        Log::info('WAHA session status', [
            'session' => $session->session_name,
            'status' => $status,
        ]);
    }

    /**
     * HMAC do corpo cru, conforme o header X-Webhook-Hmac enviado pela WAHA.
     */
    private function signatureIsValid(Request $request, string $key): bool
    {
        $provided = (string) $request->header('X-Webhook-Hmac');

        if ($provided === '') {
            return false;
        }

        $algorithm = strtolower((string) ($request->header('X-Webhook-Hmac-Algorithm') ?: 'sha512'));

        if (! in_array($algorithm, hash_hmac_algos(), true)) {
            return false;
        }

        $expected = hash_hmac($algorithm, $request->getContent(), $key);

        return hash_equals($expected, $provided);
    }
}
