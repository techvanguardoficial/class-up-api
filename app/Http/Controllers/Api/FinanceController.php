<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\StudentPaymentPlan;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class FinanceController extends Controller
{
    /**
     * Return financial summary based on school payment plans.
     *
     * Query params:
     *   - months (int, default 12): look-back window in months
     *
     * O recorte mensal e montado em memoria a partir de consultas agregadas
     * (planos ativos, recebimentos por mes e recebimentos por aluno/mes). A
     * versao anterior consultava dentro do laco de meses e fazia um exists()
     * por aluno, o que custava meses x alunos queries.
     */
    public function summary(Request $request)
    {
        $schoolId = $request->user()->school_id;
        $months = (int) $request->query('months', 12);
        $months = min(max($months, 1), 24);
        $since = now()->subMonths($months)->startOfMonth();

        $windowStart = now()->subMonths($months - 1)->startOfMonth();
        $windowEnd = now()->endOfMonth();

        // Total expected revenue (active subscriptions)
        $totalExpected = StudentPaymentPlan::join('school_payment_plans', 'student_payment_plans.school_payment_plan_id', '=', 'school_payment_plans.id')
            ->where('school_payment_plans.school_id', $schoolId)
            ->where('student_payment_plans.active', true)
            ->sum('school_payment_plans.price');

        // Recebido, atrasado, pendente e inadimplentes em uma unica varredura.
        $totals = Payment::join('school_payment_plans', 'payments.school_payment_plan_id', '=', 'school_payment_plans.id')
            ->where('school_payment_plans.school_id', $schoolId)
            ->selectRaw(
                "SUM(CASE WHEN payments.status = 'paid' AND payments.paid_date >= ? THEN payments.amount ELSE 0 END) as revenue,"
                . " SUM(CASE WHEN payments.status = 'late' THEN payments.amount ELSE 0 END) as overdue,"
                . " SUM(CASE WHEN payments.status = 'pending' THEN payments.amount ELSE 0 END) as pending,"
                . " COUNT(DISTINCT CASE WHEN payments.status = 'late' THEN payments.student_id END) as students_with_late_pay",
                [$since]
            )
            ->first();

        $totalRevenue = (float) ($totals->revenue ?? 0);
        $totalOverdue = (float) ($totals->overdue ?? 0);
        $totalPending = (float) ($totals->pending ?? 0);
        $studentsWithLatePay = (int) ($totals->students_with_late_pay ?? 0);

        // Planos ativos da escola, carregados uma unica vez.
        $activePlans = StudentPaymentPlan::join('school_payment_plans', 'student_payment_plans.school_payment_plan_id', '=', 'school_payment_plans.id')
            ->where('school_payment_plans.school_id', $schoolId)
            ->where('student_payment_plans.active', true)
            ->select(
                'student_payment_plans.student_id',
                'student_payment_plans.start_date',
                'student_payment_plans.end_date',
                'school_payment_plans.price'
            )
            ->get()
            ->map(fn ($plan) => [
                'student_id' => (int) $plan->student_id,
                'price' => (float) $plan->price,
                'start_date' => Carbon::parse($plan->start_date),
                'end_date' => $plan->end_date ? Carbon::parse($plan->end_date) : null,
            ]);

        // Recebimentos agregados por mes.
        $revenueByMonth = Payment::join('school_payment_plans', 'payments.school_payment_plan_id', '=', 'school_payment_plans.id')
            ->where('school_payment_plans.school_id', $schoolId)
            ->where('payments.status', 'paid')
            ->whereBetween('payments.paid_date', [$windowStart, $windowEnd])
            ->groupBy('month')
            ->selectRaw("DATE_FORMAT(payments.paid_date, '%Y-%m') as month, SUM(payments.amount) as total")
            ->pluck('total', 'month');

        // Pares aluno/mes com pelo menos um pagamento quitado na janela.
        $paidStudentMonths = collect();
        $studentIds = $activePlans->pluck('student_id')->unique()->values();

        if ($studentIds->isNotEmpty()) {
            $paidStudentMonths = Payment::whereIn('student_id', $studentIds)
                ->where('status', 'paid')
                ->whereBetween('paid_date', [$windowStart, $windowEnd])
                ->distinct()
                ->selectRaw("student_id, DATE_FORMAT(paid_date, '%Y-%m') as month")
                ->get()
                ->map(fn ($row) => $row->student_id . '|' . $row->month)
                ->flip();
        }

        // Monthly breakdown: subscriptions vs payments vs overdue
        $monthly = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $monthStart = now()->subMonths($i)->startOfMonth();
            $monthEnd = $monthStart->copy()->endOfMonth();
            $monthKey = $monthStart->format('Y-m');

            $subscriptions = 0.0;
            $overdue = 0.0;

            foreach ($activePlans as $plan) {
                // Plano encerrado antes deste mes nao conta em nenhuma coluna.
                if ($plan['end_date'] !== null && $plan['end_date'] < $monthStart) {
                    continue;
                }

                // Subscriptions active during this month
                if ($plan['start_date'] <= $monthEnd) {
                    $subscriptions += $plan['price'];
                }

                // Overdue: plano ativo iniciado antes do mes e sem pagamento quitado nele
                if ($plan['start_date'] < $monthStart
                    && ! $paidStudentMonths->has($plan['student_id'] . '|' . $monthKey)) {
                    $overdue += $plan['price'];
                }
            }

            $subscriptionsAmount = round($subscriptions, 2);
            $revenueAmount = round((float) ($revenueByMonth[$monthKey] ?? 0), 2);
            $overdueAmount = round($overdue, 2);
            $pending = $subscriptionsAmount - $revenueAmount;

            $monthly[] = [
                'month'           => $monthKey,
                'subscriptions'   => $subscriptionsAmount,
                'revenue'         => $revenueAmount,
                'overdue'         => $overdueAmount,
                'pending'         => $pending,
                'conversion_rate' => $subscriptionsAmount > 0 ? round(($revenueAmount / $subscriptionsAmount) * 100, 2) : 0,
            ];
        }

        // Payment methods breakdown
        $byMethod = Payment::join('school_payment_plans', 'payments.school_payment_plan_id', '=', 'school_payment_plans.id')
            ->where('school_payment_plans.school_id', $schoolId)
            ->where('payments.status', 'paid')
            ->where('payments.paid_date', '>=', $since)
            ->leftJoin('payment_methods', 'payments.payment_method_id', '=', 'payment_methods.id')
            ->groupBy('payment_methods.name')
            ->select(
                'payment_methods.name',
                DB::raw('COUNT(*) as count'),
                DB::raw('SUM(payments.amount) as total')
            )
            ->get()
            ->map(fn ($row) => [
                'method' => $row->name ?? 'Sem método',
                'count'  => $row->count,
                'total'  => round($row->total, 2),
            ]);

        // Plans breakdown
        $byPlan = Payment::join('school_payment_plans', 'payments.school_payment_plan_id', '=', 'school_payment_plans.id')
            ->where('school_payment_plans.school_id', $schoolId)
            ->where('payments.status', 'paid')
            ->where('payments.paid_date', '>=', $since)
            ->groupBy('school_payment_plans.name')
            ->select(
                'school_payment_plans.name',
                DB::raw('COUNT(*) as count'),
                DB::raw('SUM(payments.amount) as total')
            )
            ->get()
            ->map(fn ($row) => [
                'plan'  => $row->name,
                'count' => $row->count,
                'total' => round($row->total, 2),
            ]);

        return response()->json([
            'currency'                => 'BRL',
            'total_expected'          => round($totalExpected ?? 0, 2),
            'total_revenue'           => round($totalRevenue, 2),
            'total_overdue'           => round($totalOverdue, 2),
            'total_pending'           => round($totalPending, 2),
            'conversion_rate'         => $totalExpected > 0 ? round(($totalRevenue / $totalExpected) * 100, 2) : 0,
            'students_with_late_pay'  => $studentsWithLatePay,
            'monthly'                 => $monthly,
            'by_method'               => $byMethod,
            'by_plan'                 => $byPlan,
        ]);
    }
}
