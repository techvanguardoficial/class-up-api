<?php

namespace Tests\Feature;

use App\Models\Modality;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesSchoolContext;
use Tests\TestCase;

/**
 * Impede que um tenant referencie registros de outra escola ao criar
 * matriculas, presencas, notas, aulas e certificados, e protege os catalogos
 * compartilhados (tipos de escola e modalidades de sistema).
 */
class CrossSchoolReferencesTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSchoolContext;

    public function test_enrollment_rejects_student_from_another_school(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $other] = $this->createSchool('Escola B');

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/enrollments', [
            'student_id' => $this->createStudent($other)->id,
            'classroom_id' => $this->createClassroom($school)->id,
            'year' => (int) now()->format('Y'),
        ])->assertStatus(422)->assertJsonValidationErrors('student_id');

        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_enrollment_rejects_classroom_from_another_school(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $other] = $this->createSchool('Escola B');

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/enrollments', [
            'student_id' => $this->createStudent($school)->id,
            'classroom_id' => $this->createClassroom($other)->id,
            'year' => (int) now()->format('Y'),
        ])->assertStatus(422)->assertJsonValidationErrors('classroom_id');
    }

    public function test_enrollment_accepts_records_from_the_same_school(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/enrollments', [
            'student_id' => $this->createStudent($school)->id,
            'classroom_id' => $this->createClassroom($school)->id,
            'year' => (int) now()->format('Y'),
        ])->assertCreated();

        $this->assertDatabaseCount('enrollments', 1);
    }

    public function test_attendance_rejects_class_session_from_another_school(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $other] = $this->createSchool('Escola B');

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/attendances', [
            'class_session_id' => $this->createClassSession($other)->id,
            'student_id' => $this->createStudent($school)->id,
            'date' => now()->toDateString(),
            'status' => 'present',
        ])->assertStatus(422)->assertJsonValidationErrors('class_session_id');
    }

    public function test_grade_rejects_enrollment_from_another_school(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $other] = $this->createSchool('Escola B');

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/grades', [
            'enrollment_id' => $this->createEnrollment($other)->id,
            'subject_id' => $this->createSubject($school)->id,
            'period' => '1o bimestre',
            'value' => 8.5,
        ])->assertStatus(422)->assertJsonValidationErrors('enrollment_id');
    }

    public function test_class_session_rejects_instructor_from_another_school(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $other] = $this->createSchool('Escola B');

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/classes', [
            'name' => 'Aula de teste',
            'classroom_id' => $this->createClassroom($school)->id,
            'instructor_id' => $this->createInstructor($other)->id,
            'start_time' => '08:00',
            'end_time' => '09:00',
            'days' => ['Monday'],
            'modality' => 'presencial',
        ])->assertStatus(422)->assertJsonValidationErrors('instructor_id');
    }

    public function test_certificate_rejects_template_from_another_school(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $other] = $this->createSchool('Escola B');

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/certificates', [
            'student_id' => $this->createStudent($school)->id,
            'template_id' => $this->createCertificateTemplate($other)->id,
            'course_name' => 'Curso',
            'instructor_name' => 'Professor',
            'issue_date' => now()->toDateString(),
        ])->assertStatus(422)->assertJsonValidationErrors('template_id');
    }

    public function test_school_types_are_read_only(): void
    {
        ['admin' => $admin] = $this->createSchool();
        $schoolType = \App\Models\SchoolType::create([
            'name' => 'Escola de idiomas',
            'description' => 'Catalogo compartilhado',
        ]);

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/school-types')->assertOk();
        $this->getJson("/api/v1/school-types/{$schoolType->id}")->assertOk();

        foreach ([
            ['postJson', '/api/v1/school-types'],
            ['putJson', "/api/v1/school-types/{$schoolType->id}"],
            ['deleteJson', "/api/v1/school-types/{$schoolType->id}"],
        ] as [$method, $uri]) {
            $status = $this->{$method}($uri, ['name' => 'Invadido', 'description' => 'x'])->status();
            $this->assertContains($status, [404, 405], "{$method} {$uri} deveria estar indisponivel.");
        }

        $this->assertNotSame('Invadido', $schoolType->fresh()->name);
    }

    public function test_system_modality_cannot_be_updated_or_deleted(): void
    {
        ['admin' => $admin] = $this->createSchool();

        $system = Modality::withoutGlobalScopes()->create([
            'name' => 'Presencial (sistema)',
            'school_id' => null,
        ]);

        Sanctum::actingAs($admin);

        // Continua visivel na listagem compartilhada
        $this->getJson('/api/v1/modalities')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Presencial (sistema)']);

        $this->putJson("/api/v1/modalities/{$system->id}", ['name' => 'Invadida'])
            ->assertForbidden();
        $this->deleteJson("/api/v1/modalities/{$system->id}")
            ->assertForbidden();

        $this->assertSame('Presencial (sistema)', $system->fresh()->name);
    }

    public function test_own_modality_can_be_updated(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();

        $modality = Modality::withoutGlobalScopes()->create([
            'name' => 'Semipresencial',
            'school_id' => $school->id,
        ]);

        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/modalities/{$modality->id}", ['name' => 'Hibrida'])
            ->assertOk()
            ->assertJsonPath('name', 'Hibrida');
    }

    public function test_modality_is_created_for_the_authenticated_school(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $other] = $this->createSchool('Escola B');

        Sanctum::actingAs($admin);

        // school_id no payload deve ser ignorado
        $this->postJson('/api/v1/modalities', [
            'name' => 'EAD',
            'school_id' => $other->id,
        ])->assertCreated()
            ->assertJsonPath('school_id', $school->id);
    }
}
