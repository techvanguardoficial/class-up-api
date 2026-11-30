<?php

namespace App\Services;

use App\Exceptions\WahaException;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\PaymentReminder;
use App\Models\WhatsAppInstance;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Monta e envia o aviso de mensalidade em atraso pelo WhatsApp.
 *
 * Cada tentativa fica registrada em payment_reminders, o que serve de
 * historico e tambem evita reenviar o mesmo aviso em sequencia.
 */
class PaymentReminderService
{
    public function __construct(private readonly WahaService $waha)
    {
    }

    /**
     * Sessao de WhatsApp conectada da escola, ou null.
     */
    public function sessionForSchool(int $schoolId): ?WhatsAppInstance
    {
        return WhatsAppInstance::withoutGlobalScopes()
            ->where('school_id', $schoolId)
            ->where('status', WahaService::STATUS_WORKING)
            ->orderBy('id')
            ->first();
    }

    /**
     * Ja houve aviso enviado dentro da janela de reenvio?
     */
    public function recentlyNotified(Payment $payment, ?int $withinDays = null): bool
    {
        $withinDays = $withinDays ?? (int) config('billing.reminders.resend_after_days');

        if ($withinDays <= 0) {
            return false;
        }

        return PaymentReminder::withoutGlobalScopes()
            ->where('payment_id', $payment->id)
            ->where('status', PaymentReminder::STATUS_SENT)
            ->where('sent_at', '>=', now()->subDays($withinDays))
            ->exists();
    }

    public function daysOverdue(Payment $payment): int
    {
        $dueDate = $payment->due_date instanceof Carbon
            ? $payment->due_date
            : Carbon::parse($payment->due_date);

        return max(0, $dueDate->startOfDay()->diffInDays(now()->startOfDay(), false));
    }

    /**
     * Texto do aviso, com os placeholders da config resolvidos.
     */
    public function buildMessage(Payment $payment, ?Guardian $guardian = null, ?string $template = null): string
    {
        $student = $payment->student;

        return str_replace(
            [':guardian', ':student', ':school', ':amount', ':due_date', ':days'],
            [
                $guardian?->name ?: 'responsavel',
                $student?->name ?: 'aluno',
                $student?->school?->name ?: '',
                number_format((float) $payment->amount, 2, ',', '.'),
                ($payment->due_date instanceof Carbon ? $payment->due_date : Carbon::parse($payment->due_date))->format('d/m/Y'),
                (string) $this->daysOverdue($payment),
            ],
            $template ?? (string) config('billing.reminders.message')
        );
    }

    /**
     * Envia o aviso para todos os responsaveis do aluno com telefone.
     *
     * @return Collection<int, PaymentReminder> tentativas registradas
     */
    public function sendFor(Payment $payment): Collection
    {
        $payment->loadMissing('student.school', 'student.guardians');
        $student = $payment->student;

        if (! $student) {
            return collect([$this->record($payment, null, PaymentReminder::STATUS_SKIPPED, [
                'error' => 'Pagamento sem aluno vinculado.',
            ])]);
        }

        $schoolId = (int) $student->school_id;
        $session = $this->sessionForSchool($schoolId);

        if (! $session) {
            return collect([$this->record($payment, null, PaymentReminder::STATUS_SKIPPED, [
                'error' => 'Escola sem sessao de WhatsApp conectada.',
            ])]);
        }

        $guardians = $student->guardians->filter(fn (Guardian $guardian) => filled($guardian->phone));

        if ($guardians->isEmpty()) {
            return collect([
                $this->notifySchool($payment, $session, 'Nenhum responsavel com telefone cadastrado.'),
            ]);
        }

        return $guardians->map(fn (Guardian $guardian) => $this->sendToGuardian($payment, $guardian, $session));
    }

    private function sendToGuardian(Payment $payment, Guardian $guardian, WhatsAppInstance $session): PaymentReminder
    {
        $message = $this->buildMessage($payment, $guardian);

        try {
            $chatId = $this->waha->resolveChatId($session->session_name, $guardian->phone);

            if ($chatId === null) {
                return $this->record($payment, $guardian, PaymentReminder::STATUS_SKIPPED, [
                    'message' => $message,
                    'error' => 'Numero sem WhatsApp: ' . $guardian->phone,
                ]);
            }

            $response = $this->waha->sendText($session->session_name, $chatId, $message);

            return $this->record($payment, $guardian, PaymentReminder::STATUS_SENT, [
                'chat_id' => $chatId,
                'message' => $message,
                'external_id' => is_string($response['id'] ?? null) ? $response['id'] : null,
                'sent_at' => now(),
            ]);
        } catch (WahaException $e) {
            Log::warning('Falha ao enviar aviso de cobranca', [
                'payment_id' => $payment->id,
                'guardian_id' => $guardian->id,
                'error' => $e->getMessage(),
            ]);

            return $this->record($payment, $guardian, PaymentReminder::STATUS_FAILED, [
                'message' => $message,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Fallback: avisa o telefone da escola quando o responsavel nao pode ser
     * alcancado, para que alguem faca a cobranca manualmente.
     */
    private function notifySchool(Payment $payment, WhatsAppInstance $session, string $reason): PaymentReminder
    {
        $school = $payment->student?->school;
        $phone = $school?->phone;

        if (! config('billing.reminders.fallback_to_school') || blank($phone)) {
            return $this->record($payment, null, PaymentReminder::STATUS_SKIPPED, [
                'error' => $reason,
            ]);
        }

        $message = $this->buildMessage(
            $payment,
            null,
            (string) config('billing.reminders.school_fallback_message')
        );

        try {
            $chatId = $this->waha->resolveChatId($session->session_name, $phone);

            if ($chatId === null) {
                return $this->record($payment, null, PaymentReminder::STATUS_SKIPPED, [
                    'recipient' => PaymentReminder::RECIPIENT_SCHOOL,
                    'phone' => $phone,
                    'message' => $message,
                    'error' => $reason . ' Telefone da escola sem WhatsApp: ' . $phone,
                ]);
            }

            $response = $this->waha->sendText($session->session_name, $chatId, $message);

            return $this->record($payment, null, PaymentReminder::STATUS_SENT, [
                'recipient' => PaymentReminder::RECIPIENT_SCHOOL,
                'phone' => $phone,
                'chat_id' => $chatId,
                'message' => $message,
                'external_id' => is_string($response['id'] ?? null) ? $response['id'] : null,
                'error' => $reason,
                'sent_at' => now(),
            ]);
        } catch (WahaException $e) {
            Log::warning('Falha ao avisar a escola sobre cobranca em atraso', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);

            return $this->record($payment, null, PaymentReminder::STATUS_FAILED, [
                'recipient' => PaymentReminder::RECIPIENT_SCHOOL,
                'phone' => $phone,
                'message' => $message,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function record(Payment $payment, ?Guardian $guardian, string $status, array $attributes = []): PaymentReminder
    {
        return PaymentReminder::withoutGlobalScopes()->create(array_merge([
            'school_id' => $payment->student?->school_id,
            'payment_id' => $payment->id,
            'guardian_id' => $guardian?->id,
            'channel' => 'whatsapp',
            'recipient' => PaymentReminder::RECIPIENT_GUARDIAN,
            'status' => $status,
            'phone' => $guardian?->phone,
            'days_overdue' => $this->daysOverdue($payment),
        ], $attributes));
    }
}
