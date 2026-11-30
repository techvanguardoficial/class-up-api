<?php

namespace App\Jobs;

use App\Models\Payment;
use App\Services\PaymentReminderService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Envia o aviso de cobranca de um pagamento.
 *
 * Um job por pagamento: uma falha de rede em um responsavel nao interrompe
 * a fila dos demais, e a propria fila cuida das retentativas.
 */
class SendOverduePaymentReminder implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 3;

    /**
     * Espera entre as retentativas (segundos).
     *
     * @var array<int, int>
     */
    public array $backoff = [60, 300];

    /** Tempo da trava de unicidade (segundos). */
    public int $uniqueFor = 3600;

    public function __construct(public readonly int $paymentId)
    {
    }

    public function handle(PaymentReminderService $reminders): void
    {
        $payment = Payment::with('student.school', 'student.guardians')->find($this->paymentId);

        if (! $payment) {
            return;
        }

        // O pagamento pode ter sido quitado entre o agendamento e a execucao.
        if ($payment->status !== 'late') {
            return;
        }

        if ($reminders->recentlyNotified($payment)) {
            return;
        }

        $reminders->sendFor($payment);
    }

    /**
     * Evita dois jobs do mesmo pagamento na fila ao mesmo tempo.
     */
    public function uniqueId(): string
    {
        return 'payment-reminder-' . $this->paymentId;
    }
}
