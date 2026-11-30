<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\WahaException;
use App\Http\Controllers\Controller;
use App\Models\Guardian;
use App\Services\PaymentReminderService;
use App\Services\WahaService;
use App\Traits\EnforcesSchoolAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class GuardianController extends Controller
{
    use EnforcesSchoolAccess;

    public function __construct(
        private readonly WahaService $waha,
        private readonly PaymentReminderService $reminders,
    ) {
    }

    /**
     * Admin da escola, ou o proprio responsavel.
     */
    private function canManage(Guardian $guardian): bool
    {
        $user = request()->user();

        if (! $user || $user->school_id === null || $user->school_id !== $guardian->school_id) {
            return false;
        }

        return $user->role === 'admin' || $guardian->user_id === $user->id;
    }

    private function denyUnlessCanManage(Guardian $guardian): void
    {
        if (! $this->canManage($guardian)) {
            $this->denyAccess();
        }
    }

    public function index(Request $request): JsonResponse
    {
        // O global scope do model ja restringe a escola do usuario.
        return response()->json(
            Guardian::with('students:id,name')->paginate($request->integer('per_page') ?: 15)
        );
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireSchoolAdmin();

        $validated = $request->validate([
            // Apenas usuarios da propria escola podem ser vinculados.
            'user_id' => ['required', $this->existsInSchool('users')],
            'name' => 'required|string|max:255',
            'cpf' => 'nullable|string|max:20',
            'phone' => 'nullable|string|max:20',
        ]);

        if (! empty($validated['phone'])) {
            $validated['phone'] = $this->normalizePhone($validated['phone']);
        }

        $guardian = Guardian::create($validated);

        return response()->json($guardian, Response::HTTP_CREATED);
    }

    public function show(Guardian $guardian): JsonResponse
    {
        $this->denyUnlessCanManage($guardian);

        return response()->json($guardian->load('students:id,name'));
    }

    public function update(Request $request, Guardian $guardian): JsonResponse
    {
        $this->denyUnlessCanManage($guardian);

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'cpf' => 'nullable|string|max:20',
            'phone' => 'nullable|string|max:20',
        ]);

        if (! empty($validated['phone'])) {
            $validated['phone'] = $this->normalizePhone($validated['phone']);
        }

        $guardian->update($validated);

        return response()->json($guardian);
    }

    public function destroy(Guardian $guardian): JsonResponse
    {
        $this->requireSchoolAdmin();
        $this->requireSameSchool($guardian->school_id);

        $guardian->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Cadastra ou atualiza o telefone de um responsavel.
     *
     * E o telefone usado pelos avisos de cobranca; sem ele o aviso cai no
     * fallback para o telefone da escola.
     */
    public function updatePhone(Request $request, Guardian $guardian): JsonResponse
    {
        $this->denyUnlessCanManage($guardian);

        return $this->savePhone($request, $guardian);
    }

    /**
     * Cadastra o telefone do responsavel autenticado.
     */
    public function updateMyPhone(Request $request): JsonResponse
    {
        $guardian = Guardian::where('user_id', $request->user()->id)->first();

        if (! $guardian) {
            return response()->json([
                'message' => 'Responsavel nao encontrado para este usuario.',
                'code' => 'GUARDIAN_NOT_FOUND',
            ], Response::HTTP_NOT_FOUND);
        }

        return $this->savePhone($request, $guardian);
    }

    /**
     * Responsaveis da escola sem telefone cadastrado.
     *
     * Serve para fechar a lacuna que leva o aviso de cobranca ao fallback.
     */
    public function missingPhone(Request $request): JsonResponse
    {
        // O OR fica agrupado para nao escapar do global scope da escola.
        $guardians = Guardian::where(function ($query) {
            $query->whereNull('phone')->orWhere('phone', '');
        })
            ->with('students:id,name')
            ->orderBy('name')
            ->paginate($request->integer('per_page') ?: 15);

        return response()->json($guardians);
    }

    private function savePhone(Request $request, Guardian $guardian): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
        ]);

        $phone = $this->normalizePhone($validated['phone']);

        // 10 digitos (fixo com DDD) a 15 (E.164 com pais).
        if (strlen($phone) < 10 || strlen($phone) > 15) {
            return response()->json([
                'message' => 'Telefone invalido: informe DDD e numero.',
                'errors' => ['phone' => ['Telefone invalido: informe DDD e numero.']],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $guardian->update(['phone' => $phone]);

        return response()->json([
            'message' => 'Telefone atualizado.',
            'guardian' => $guardian->fresh(),
            'whatsapp' => $this->checkWhatsApp($guardian, $phone),
        ]);
    }

    /**
     * Checagem informativa do numero no WhatsApp.
     *
     * Nunca impede o cadastro: se a WAHA estiver fora ou a escola nao tiver
     * sessao conectada, devolve apenas "checked" falso.
     */
    private function checkWhatsApp(Guardian $guardian, string $phone): array
    {
        $session = $this->reminders->sessionForSchool((int) $guardian->school_id);

        if (! $session) {
            return ['checked' => false, 'reason' => 'Escola sem sessao de WhatsApp conectada.'];
        }

        try {
            $result = $this->waha->checkNumberExists($session->session_name, $phone);

            return [
                'checked' => true,
                'exists' => (bool) ($result['numberExists'] ?? false),
                'chat_id' => $result['chatId'] ?? null,
            ];
        } catch (WahaException $e) {
            return ['checked' => false, 'reason' => $e->getMessage()];
        }
    }

    private function normalizePhone(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone) ?? '';
    }

    public function subscriptions(Request $request): JsonResponse
    {
        $user = $request->user();
        $guardian = Guardian::where('user_id', $user->id)->first();

        if (! $guardian) {
            return response()->json(['message' => 'Responsável não encontrado.'], 404);
        }

        $students = $guardian->students()->with('studentPaymentPlans.schoolPaymentPlan')->get();

        $subscriptions = [];
        $totalPrice = 0;

        foreach ($students as $student) {
            foreach ($student->studentPaymentPlans as $paymentPlan) {
                $subscriptions[] = [
                    'student_id' => $student->id,
                    'student_name' => $student->name,
                    'payment_plan_id' => $paymentPlan->id,
                    'plan_name' => $paymentPlan->schoolPaymentPlan->name,
                    'plan_description' => $paymentPlan->schoolPaymentPlan->description,
                    'price' => $paymentPlan->schoolPaymentPlan->price,
                    'due_day' => $paymentPlan->getDueDay(),
                    'start_date' => $paymentPlan->start_date,
                    'end_date' => $paymentPlan->end_date,
                    'active' => $paymentPlan->active,
                ];
                $totalPrice += $paymentPlan->schoolPaymentPlan->price;
            }
        }

        return response()->json([
            'subscriptions' => $subscriptions,
            'total_price' => $totalPrice,
            'count' => count($subscriptions),
        ]);
    }
}
