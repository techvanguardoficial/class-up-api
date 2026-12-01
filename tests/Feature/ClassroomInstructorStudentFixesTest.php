<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\Instructor;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesSchoolContext;
use Tests\TestCase;

/**
 * Cobre os cinco defeitos de cadastro corrigidos:
 *
 *  1. turma nao tinha coluna instructor_id, so a relacao morta no model;
 *  2. /classrooms aceitava school_id do cliente em store e update;
 *  3. unicidade de e-mail do instrutor era montada errada (nunca acusava
 *     duplicado na propria escola e colidia entre escolas diferentes);
 *  4. update do aluno validava unicidade de students.email, coluna que
 *     nao existe;
 *  5. campos preenchidos no formulario eram descartados em silencio.
 */
class ClassroomInstructorStudentFixesTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSchoolContext;

    // 1. Professor responsavel pela turma

    public function test_turma_aceita_professor_responsavel(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $instructor = $this->createInstructor($school);

        $response = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/classrooms', [
            'name' => '1 Ano A',
            'capacity' => 30,
            'year' => 2026,
            'instructor_id' => $instructor->id,
        ]);

        $response->assertCreated();

        $this->assertDatabaseHas('classrooms', [
            'id' => $response->json('id'),
            'instructor_id' => $instructor->id,
        ]);
    }

    public function test_turma_devolve_o_professor_carregado(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $instructor = $this->createInstructor($school);
        $classroom = $this->createClassroom($school);
        $classroom->update(['instructor_id' => $instructor->id]);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/classrooms/{$classroom->id}")
            ->assertOk()
            ->assertJsonPath('instructor.name', $instructor->name);
    }

    public function test_turma_recusa_professor_de_outra_escola(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        ['school' => $other] = $this->createSchool();
        $foreign = $this->createInstructor($other);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/classrooms', [
                'name' => 'Turma invasora',
                'capacity' => 10,
                'instructor_id' => $foreign->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('instructor_id');
    }

    // 2. school_id nunca vem do cliente

    public function test_turma_e_criada_na_escola_do_usuario_mesmo_com_school_id_forjado(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        ['school' => $other] = $this->createSchool();

        $response = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/classrooms', [
            'name' => 'Turma',
            'capacity' => 20,
            'school_id' => $other->id,
        ]);

        $response->assertCreated();

        $classroom = Classroom::withoutGlobalScopes()->find($response->json('id'));
        $this->assertSame($school->id, $classroom->school_id);
    }

    public function test_turma_nao_pode_ser_movida_para_outra_escola(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        ['school' => $other] = $this->createSchool();
        $classroom = $this->createClassroom($school);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/classrooms/{$classroom->id}", [
                'name' => 'Turma renomeada',
                'school_id' => $other->id,
            ])
            ->assertOk();

        $this->assertSame(
            $school->id,
            Classroom::withoutGlobalScopes()->find($classroom->id)->school_id
        );
    }

    // 3. E-mail do instrutor: unico por escola, livre entre escolas

    public function test_instrutor_duplicado_na_mesma_escola_e_recusado_com_422(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $existing = $this->createInstructor($school);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/instructors', [
                'name' => 'Outro professor',
                'email' => $existing->email,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_mesmo_email_pode_existir_em_escolas_diferentes(): void
    {
        ['school' => $other] = $this->createSchool();
        $foreign = $this->createInstructor($other);

        ['admin' => $admin] = $this->createSchool();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/instructors', [
                'name' => 'Professor homonimo',
                'email' => $foreign->email,
            ])
            ->assertCreated();
    }

    public function test_instrutor_pode_ser_salvo_mantendo_o_proprio_email(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $instructor = $this->createInstructor($school);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/instructors/{$instructor->id}", [
                'name' => 'Nome novo',
                'email' => $instructor->email,
            ])
            ->assertOk();

        $this->assertSame(
            'Nome novo',
            Instructor::withoutGlobalScopes()->find($instructor->id)->name
        );
    }

    // 4. students.email nao existe

    public function test_atualizar_aluno_com_email_no_corpo_nao_quebra(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $student = $this->createStudent($school, null, ['user_id' => $admin->id]);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/students/{$student->id}", [
                'name' => 'Aluno atualizado',
                'email' => 'aluno@exemplo.com',
            ])
            ->assertOk();

        $this->assertSame(
            'Aluno atualizado',
            Student::withoutGlobalScopes()->find($student->id)->name
        );
    }

    // 5. Campos que o formulario preenche precisam ser gravados

    public function test_cadastro_de_aluno_grava_foto_proxima_serie_e_escola_externa(): void
    {
        ['admin' => $admin] = $this->createSchool();

        $response = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/students', [
            'name' => 'Joao Silva',
            'modality' => 'Presencial',
            'level' => '9 Ano',
            'outside_school_name' => 'Colegio Sao Joao',
            'photo_url' => 'https://exemplo.com/foto.jpg',
            'next_class' => '1 Ano EM',
        ]);

        $response->assertCreated();

        $student = Student::withoutGlobalScopes()->find($response->json('student.id'));

        $this->assertSame('Colegio Sao Joao', $student->outside_school_name);
        $this->assertSame('https://exemplo.com/foto.jpg', $student->photo_url);
        $this->assertSame('1 Ano EM', $student->next_class);
    }

    public function test_dados_do_responsavel_nao_sao_aceitos_na_ficha_do_aluno(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $student = $this->createStudent($school, null, ['user_id' => $admin->id]);

        // Passavam pela validacao e eram descartados sem aviso; agora a API
        // recusa, para que a tela nao prometa salvar o que nao salva.
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/students/{$student->id}", [
                'guardian_name' => 'Maria',
                'guardian_phone' => '11999999999',
            ])
            ->assertStatus(422);
    }
    // Materia: mesmo caso da turma, school_id nunca vem do cliente

    public function test_materia_e_criada_na_escola_do_usuario_sem_school_id(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        ['school' => $other] = $this->createSchool();

        $response = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/subjects', [
            'name' => 'Matematica',
            'school_id' => $other->id,
        ]);

        $response->assertCreated();

        $subject = \App\Models\Subject::withoutGlobalScopes()->find($response->json('id'));
        $this->assertSame($school->id, $subject->school_id);
    }

    public function test_materia_nao_pode_ser_movida_para_outra_escola(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        ['school' => $other] = $this->createSchool();
        $subject = $this->createSubject($school);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/subjects/{$subject->id}", [
                'name' => 'Matematica II',
                'school_id' => $other->id,
            ])
            ->assertOk();

        $this->assertSame(
            $school->id,
            \App\Models\Subject::withoutGlobalScopes()->find($subject->id)->school_id
        );
    }

    // Dias da semana: um unico formato, minusculas e em ingles

    public function test_dias_da_semana_sao_gravados_em_minusculas(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();

        $response = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/classes', [
            'name' => 'Matematica 9A',
            'classroom_id' => $this->createClassroom($school)->id,
            'instructor_id' => $this->createInstructor($school)->id,
            'start_time' => '08:00',
            'end_time' => '09:00',
            'days' => ['Monday', 'WEDNESDAY', ' friday '],
            'modality' => 'Presencial',
        ]);

        $response->assertCreated();

        $session = \App\Models\ClassSession::withoutGlobalScopes()->find($response->json('id'));
        $this->assertSame(['monday', 'wednesday', 'friday'], $session->days);
    }

    public function test_dia_da_semana_invalido_e_recusado(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/classes', [
                'name' => 'Matematica 9A',
                'classroom_id' => $this->createClassroom($school)->id,
                'instructor_id' => $this->createInstructor($school)->id,
                'start_time' => '08:00',
                'end_time' => '09:00',
                'days' => ['segunda'],
                'modality' => 'Presencial',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('days.0');
    }
}
