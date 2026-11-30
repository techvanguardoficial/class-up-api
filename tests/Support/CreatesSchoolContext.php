<?php

namespace Tests\Support;

use App\Models\Guardian;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\School;
use App\Models\SchoolPaymentPlan;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Monta escolas completas (escola + admin + assinatura ativa) para os testes
 * de isolamento por tenant.
 */
trait CreatesSchoolContext
{
    /**
     * Cria uma escola com um usuário admin e assinatura ativa.
     *
     * @return array{school: School, admin: User}
     */
    protected function createSchool(string $name = null): array
    {
        $name = $name ?? 'Escola ' . Str::random(6);

        $admin = User::factory()->create(['role' => 'admin']);

        $school = School::create([
            'name' => $name,
            'slug' => Str::slug($name) . '-' . Str::lower(Str::random(4)),
            'owner_id' => $admin->id,
            'invite_code' => Str::upper(Str::random(6)),
            'active' => true,
        ]);

        $admin->update(['school_id' => $school->id]);

        $plan = Plan::firstOrCreate(
            ['name' => 'Plano de Teste'],
            ['price' => 100, 'billing_cycle' => 'monthly', 'active' => true]
        );

        Subscription::create([
            'school_id' => $school->id,
            'user_id' => $admin->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
        ]);

        return ['school' => $school, 'admin' => $admin->fresh()];
    }

    /**
     * Cria um usuário não admin (responsável) vinculado à escola.
     */
    protected function createGuardianUser(School $school): array
    {
        $user = User::factory()->create([
            'role' => 'user',
            'school_id' => $school->id,
        ]);

        $guardian = Guardian::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'user_id' => $user->id,
            'name' => $user->name,
        ]);

        return ['user' => $user, 'guardian' => $guardian];
    }

    /**
     * Cria um aluno na escola informada, opcionalmente vinculado a um responsável.
     */
    protected function createStudent(School $school, ?Guardian $guardian = null, array $attributes = []): Student
    {
        $student = Student::withoutGlobalScopes()->create(array_merge([
            'school_id' => $school->id,
            'name' => 'Aluno ' . Str::random(5),
            'modality' => 'presencial',
            'level' => 'basico',
            'status' => 'active',
        ], $attributes));

        if ($guardian) {
            $guardian->students()->attach($student->id, ['relationship' => 'mãe']);
        }

        return $student;
    }

    /**
     * Cria um plano de pagamento da escola.
     */
    protected function createSchoolPaymentPlan(School $school): SchoolPaymentPlan
    {
        return SchoolPaymentPlan::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'name' => 'Mensalidade',
            'price' => 250,
            'due_day' => 10,
            'active' => true,
        ]);
    }

    /**
     * Cria um pagamento pendente para o aluno.
     */
    protected function createPayment(Student $student, array $attributes = []): Payment
    {
        return Payment::create(array_merge([
            'student_id' => $student->id,
            'amount' => 250,
            'due_date' => now()->addDays(5),
            'status' => 'pending',
        ], $attributes));
    }
}
