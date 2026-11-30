<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Classroom;
use App\Models\Enrollment;
use App\Models\Grade;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesSchoolContext;
use Tests\TestCase;

/**
 * Integridade dos registros academicos:
 *
 *  - matricula, frequencia, nota e vinculo de responsavel nao se repetem
 *    (nem no banco, nem com uma mensagem clara na API);
 *  - a turma nao passa da capacidade e a ocupacao nao fica a deriva;
 *  - frequencia so de aluno matriculado na turma daquela aula.
 */
class AcademicIntegrityTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSchoolContext;

    // Duplicidade

    public function test_aluno_nao_pode_ser_matriculado_duas_vezes_na_mesma_turma(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $student = $this->createStudent($school);
        $classroom = $this->createClassroom($school);
        $year = (int) now()->format('Y');

        $payload = [
            'student_id' => $student->id,
            'classroom_id' => $classroom->id,
            'year' => $year,
        ];

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/enrollments', $payload)->assertCreated();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/enrollments', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('student_id');

        $this->assertSame(1, Enrollment::withoutGlobalScopes()->count());
    }

    public function test_rematricula_reaproveita_a_matricula_apagada(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $student = $this->createStudent($school);
        $classroom = $this->createClassroom($school);
        $year = (int) now()->format('Y');

        $enrollment = Enrollment::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'student_id' => $student->id,
            'classroom_id' => $classroom->id,
            'status' => 'active',
            'year' => $year,
        ]);
        $enrollment->delete();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/enrollments', [
                'student_id' => $student->id,
                'classroom_id' => $classroom->id,
                'year' => $year,
            ])
            ->assertCreated();

        $this->assertSame(1, Enrollment::withoutGlobalScopes()->withTrashed()->count());
        $this->assertNull(Enrollment::withoutGlobalScopes()->find($enrollment->id)->deleted_at);
    }

    public function test_frequencia_do_mesmo_aluno_no_mesmo_dia_corrige_o_lancamento(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        [$session, $student] = $this->enrolledSession($school);

        $payload = [
            'class_session_id' => $session->id,
            'student_id' => $student->id,
            'date' => now()->toDateString(),
            'status' => 'absent',
        ];

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/attendances', $payload)->assertCreated();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/attendances', [...$payload, 'status' => 'present'])
            ->assertOk();

        $this->assertSame(1, Attendance::withoutGlobalScopes()->count());
        $this->assertSame('present', Attendance::withoutGlobalScopes()->first()->status);
    }

    public function test_nota_repetida_no_mesmo_periodo_e_recusada(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $enrollment = $this->createEnrollment($school);
        $subject = $this->createSubject($school);

        $payload = [
            'enrollment_id' => $enrollment->id,
            'subject_id' => $subject->id,
            'period' => '1 Bimestre',
            'value' => 8.5,
        ];

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/grades', $payload)->assertCreated();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/grades', [...$payload, 'value' => 2])
            ->assertStatus(422)
            ->assertJsonValidationErrors('period');

        $this->assertSame(1, Grade::withoutGlobalScopes()->count());
    }

    public function test_banco_recusa_vinculo_repetido_de_responsavel(): void
    {
        ['school' => $school] = $this->createSchool();
        ['guardian' => $guardian] = $this->createGuardianUser($school);
        $student = $this->createStudent($school);

        $guardian->students()->attach($student->id, ['relationship' => 'mae']);

        $this->expectException(\Illuminate\Database\QueryException::class);

        $guardian->students()->attach($student->id, ['relationship' => 'pai']);
    }

    // Capacidade e ocupacao

    public function test_turma_lotada_recusa_nova_matricula(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $classroom = $this->createClassroom($school);
        $classroom->update(['capacity' => 1]);

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/enrollments', [
            'student_id' => $this->createStudent($school)->id,
            'classroom_id' => $classroom->id,
            'year' => (int) now()->format('Y'),
        ])->assertCreated();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/enrollments', [
                'student_id' => $this->createStudent($school)->id,
                'classroom_id' => $classroom->id,
                'year' => (int) now()->format('Y'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('classroom_id');

        $this->assertSame(1, Enrollment::withoutGlobalScopes()->count());
    }

    public function test_ocupacao_acompanha_matricula_exclusao_e_troca_de_turma(): void
    {
        ['school' => $school] = $this->createSchool();
        $origin = $this->createClassroom($school);
        $target = $this->createClassroom($school);

        $enrollment = Enrollment::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'student_id' => $this->createStudent($school)->id,
            'classroom_id' => $origin->id,
            'status' => 'active',
            'year' => (int) now()->format('Y'),
        ]);

        $this->assertSame(1, $this->enrolledColumn($origin));

        $enrollment->update(['classroom_id' => $target->id]);

        $this->assertSame(0, $this->enrolledColumn($origin));
        $this->assertSame(1, $this->enrolledColumn($target));

        $enrollment->update(['status' => 'finished']);
        $this->assertSame(0, $this->enrolledColumn($target));

        $enrollment->update(['status' => 'active']);
        $enrollment->delete();
        $this->assertSame(0, $this->enrolledColumn($target));
    }

    public function test_matricula_trancada_nao_ocupa_vaga(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $classroom = $this->createClassroom($school);
        $classroom->update(['capacity' => 1]);

        Enrollment::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'student_id' => $this->createStudent($school)->id,
            'classroom_id' => $classroom->id,
            'status' => 'locked',
            'year' => (int) now()->format('Y'),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/enrollments', [
                'student_id' => $this->createStudent($school)->id,
                'classroom_id' => $classroom->id,
                'year' => (int) now()->format('Y'),
            ])
            ->assertCreated();
    }

    // Frequencia exige matricula

    public function test_frequencia_de_aluno_nao_matriculado_e_recusada(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $session = $this->createClassSession($school);
        $outsider = $this->createStudent($school);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/attendances', [
                'class_session_id' => $session->id,
                'student_id' => $outsider->id,
                'date' => now()->toDateString(),
                'status' => 'present',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('student_id');

        $this->assertSame(0, Attendance::withoutGlobalScopes()->count());
    }

    public function test_frequencia_recusa_status_fora_do_vocabulario(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        [$session, $student] = $this->enrolledSession($school);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/attendances', [
                'class_session_id' => $session->id,
                'student_id' => $student->id,
                'date' => now()->toDateString(),
                'status' => 'qualquer coisa',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_matricula_recusa_status_fora_do_vocabulario(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/enrollments', [
                'student_id' => $this->createStudent($school)->id,
                'classroom_id' => $this->createClassroom($school)->id,
                'year' => (int) now()->format('Y'),
                'status' => 'inactive',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    /**
     * Uma aula com um aluno matriculado na turma dela.
     *
     * @return array{0: \App\Models\ClassSession, 1: \App\Models\Student}
     */
    private function enrolledSession($school): array
    {
        $session = $this->createClassSession($school);
        $student = $this->createStudent($school);

        Enrollment::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'student_id' => $student->id,
            'classroom_id' => $session->classroom_id,
            'status' => 'active',
            'year' => (int) now()->format('Y'),
        ]);

        return [$session, $student];
    }

    private function enrolledColumn(Classroom $classroom): int
    {
        return (int) Classroom::withoutGlobalScopes()->find($classroom->id)->enrolled;
    }
}
