<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesSchoolContext;
use Tests\TestCase;

class StudentAuthorizationTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSchoolContext;

    public function test_admin_can_update_student_of_own_school(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $student = $this->createStudent($school);

        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/students/{$student->id}", ['name' => 'Novo Nome'])
            ->assertOk()
            ->assertJsonPath('name', 'Novo Nome');
    }

    public function test_admin_cannot_update_student_of_another_school(): void
    {
        ['admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $otherSchool] = $this->createSchool('Escola B');
        $student = $this->createStudent($otherSchool);

        Sanctum::actingAs($admin);

        // O global scope por escola esconde o registro de outra escola (404);
        // se ele vazar, a checagem de papel responde 403. Nunca 200.
        $response = $this->putJson("/api/v1/students/{$student->id}", ['name' => 'Invadido']);

        $this->assertContains($response->status(), [403, 404], 'Edição entre escolas deveria ser negada.');
        $this->assertNotSame('Invadido', $student->fresh()->name);
    }

    public function test_guardian_cannot_update_unrelated_student_of_same_school(): void
    {
        ['school' => $school] = $this->createSchool();
        ['user' => $guardianUser] = $this->createGuardianUser($school);
        $otherStudent = $this->createStudent($school);

        Sanctum::actingAs($guardianUser);

        $this->putJson("/api/v1/students/{$otherStudent->id}", ['name' => 'Invadido'])
            ->assertForbidden();

        $this->assertNotSame('Invadido', $otherStudent->fresh()->name);
    }

    public function test_guardian_cannot_delete_unrelated_student_of_same_school(): void
    {
        ['school' => $school] = $this->createSchool();
        ['user' => $guardianUser] = $this->createGuardianUser($school);
        $otherStudent = $this->createStudent($school);

        Sanctum::actingAs($guardianUser);

        $this->deleteJson("/api/v1/students/{$otherStudent->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('students', ['id' => $otherStudent->id]);
    }

    public function test_guardian_can_update_own_dependent(): void
    {
        ['school' => $school] = $this->createSchool();
        ['user' => $guardianUser, 'guardian' => $guardian] = $this->createGuardianUser($school);
        $student = $this->createStudent($school, $guardian);

        Sanctum::actingAs($guardianUser);

        $this->putJson("/api/v1/students/{$student->id}", ['name' => 'Dependente Atualizado'])
            ->assertOk()
            ->assertJsonPath('name', 'Dependente Atualizado');
    }

    public function test_guardian_cannot_view_unrelated_student_of_same_school(): void
    {
        ['school' => $school] = $this->createSchool();
        ['user' => $guardianUser] = $this->createGuardianUser($school);
        $otherStudent = $this->createStudent($school);

        Sanctum::actingAs($guardianUser);

        $this->getJson("/api/v1/students/{$otherStudent->id}")
            ->assertForbidden();
    }
}
