<?php

namespace App\Console\Commands;

use App\Jobs\SendOverduePaymentReminder;
use App\Models\Payment;
use App\Services\PaymentReminderService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Varre os pagamentos em atraso e dispara o aviso de cobranca.
 */
class SendOverduePaymentReminders extends Command
{
    protected $signature = 'payments:remind-overdue
                            {--school= : Limita a uma escola}
                            {--days= : Dias de atraso a avisar (ex.: 1,5,15), sobrepondo a config}
                            {--all-days : Avisa qualquer pagamento em atraso, ignorando os dias configurados}
                            {--sync : Envia na hora, sem passar pela fila}
                            {--dry-run : Apenas lista o que seria enviado}';

    protected $description = 'Envia aviso de mensalidade em atraso pelo WhatsApp';

    public function handle(PaymentReminderService $reminders): int
    {
        if (! config('billing.reminders.enabled')) {
            $this->warn('Avisos de cobranca desativados (BILLING_REMINDERS_ENABLED=false).');

            return self::SUCCESS;
        }

        $markedLate = $this->markOverdueAsLate();

        if ($markedLate > 0) {
            $this->line("Pagamentos marcados como atrasados: {$markedLate}");
        }

        $payments = $this->overduePayments($reminders);

        if ($payments->isEmpty()) {
            $this->info('Nenhum pagamento em atraso a avisar.');

            return self::SUCCESS;
        }

        $this->line("Pagamentos a avisar: {$payments->count()}");

        foreach ($payments as $payment) {
            $days = $reminders->daysOverdue($payment);
            $label = sprintf(
                '#%d %s - R$ %s - %d dia(s)',
                $payment->id,
                $payment->student?->name ?? 'sem aluno',
                number_format((float) $payment->amount, 2, ',', '.'),
                $days
            );

            if ($this->option('dry-run')) {
                $this->line("  [dry-run] {$label}");

                continue;
            }

            if ($this->option('sync')) {
                $results = $reminders->sendFor($payment);
                $sent = $results->where('status', 'sent')->count();
                $this->line("  {$label} - enviados: {$sent}/{$results->count()}");

                continue;
            }

            SendOverduePaymentReminder::dispatch($payment->id);
            $this->line("  {$label} - na fila");
        }

        return self::SUCCESS;
    }

    /**
     * Pagamentos pendentes com vencimento passado viram "late".
     */
    private function markOverdueAsLate(): int
    {
        if (! config('billing.reminders.mark_late')) {
            return 0;
        }

        $query = Payment::where('status', 'pending')
            ->whereDate('due_date', '<', now()->startOfDay());

        if ($school = $this->option('school')) {
            $query->whereHas('student', fn ($q) => $q->where('school_id', $school));
        }

        return $query->update(['status' => 'late']);
    }

    /**
     * Pagamentos em atraso elegiveis ao aviso de hoje.
     */
    private function overduePayments(PaymentReminderService $reminders)
    {
        $query = Payment::with('student.school', 'student.guardians')
            ->where('status', 'late')
            ->whereDate('due_date', '<', now()->startOfDay());

        if ($school = $this->option('school')) {
            $query->whereHas('student', fn ($q) => $q->where('school_id', $school));
        }

        if (! $this->option('all-days') && ($dates = $this->targetDueDates())->isNotEmpty()) {
            $query->whereIn(
                DB::raw('DATE(due_date)'),
                $dates->map(fn (Carbon $date) => $date->toDateString())->all()
            );
        }

        return $query->orderBy('due_date')
            ->limit((int) config('billing.reminders.max_per_run'))
            ->get()
            ->reject(fn (Payment $payment) => $reminders->recentlyNotified($payment))
            ->values();
    }

    /**
     * Converte "dias de atraso" em datas de vencimento concretas.
     */
    private function targetDueDates()
    {
        $raw = $this->option('days') ?? config('billing.reminders.days_overdue');

        return collect(explode(',', (string) $raw))
            ->map(fn ($day) => trim($day))
            ->filter(fn ($day) => $day !== '' && ctype_digit($day))
            ->map(fn ($day) => now()->startOfDay()->subDays((int) $day))
            ->values();
    }
}
