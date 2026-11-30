<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesSchoolContext;
use Tests\TestCase;

/**
 * Garante que a API continua utilizavel sem credenciais do Stripe, e que os
 * endpoints que dependem dele falham de forma explicita em vez de 500.
 */
class StripeConfigurationTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSchoolContext;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => null, 'services.stripe.webhook_secret' => null]);
    }

    public function test_subscription_status_works_without_stripe_credentials(): void
    {
        ['admin' => $admin] = $this->createSchool();

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/subscription/status')
            ->assertOk()
            ->assertJsonPath('status', 'active');
    }

    public function test_checkout_returns_service_unavailable_without_stripe_secret(): void
    {
        ['admin' => $admin] = $this->createSchool();
        $plan = \App\Models\Plan::first();
        $plan->update(['stripe_price_id' => 'price_test_123']);

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/subscription/checkout', ['plan_id' => $plan->id])
            ->assertStatus(503)
            ->assertJsonPath('code', 'STRIPE_NOT_CONFIGURED');
    }

    public function test_publishable_key_in_the_secret_slot_is_refused(): void
    {
        // Engano comum: STRIPE_KEY e STRIPE_SECRET trocadas no ambiente.
        config(['services.stripe.secret' => 'pk_test_123']);

        ['admin' => $admin] = $this->createSchool();
        $plan = \App\Models\Plan::first();
        $plan->update(['stripe_price_id' => 'price_test_123']);

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/subscription/checkout', ['plan_id' => $plan->id])
            ->assertStatus(503)
            ->assertJsonPath('code', 'STRIPE_INVALID_SECRET');
    }

    public function test_webhook_is_refused_without_webhook_secret(): void
    {
        $this->postJson('/api/v1/webhooks/stripe', ['type' => 'invoice.payment_succeeded'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'STRIPE_NOT_CONFIGURED');
    }

    public function test_webhook_rejects_invalid_signature(): void
    {
        config(['services.stripe.webhook_secret' => 'whsec_test']);

        $this->postJson(
            '/api/v1/webhooks/stripe',
            ['type' => 'invoice.payment_succeeded'],
            ['Stripe-Signature' => 't=1,v1=invalida']
        )->assertStatus(400);
    }

    public function test_checkout_canceled_redirects_to_configured_frontend(): void
    {
        config(['app.frontend_url' => 'https://app.exemplo.com']);

        $this->get('/api/v1/subscription/checkout-canceled')
            ->assertRedirect('https://app.exemplo.com/subscription/canceled');
    }

    public function test_password_reset_link_redirects_to_configured_frontend(): void
    {
        config(['app.frontend_url' => 'https://app.exemplo.com']);

        $this->get('/api/v1/reset-password/token-123?email=aluno@exemplo.com')
            ->assertRedirect('https://app.exemplo.com/?token=token-123&email=aluno@exemplo.com');
    }
}
