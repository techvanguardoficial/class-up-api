<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\WahaException;
use App\Http\Controllers\Controller;
use App\Models\WhatsAppInstance;
use App\Services\WahaService;
use App\Traits\EnforcesSchoolAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Sessoes de WhatsApp da escola, servidas pela WAHA.
 *
 * Cada escola tem suas proprias sessoes (isolamento pelo BelongsToSchool do
 * model) e o nome da sessao na WAHA e derivado da escola, nunca informado
 * pelo cliente, para que um tenant nao assuma a sessao de outro.
 */
class WhatsAppSessionController extends Controller
{
    use EnforcesSchoolAccess;

    public function __construct(private readonly WahaService $waha)
    {
    }

    /**
     * Lista as sessoes da escola, com o status atual da WAHA quando possivel.
     */
    public function index(): JsonResponse
    {
        $sessions = WhatsAppInstance::where('school_id', $this->currentSchoolId())->get();

        $sessions->each(function (WhatsAppInstance $session) {
            try {
                $session->applyWahaState($this->waha->getSession($session->session_name));
            } catch (WahaException) {
                // Mantem o ultimo status conhecido se a WAHA estiver fora.
            }
        });

        return response()->json($sessions);
    }

    /**
     * Cria a sessao na WAHA e ja a inicia, pronta para ler o QR code.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'label' => 'nullable|string|max:60',
        ]);

        $schoolId = $this->currentSchoolId();
        $sessionName = $this->buildSessionName($schoolId, $validated['label'] ?? null);

        return $this->wahaCall(function () use ($schoolId, $sessionName) {
            $created = $this->waha->createSession($sessionName);

            $session = WhatsAppInstance::create([
                'school_id' => $schoolId,
                'session_name' => $sessionName,
                'status' => $created['status'] ?? WahaService::STATUS_STARTING,
                'engine' => $created['engine']['engine'] ?? null,
                'server_url' => config('services.waha.url'),
                'webhook_url' => config('services.waha.webhook_url'),
                'last_status_at' => now(),
            ]);

            return response()->json($session, Response::HTTP_CREATED);
        });
    }

    public function show(WhatsAppInstance $whatsappSession): JsonResponse
    {
        $this->requireSameSchool($whatsappSession->school_id);

        return $this->wahaCall(function () use ($whatsappSession) {
            $whatsappSession->applyWahaState($this->waha->getSession($whatsappSession->session_name));

            return response()->json($whatsappSession);
        });
    }

    /**
     * QR code em base64 para pareamento.
     */
    public function qrCode(WhatsAppInstance $whatsappSession): JsonResponse
    {
        $this->requireSameSchool($whatsappSession->school_id);

        return $this->wahaCall(function () use ($whatsappSession) {
            $state = $this->waha->getSession($whatsappSession->session_name);
            $whatsappSession->applyWahaState($state);

            if ($whatsappSession->isWorking()) {
                return response()->json([
                    'message' => 'Sessao ja conectada.',
                    'status' => $whatsappSession->status,
                    'me' => ['id' => $whatsappSession->me_id, 'push_name' => $whatsappSession->me_push_name],
                ]);
            }

            $qr = $this->waha->getQrCode($whatsappSession->session_name);

            return response()->json([
                'status' => $whatsappSession->status,
                'mimetype' => $qr['mimetype'] ?? 'image/png',
                'data' => $qr['data'] ?? null,
                // O primeiro QR expira em 60s e os seguintes em 20s.
                'expires_in_seconds' => 20,
            ]);
        });
    }

    /**
     * Codigo de pareamento por numero, alternativa ao QR code.
     */
    public function pairingCode(Request $request, WhatsAppInstance $whatsappSession): JsonResponse
    {
        $this->requireSameSchool($whatsappSession->school_id);

        $validated = $request->validate([
            'phone' => 'required|string|max:20',
        ]);

        return $this->wahaCall(fn () => response()->json(
            $this->waha->requestPairingCode($whatsappSession->session_name, $validated['phone'])
        ));
    }

    public function start(WhatsAppInstance $whatsappSession): JsonResponse
    {
        return $this->transition($whatsappSession, fn () => $this->waha->startSession($whatsappSession->session_name));
    }

