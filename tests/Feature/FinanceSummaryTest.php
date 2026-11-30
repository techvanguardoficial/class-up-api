<?php

namespace Tests\Feature;

use App\Models\PaymentMethod;
use App\Models\StudentPaymentPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesSchoolContext;
use Tests\TestCase;

class FinanceSummaryTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSchoolContext;

    /**
     * Cenario fixo: 1 plano de R$ 250, 3 alunos com plano ativo desde 2 anos
     * atras. Um deles pagou no mes passado, os outros nunca pagaram.
     */
    private function seedScenario(): array
    {
        $context = $this->createSchool();
        $school = $context['school'];
        $plan = $this->createSchoolPaymentPlan($school);
        $method = PaymentMethod::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'name' => 'PIX',
            'active' => true,
        ]);

        $students = [];
        for ($i = 0; $i < 3; $i++) {
            $student = $this->createStudent($school);
            StudentPaymentPlan::create([
                'student_id' => $student->id,
                'school_payment_plan_id' => $plan->id,
                'start_date' => now()->subYears(2)->toDateString(),
                'active' => true,
            ]);
            $students[] = $student;
        }

        // Pagamento quitado no mes passado para o primeiro aluno
        $this->createPayment($students[0], [
            'school_payment_plan_id' => $plan->id,
            'payment_method_id' => $method->id,
            'status' => 'paid',
            'due_date' => now()->subMonth()->startOfMonth()->addDays(9),
            'paid_date' => now()->subMonth()->startOfMonth()->addDays(9),
        ]);

        // Um atraso e um pendente, para os totais
        $this->createPayment($students[1], [
            'school_payment_plan_id' => $plan->id,
            'status' => 'late',
            'due_date' => now()->subMonths(2),
        ]);
        $this->createPayment($students[2], [
            'school_payment_plan_id' => $plan->id,
            'status' => 'pending',
            'due_date' => now()->addDays(5),
        ]);

        return $context;
    }

    public function test_summary_totals_and_monthly_breakdown(): void
    {
        ['admin' => $admin] = $this->seedScenario();

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/v1/finance/summary?months=3')->assertOk();

        $response->assertJsonPath('currency', 'BRL')
            ->assertJsonPath('total_expected', 750)
            ->assertJsonPath('total_revenue', 250)
            ->assertJsonPath('total_overdue', 250)
            ->assertJsonPath('total_pending', 250)
            ->assertJsonPath('students_with_late_pay', 1)
            ->assertJsonCount(3, 'monthly');

        $monthly = collect($response->json('monthly'))->keyBy('month');

        $lastMonth = $monthly[now()->subMonth()->format('Y-m')];
        $this->assertSame(750.0, (float) $lastMonth['subscriptions']);
        $this->assertSame(250.0, (float) $lastMonth['revenue']);
        // Dois alunos sem pagamento quitado no mes
        $this->assertSame(500.0, (float) $lastMonth['overdue']);
        $this->assertSame(500.0, (float) $lastMonth['pending']);

        $currentMonth = $monthly[now()->format('Y-m')];
        $this->assertSame(750.0, (float) $currentMonth['subscriptions']);
        $this->assertSame(0.0, (float) $currentMonth['revenue']);
        $this->assertSame(750.0, (float) $currentMonth['overdue']);

        $this->assertSame(
            [['method' => 'PIX', 'count' => 1, 'total' => 250]],
            $response->json('by_method')
        );
        $this->assertSame('Mensalidade', $response->json('by_plan.0.plan'));
    }

    public function test_plan_ended_before_the_window_is_ignored(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $plan = $this->createSchoolPaymentPlan($school);

        StudentPaymentPlan::create([
            'student_id' => $this->createStudent($school)->id,
            'school_payment_plan_id' => $plan->id,
            'start_date' => now()->subYears(2)->toDateString(),
            'end_date' => now()->subYear()->toDateString(),
            'active' => true,
        ]);

        Sanctum::actingAs($admin);

        $monthly = collect($this->getJson('/api/v1/finance/summary?months=2')->assertOk()->json('monthly'));

        $this->assertSame([0.0, 0.0], $monthly->pluck('subscriptions')->map(fn ($v) => (float) $v)->all());
        $this->assertSame([0.0, 0.0], $monthly->pluck('overdue')->map(fn ($v) => (float) $v)->all());
    }

    public function test_summary_query_count_does_not_grow_with_months_or_students(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $plan = $this->createSchoolPaymentPlan($school);

        for ($i = 0; $i < 30; $i++) {
            StudentPaymentPlan::create([
                'student_id' => $this->createStudent($school)->id,
                'school_payment_plan_id' => $plan->id,
                'start_date' => now()->subYears(2)->toDateString(),
                'active' => true,
            ]);
        }

        Sanctum::actingAs($admin);

        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });

        $this->getJson('/api/v1/finance/summary?months=24')->assertOk();

        // Antes da correcao: ~800 queries (meses x alunos). O limite abaixo
        // existe para travar a regressao, nao para medir o valor exato.
        $this->assertLessThanOrEqual(
            15,
            $count,
            "finance/summary executou {$count} queries: o agrupamento por mes/aluno regrediu para consultas em laco."
        );
    }
}
