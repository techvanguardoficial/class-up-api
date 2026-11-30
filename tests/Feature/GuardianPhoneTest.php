<?php

namespace Tests\Feature;

use App\Models\Guardian;
use App\Models\School;
use App\Models\User;
use App\Models\WhatsAppInstance;
use App\Services\WahaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesSchoolContext;
use Tests\TestCase;

class GuardianPhoneTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSchoolContext;

    private const WAHA_URL = 'http://waha.test';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.waha.url' => self::WAHA_URL,
            'services.waha.key' => 'chave-de-teste',
        ]);
    }

    private function guardianFor(School $school, ?string $phone = null, ?User $user = null): Guardian
    {
        $user = $user ?? User::factory()->create(['role' => 'user', 'school_id' => $school->id]);

        return Guardian::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'user_id' => $user->id,
            'name' => 'Maria Responsavel',
            'phone' => $phone,
        ]);
    }

    private function connectedSession(School $school): WhatsAppInstance
    {
        return WhatsAppInstance::withoutGlobalScopes()->create([
            'school_id' => $school->id,
            'session_name' => 'school-' . $school->id . '-principal',
            'status' => WahaService::STATUS_WORKING,
        ]);
    }

    public function test_admin_registers_the_guardian_phone(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $guardian = $this->guardianFor($school);

        Http::fake();

        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/guardians/{$guardian->id}/phone", ['phone' => '(11) 98888-7777'])
            ->assertOk()
            ->assertJsonPath('guardian.phone', '11988887777')
            ->assertJsonPath('whatsapp.checked', false);

        // Guardado apenas com digitos, do jeito que o envio usa.
        $this->assertSame('11988887777', $guardian->fresh()->phone);
    }

    public function test_guardian_registers_their_own_phone(): void
    {
        ['school' => $school] = $this->createSchool();
        $user = User::factory()->create(['role' => 'user', 'school_id' => $school->id]);
        $guardian = $this->guardianFor($school, null, $user);

        Http::fake();

        Sanctum::actingAs($user);

        $this->putJson('/api/v1/guardians/me/phone', ['phone' => '5511988887777'])
            ->assertOk()
            ->assertJsonPath('guardian.id', $guardian->id);

        $this->assertSame('5511988887777', $guardian->fresh()->phone);
    }

    public function test_me_phone_returns_not_found_when_user_is_not_a_guardian(): void
    {
        ['admin' => $admin] = $this->createSchool();

        Http::fake();

        Sanctum::actingAs($admin);

        $this->putJson('/api/v1/guardians/me/phone', ['phone' => '5511988887777'])
            ->assertNotFound()
            ->assertJsonPath('code', 'GUARDIAN_NOT_FOUND');
    }

    public function test_phone_is_checked_on_whatsapp_when_a_session_is_connected(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $this->connectedSession($school);
        $guardian = $this->guardianFor($school);

        Http::fake([
            self::WAHA_URL . '/api/contacts/check-exists*' => Http::response([
                'numberExists' => true,
                'chatId' => '5511988887777@c.us',
            ]),
        ]);

        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/guardians/{$guardian->id}/phone", ['phone' => '5511988887777'])
            ->assertOk()
            ->assertJsonPath('whatsapp.checked', true)
            ->assertJsonPath('whatsapp.exists', true)
            ->assertJsonPath('whatsapp.chat_id', '5511988887777@c.us');
    }

    public function test_phone_is_saved_even_when_the_number_has_no_whatsapp(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $this->connectedSession($school);
        $guardian = $this->guardianFor($school);

        Http::fake([
            self::WAHA_URL . '/api/contacts/check-exists*' => Http::response(['numberExists' => false]),
        ]);

        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/guardians/{$guardian->id}/phone", ['phone' => '5511900000000'])
            ->assertOk()
            ->assertJsonPath('whatsapp.exists', false);

        $this->assertSame('5511900000000', $guardian->fresh()->phone);
    }

    public function test_phone_is_saved_even_when_waha_is_down(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $this->connectedSession($school);
        $guardian = $this->guardianFor($school);

        Http::fake([
            self::WAHA_URL . '/api/contacts/check-exists*' => Http::response(['message' => 'boom'], 500),
        ]);

        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/guardians/{$guardian->id}/phone", ['phone' => '5511988887777'])
            ->assertOk()
            ->assertJsonPath('whatsapp.checked', false);

        $this->assertSame('5511988887777', $guardian->fresh()->phone);
    }

    public function test_short_phone_is_rejected(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $guardian = $this->guardianFor($school);

        Http::fake();

        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/guardians/{$guardian->id}/phone", ['phone' => '98887777'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');

        $this->assertNull($guardian->fresh()->phone);
    }

    public function test_phone_is_required(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        $guardian = $this->guardianFor($school);

        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/guardians/{$guardian->id}/phone", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');
    }

    public function test_guardian_cannot_change_another_guardians_phone(): void
    {
        ['school' => $school] = $this->createSchool();
        $mine = $this->guardianFor($school);
        $other = $this->guardianFor($school);

        Http::fake();

        Sanctum::actingAs(User::find($mine->user_id));

        $this->putJson("/api/v1/guardians/{$other->id}/phone", ['phone' => '5511988887777'])
            ->assertForbidden();

        $this->assertNull($other->fresh()->phone);
    }

    public function test_guardian_of_another_school_is_not_reachable(): void
    {
        ['admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $other] = $this->createSchool('Escola B');
        $guardian = $this->guardianFor($other);

        Http::fake();

        Sanctum::actingAs($admin);

        $status = $this->putJson("/api/v1/guardians/{$guardian->id}/phone", ['phone' => '5511988887777'])->status();

        $this->assertContains($status, [403, 404]);
        $this->assertNull($guardian->fresh()->phone);
    }

    public function test_missing_phone_list_only_shows_guardians_without_phone(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $other] = $this->createSchool('Escola B');

        $semTelefone = $this->guardianFor($school, null);
        $this->guardianFor($school, '5511988887777');
        $this->guardianFor($other, null);

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/v1/guardians/missing-phone')->assertOk();

        $this->assertSame(1, $response->json('total'));
        $this->assertSame($semTelefone->id, $response->json('data.0.id'));
    }

    public function test_guardian_cannot_be_created_for_a_user_of_another_school(): void
    {
        ['admin' => $admin] = $this->createSchool('Escola A');
        ['school' => $other] = $this->createSchool('Escola B');
        $outsider = User::factory()->create(['role' => 'user', 'school_id' => $other->id]);

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/guardians', [
            'user_id' => $outsider->id,
            'name' => 'Responsavel de outra escola',
            'phone' => '5511988887777',
        ])->assertStatus(422)->assertJsonValidationErrors('user_id');
    }

    public function test_non_admin_cannot_create_guardians(): void
    {
        ['school' => $school] = $this->createSchool();
        $guardian = $this->guardianFor($school);

        Sanctum::actingAs(User::find($guardian->user_id));

        $this->postJson('/api/v1/guardians', [
            'user_id' => $guardian->user_id,
            'name' => 'Outro responsavel',
        ])->assertForbidden();
    }
}
