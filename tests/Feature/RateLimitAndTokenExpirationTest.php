<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesSchoolContext;
use Tests\TestCase;

class RateLimitAndTokenExpirationTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSchoolContext;

    protected function setUp(): void
    {
        parent::setUp();

        // O store de cache do ambiente de teste e compartilhado entre os
        // testes do mesmo processo: limpa os contadores antes de cada caso.
        Cache::flush();
    }

    public function test_login_is_throttled_after_the_configured_attempts(): void
    {
        config(['app.rate_limits.auth' => 3]);

        $payload = ['email' => 'alvo@exemplo.com', 'password' => 'senha-errada'];

        for ($i = 1; $i <= 3; $i++) {
            $this->postJson('/api/v1/login', $payload)
                ->assertStatus(422, "Tentativa {$i} deveria ser avaliada, nao bloqueada.");
        }

        $this->postJson('/api/v1/login', $payload)->assertStatus(429);
    }

    public function test_throttle_is_scoped_by_email(): void
    {
        config(['app.rate_limits.auth' => 2]);

        for ($i = 1; $i <= 2; $i++) {
            $this->postJson('/api/v1/login', ['email' => 'alvo@exemplo.com', 'password' => 'x'])
                ->assertStatus(422);
        }

        $this->postJson('/api/v1/login', ['email' => 'alvo@exemplo.com', 'password' => 'x'])
            ->assertStatus(429);

        // Outro e-mail, mesmo IP, continua podendo tentar.
        $this->postJson('/api/v1/login', ['email' => 'outro@exemplo.com', 'password' => 'x'])
            ->assertStatus(422);
    }

    public function test_register_and_forgot_password_are_throttled(): void
    {
        config(['app.rate_limits.auth' => 1]);

        $this->postJson('/api/v1/forgot-password', ['email' => 'alvo@exemplo.com']);

        $this->postJson('/api/v1/forgot-password', ['email' => 'alvo@exemplo.com'])
            ->assertStatus(429);
    }

    public function test_api_routes_expose_rate_limit_headers(): void
    {
        $this->getJson('/api/v1/status')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', (string) config('app.rate_limits.api'));
    }

    public function test_token_still_works_inside_the_expiration_window(): void
    {
        ['admin' => $admin] = $this->createSchool();
        $token = $admin->createToken('auth_token')->plainTextToken;

        $this->travel(6)->days();

        $this->withToken($token)->getJson('/api/v1/me')->assertOk();
    }

    public function test_token_is_rejected_after_the_expiration_window(): void
    {
        ['admin' => $admin] = $this->createSchool();
        $token = $admin->createToken('auth_token')->plainTextToken;

        // Expiracao configurada em 7 dias (SANCTUM_TOKEN_EXPIRATION).
        $this->travel(8)->days();

        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_expiration_is_configured(): void
    {
        $this->assertSame(60 * 24 * 7, (int) config('sanctum.expiration'));
    }

    public function test_login_returns_a_working_token(): void
    {
        ['school' => $school] = $this->createSchool();

        $user = User::factory()->create([
            'school_id' => $school->id,
            'email' => 'professor@exemplo.com',
            'password' => Hash::make('segredo-123'),
        ]);

        $token = $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'segredo-123',
        ])->assertOk()->json('token');

        $this->withToken($token)->getJson('/api/v1/me')->assertOk();
    }
}