    /**
     * Para a sessao sem deslogar o aparelho: volta a funcionar com start.
     */
    public function stop(WhatsAppInstance $whatsappSession): JsonResponse
    {
        return $this->transition($whatsappSession, fn () => $this->waha->stopSession($whatsappSession->session_name));
    }

    public function restart(WhatsAppInstance $whatsappSession): JsonResponse
    {
        return $this->transition($whatsappSession, fn () => $this->waha->restartSession($whatsappSession->session_name));
    }

    /**
     * Desconecta o WhatsApp: remove o aparelho vinculado e exige novo QR.
     */
    public function logout(WhatsAppInstance $whatsappSession): JsonResponse
    {
        $this->requireSameSchool($whatsappSession->school_id);

        return $this->wahaCall(function () use ($whatsappSession) {
            $this->waha->logoutSession($whatsappSession->session_name);

            $whatsappSession->update([
                'status' => WahaService::STATUS_STOPPED,
                'me_id' => null,
                'me_push_name' => null,
                'last_status_at' => now(),
            ]);

            return response()->json([
                'message' => 'Sessao desconectada.',
                'session' => $whatsappSession,
            ]);
        });
    }

    /**
     * Exclui a sessao na WAHA e o registro local.
     */
    public function destroy(WhatsAppInstance $whatsappSession): JsonResponse
    {
        $this->requireSameSchool($whatsappSession->school_id);

        try {
            $this->waha->deleteSession($whatsappSession->session_name);
        } catch (WahaException $e) {
            // Sessao inexistente na WAHA nao impede limpar o registro local.
            if ($e->httpStatus() !== 404) {
                return $this->wahaError($e);
            }
        }

        $whatsappSession->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Conta logada na sessao.
     */
    public function me(WhatsAppInstance $whatsappSession): JsonResponse
    {
        $this->requireSameSchool($whatsappSession->school_id);

        return $this->wahaCall(fn () => response()->json([
            'me' => $this->waha->getMe($whatsappSession->session_name),
        ]));
    }

    /**
     * Verifica se um numero existe no WhatsApp.
     */
    public function checkNumber(Request $request, WhatsAppInstance $whatsappSession): JsonResponse
    {
        $this->requireSameSchool($whatsappSession->school_id);

        $validated = $request->validate([
            'phone' => 'required|string|max:20',
        ]);

        return $this->wahaCall(fn () => response()->json(
            $this->waha->checkNumberExists($whatsappSession->session_name, $validated['phone'])
        ));
    }

    /**
     * Envia uma mensagem de texto.
     */
    public function sendText(Request $request, WhatsAppInstance $whatsappSession): JsonResponse
    {
        $this->requireSameSchool($whatsappSession->school_id);

        $validated = $request->validate([
            'phone' => 'required_without:chat_id|string|max:20',
            'chat_id' => 'required_without:phone|string|max:60',
            'text' => 'required|string|max:4096',
        ]);

        if ($error = $this->ensureWorking($whatsappSession)) {
            return $error;
        }

        return $this->wahaCall(function () use ($whatsappSession, $validated) {
            $chatId = $this->resolveChatId($whatsappSession, $validated);

            if ($chatId === null) {
                return response()->json([
                    'message' => 'Numero nao encontrado no WhatsApp.',
                    'code' => 'NUMBER_NOT_ON_WHATSAPP',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            return response()->json(
                $this->waha->sendText($whatsappSession->session_name, $chatId, $validated['text'])
            );
        });
    }

    /**
     * Envia imagem (por URL ou base64) com legenda opcional.
     */
    public function sendImage(Request $request, WhatsAppInstance $whatsappSession): JsonResponse
    {
        $this->requireSameSchool($whatsappSession->school_id);

        $validated = $request->validate([
            'phone' => 'required_without:chat_id|string|max:20',
            'chat_id' => 'required_without:phone|string|max:60',
            'url' => 'required_without:data|url',
            'data' => 'required_without:url|string',
            'mimetype' => 'nullable|string|max:100',
            'filename' => 'nullable|string|max:255',
            'caption' => 'nullable|string|max:1024',
        ]);

        if ($error = $this->ensureWorking($whatsappSession)) {
            return $error;
        }

        return $this->wahaCall(function () use ($whatsappSession, $validated) {
            $chatId = $this->resolveChatId($whatsappSession, $validated);

            if ($chatId === null) {
                return response()->json([
                    'message' => 'Numero nao encontrado no WhatsApp.',
                    'code' => 'NUMBER_NOT_ON_WHATSAPP',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $file = array_filter([
                'mimetype' => $validated['mimetype'] ?? 'image/jpeg',
                'filename' => $validated['filename'] ?? null,
                'url' => $validated['url'] ?? null,
                'data' => $validated['data'] ?? null,
            ], fn ($value) => $value !== null);

            return response()->json($this->waha->sendImage(
                $whatsappSession->session_name,
                $chatId,
                $file,
                $validated['caption'] ?? null
            ));
        });
    }

    /**
     * Envia um documento (por URL ou base64).
     */
    public function sendFile(Request $request, WhatsAppInstance $whatsappSession): JsonResponse
    {
        $this->requireSameSchool($whatsappSession->school_id);

        $validated = $request->validate([
            'phone' => 'required_without:chat_id|string|max:20',
            'chat_id' => 'required_without:phone|string|max:60',
            'url' => 'required_without:data|url',
            'data' => 'required_without:url|string',
            'mimetype' => 'required|string|max:100',
            'filename' => 'required|string|max:255',
            'caption' => 'nullable|string|max:1024',
        ]);

        if ($error = $this->ensureWorking($whatsappSession)) {
            return $error;
        }

        return $this->wahaCall(function () use ($whatsappSession, $validated) {
            $chatId = $this->resolveChatId($whatsappSession, $validated);

            if ($chatId === null) {
                return response()->json([
                    'message' => 'Numero nao encontrado no WhatsApp.',
                    'code' => 'NUMBER_NOT_ON_WHATSAPP',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $file = array_filter([
                'mimetype' => $validated['mimetype'],
                'filename' => $validated['filename'],
                'url' => $validated['url'] ?? null,
                'data' => $validated['data'] ?? null,
            ], fn ($value) => $value !== null);

            return response()->json($this->waha->sendFile(
                $whatsappSession->session_name,
                $chatId,
                $file,
                $validated['caption'] ?? null
            ));
        });
    }

    // ----------------------------------------------------------------- apoio

    /**
     * Nome da sessao na WAHA: sempre derivado da escola.
     */
    private function buildSessionName(int $schoolId, ?string $label): string
    {
        $suffix = $label ? Str::slug($label) : Str::lower(Str::random(6));

        return "school-{$schoolId}-{$suffix}";
    }

    /**
     * chat_id informado tem precedencia; caso contrario resolve pelo numero,
     * respeitando o chatId que a WAHA devolve (nono digito, @lid, etc).
     */
    private function resolveChatId(WhatsAppInstance $session, array $validated): ?string
    {
        if (! empty($validated['chat_id'])) {
            return $validated['chat_id'];
        }

        return $this->waha->resolveChatId($session->session_name, $validated['phone']);
    }

    /**
     * Bloqueia envio em sessao que nao esta autenticada.
     */
    private function ensureWorking(WhatsAppInstance $session): ?JsonResponse
    {
        try {
            $session->applyWahaState($this->waha->getSession($session->session_name));
        } catch (WahaException $e) {
            return $this->wahaError($e);
        }

        if ($session->isWorking()) {
            return null;
        }

        return response()->json([
            'message' => 'Sessao de WhatsApp nao esta conectada.',
            'code' => 'SESSION_NOT_WORKING',
            'status' => $session->status,
        ], Response::HTTP_CONFLICT);
    }

    /**
     * Aplica a mudanca de estado na WAHA e sincroniza o registro local.
     */
    private function transition(WhatsAppInstance $session, callable $action): JsonResponse
    {
        $this->requireSameSchool($session->school_id);

        return $this->wahaCall(function () use ($session, $action) {
            $action();
            $session->applyWahaState($this->waha->getSession($session->session_name));

            return response()->json($session);
        });
    }

    private function wahaCall(callable $callback): JsonResponse
    {
        try {
            return $callback();
        } catch (WahaException $e) {
            return $this->wahaError($e);
        }
    }

    private function wahaError(WahaException $e): JsonResponse
    {
        return response()->json([
            'message' => 'Falha na integracao com o WhatsApp.',
            'code' => 'WAHA_ERROR',
            'detail' => $e->getMessage(),
        ], $e->apiStatus());
    }
}
