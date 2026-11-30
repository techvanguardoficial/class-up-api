<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\SchoolInvite;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesSchoolContext;
use Tests\TestCase;

class RegistrationAndInviteTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSchoolContext;

    private function payload(array $override = []): array
    {
        return array_merge([
            'name' => 'Joao',
            'last_name' => 'Silva',
            'email' => 'joao@exemplo.com',
            'phone' => '(11) 98888-7777',
            'password' => 'senha-forte-123',
            'password_confirmation' => 'senha-forte-123',
        ], $override);
    }

    public function test_self_signup_creates_the_school_and_its_admin(): void
    {
        $type = \App\Models\SchoolType::create([
            'name' => 'Centro de Treinamento',
            'description' => 'Centro de treinamento',
        ]);
        Notification::fake();

        // Mesmo payload que a tela de cadastro envia.
        $response = $this->postJson('/api/v1/register', $this->payload([
            'school_name' => 'Curso de Informatica',
            'school_type_id' => $type->id,
        ]))->assertCreated()
            ->assertJsonPath('email_verified', false)
            ->assertJsonPath('requires_email_verification', true);

        $user = User::where('email', 'joao@exemplo.com')->firstOrFail();
        $this->assertSame('admin', $user->role);
        $this->assertNotEmpty($response->json('token'));

        $school = School::findOrFail($user->school_id);
        $this->assertSame('Curso de Informatica', $school->name);
        $this->assertSame('curso-de-informatica', $school->slug);
        $this->assertSame($user->id, $school->owner_id);
        $this->assertNotEmpty($school->invite_code);
        // Admin nao vira responsavel.
        $this->assertDatabaseCount('guardians', 0);

        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_self_signup_works_without_school_type(): void
    {
        Notification::fake();

        $this->postJson('/api/v1/register', $this->payload([
            'school_name' => 'Escola Sem Tipo',
        ]))->assertCreated();

        $this->assertDatabaseHas('schools', ['name' => 'Escola Sem Tipo']);
    }

    public function test_registration_requires_school_name_or_invite_code(): void
    {
        $this->postJson('/api/v1/register', $this->payload())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['school_name', 'invite_code']);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_unknown_school_type_is_rejected(): void
    {
        $this->postJson('/api/v1/register', $this->payload([
            'school_name' => 'Escola X',
            'school_type_id' => 999,
        ]))->assertStatus(422)->assertJsonValidationErrors('school_type_id');
    }

    public function test_newly_registered_admin_must_verify_before_using_the_api(): void
    {
        Notification::fake();

        $token = $this->postJson('/api/v1/register', $this->payload([
            'school_name' => 'Escola Nova Turma',
        ]))->assertCreated()->json('token');

        $this->withToken($token)->getJson('/api/v1/students')
            ->assertStatus(403)
            ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');

        // A liberacao apos confirmar o e-mail esta coberta em
        // test_unverified_user_cannot_reach_resources_until_verifying: aqui
        // o guard ja memorizou o usuario resolvido pelo token.
        $this->assertNull(User::where('email', 'joao@exemplo.com')->firstOrFail()->email_verified_at);
    }

    public function test_verification_gate_can_be_disabled_for_environments_without_mail(): void
    {
        config(['auth.require_email_verification' => false]);
        Notification::fake();

        $token = $this->postJson('/api/v1/register', $this->payload([
            'school_name' => 'Escola Sem Email',
        ]))->assertCreated()
            ->assertJsonPath('requires_email_verification', false)
            ->json('token');

        $this->withToken($token)->getJson('/api/v1/students')->assertOk();
    }

    public function test_school_invite_code_creates_a_guardian_with_phone(): void
    {
        ['school' => $school] = $this->createSchool();
        Notification::fake();

        $response = $this->postJson('/api/v1/register', $this->payload([
            'invite_code' => $school->invite_code,
        ]))->assertCreated()->assertJsonPath('email_verified', false);

        $user = User::where('email', 'joao@exemplo.com')->firstOrFail();
        $this->assertSame('user', $user->role);
        $this->assertSame($school->id, $user->school_id);
        $this->assertNull($user->email_verified_at);
        $this->assertNotEmpty($response->json('token'));

        // Telefone do responsavel deixa de nascer vazio.
        $this->assertDatabaseHas('guardians', [
            'user_id' => $user->id,
            'phone' => '11988887777',
        ]);

        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_admin_invite_creates_an_admin_without_a_new_school(): void
    {
        ['school' => $school] = $this->createSchool();
        Notification::fake();

        $invite = SchoolInvite::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'code' => 'CONVITEADM',
            'role' => 'admin',
            'max_uses' => 1,
        ]);

        $this->postJson('/api/v1/register', $this->payload(['invite_code' => $invite->code]))
            ->assertCreated();

        $user = User::where('email', 'joao@exemplo.com')->firstOrFail();
        $this->assertSame('admin', $user->role);
        $this->assertSame($school->id, $user->school_id);
        $this->assertSame(1, $invite->fresh()->uses);
        $this->assertDatabaseCount('schools', 1);
        // Admin nao vira responsavel.
        $this->assertDatabaseCount('guardians', 0);
    }

    public function test_used_invite_is_rejected(): void
    {
        ['school' => $school] = $this->createSchool();

        SchoolInvite::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'code' => 'JAUSADO12',
            'role' => 'admin',
            'max_uses' => 1,
            'uses' => 1,
        ]);

        $this->postJson('/api/v1/register', $this->payload(['invite_code' => 'JAUSADO12']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('invite_code');
    }

    public function test_expired_invite_is_rejected(): void
    {
        ['school' => $school] = $this->createSchool();

        SchoolInvite::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'code' => 'EXPIRADO12',
            'role' => 'admin',
            'expires_at' => now()->subDay(),
        ]);

        $this->postJson('/api/v1/register', $this->payload(['invite_code' => 'EXPIRADO12']))
            ->assertStatus(422);
    }

    public function test_invite_bound_to_an_email_only_serves_that_email(): void
    {
        ['school' => $school] = $this->createSchool();
        Notification::fake();

        SchoolInvite::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'code' => 'SOPARAELA',
            'role' => 'admin',
            'email' => 'maria@exemplo.com',
        ]);

        // Outro e-mail nao vira admin: cai no codigo da escola, que nao e este
        $this->postJson('/api/v1/register', $this->payload(['invite_code' => 'SOPARAELA']))
            ->assertStatus(422);

        $this->postJson('/api/v1/register', $this->payload([
            'invite_code' => 'SOPARAELA',
            'email' => 'maria@exemplo.com',
        ]))->assertCreated();

        $this->assertSame('admin', User::where('email', 'maria@exemplo.com')->firstOrFail()->role);
    }

    public function test_admin_issues_invites_and_others_cannot(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $guardianUser = User::factory()->create(['role' => 'user', 'school_id' => $school->id]);

        Sanctum::actingAs($admin);
        $code = $this->postJson('/api/v1/invites', ['role' => 'admin', 'max_uses' => 3])
            ->assertCreated()
            ->assertJsonPath('role', 'admin')
            ->json('code');

        $this->assertNotEmpty($code);

        $this->getJson('/api/v1/invites')->assertOk()->assertJsonPath('total', 1);

        Sanctum::actingAs($guardianUser);
        $this->postJson('/api/v1/invites', ['role' => 'admin'])->assertForbidden();
    }

    public function test_invites_of_another_school_are_not_listed_or_deleted(): void
    {
        ['admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $other] = $this->createSchool('Escola B');

        $invite = SchoolInvite::withoutGlobalScopes()->create([
            'school_id' => $other->id,
            'code' => 'DEOUTRA123',
            'role' => 'user',
        ]);

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/invites')->assertOk()->assertJsonPath('total', 0);

        $status = $this->deleteJson("/api/v1/invites/{$invite->id}")->status();
        $this->assertContains($status, [403, 404]);
        $this->assertDatabaseHas('school_invites', ['id' => $invite->id]);
    }

    public function test_unverified_user_cannot_reach_resources_until_verifying(): void
    {
        ['school' => $school] = $this->createSchool();
        $user = User::factory()->create([
            'role' => 'user',
            'school_id' => $school->id,
            'email_verified_at' => null,
        ]);

        Sanctum::actingAs($user);

        // 403 do middleware "verified" (requisicao JSON)
        $this->getJson('/api/v1/students')
            ->assertStatus(403)
            ->assertSee('not verified', false);

        // /me continua acessivel para o app saber o estado
        $this->getJson('/api/v1/me')->assertOk();

        $user->markEmailAsVerified();

        $this->getJson('/api/v1/students')->assertOk();
    }

    public function test_verification_email_can_be_resent(): void
    {
        ['school' => $school] = $this->createSchool();
        Notification::fake();

        $user = User::factory()->create([
            'school_id' => $school->id,
            'email_verified_at' => null,
        ]);

        Sanctum::actingAs($user);

        $this->postJson('/api/v1/email/verification-notification')->assertOk();
        Notification::assertSentTo($user, VerifyEmail::class);

        $user->markEmailAsVerified();
        $this->postJson('/api/v1/email/verification-notification')
            ->assertOk()
            ->assertJsonPath('message', 'E-mail ja confirmado.');
    }

    public function test_school_create_command_bootstraps_school_and_admin(): void
    {
        $this->artisan('school:create', [
            '--name' => 'Escola Nova',
            '--admin-email' => 'diretor@exemplo.com',
            '--admin-name' => 'Ana',
            '--admin-last-name' => 'Souza',
            '--password' => 'senha-forte-123',
        ])->assertSuccessful();

        $admin = User::where('email', 'diretor@exemplo.com')->firstOrFail();
        $this->assertSame('admin', $admin->role);
        $this->assertNotNull($admin->email_verified_at);

        $school = School::findOrFail($admin->school_id);
        $this->assertSame('escola-nova', $school->slug);
        $this->assertSame($admin->id, $school->owner_id);
    }

    public function test_schools_with_the_same_name_get_distinct_slugs(): void
    {
        foreach (['a@exemplo.com', 'b@exemplo.com'] as $email) {
            $this->artisan('school:create', [
                '--name' => 'Colegio Central',
                '--admin-email' => $email,
                '--admin-name' => 'Admin',
                '--admin-last-name' => 'Teste',
                '--password' => 'senha-forte-123',
            ])->assertSuccessful();
        }

        $slugs = School::orderBy('id')->pluck('slug')->all();
        $this->assertSame(['colegio-central', 'colegio-central-2'], $slugs);
    }

    public function test_command_refuses_duplicated_admin_email(): void
    {
        ['admin' => $admin] = $this->createSchool();

        $this->artisan('school:create', [
            '--name' => 'Outra Escola',
            '--admin-email' => $admin->email,
            '--admin-name' => 'Admin',
            '--admin-last-name' => 'Teste',
            '--password' => 'senha-forte-123',
        ])->assertFailed();
    }
}
