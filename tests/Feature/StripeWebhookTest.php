<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesSchoolContext;
use Tests\TestCase;

class StripeWebhookTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSchoolContext;

    private const SECRET = 'whsec_teste';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.webhook_secret' => self::SECRET]);
    }

    /**
     * Envia um evento assinado como o Stripe faria.
     */
    private function sendEvent(array $event): TestResponse
    {
        $payload = json_encode($event);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $payload, self::SECRET);

        return $this->call(
            'POST',
            '/api/v1/webhooks/stripe',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
            ],
            $payload
        );
    }

    private function subscriptionEvent(string $eventId, string $type, array $object): array
    {
        return [
            'id' => $eventId,
            'object' => 'event',
            'type' => $type,
            'data' => [
                'object' => array_merge([
                    'id' => 'sub_teste',
                    'object' => 'subscription',
                    'customer' => 'cus_teste',
                ], $object),
            ],
        ];
    }

    private function localSubscription(string $status = 'active'): Subscription
    {
        ['school' => $school] = $this->createSchool();

        $subscription = Subscription::withoutGlobalScopes()->where('school_id', $school->id)->firstOrFail();
        $subscription->update([
            'stripe_subscription_id' => 'sub_teste',
            'status' => $status,
        ]);

        return $subscription;
    }

    public function test_past_due_subscription_is_not_stored_as_active(): void
    {
        $subscription = $this->localSubscription('active');

        $this->sendEvent($this->subscriptionEvent('evt_1', 'customer.subscription.updated', [
            'status' => 'past_due',
            'current_period_end' => now()->addMonth()->timestamp,
        ]))->assertOk();

        $this->assertSame('expired', $subscription->fresh()->status);
    }

    public function test_trialing_subscription_becomes_trial(): void
    {
        $subscription = $this->localSubscription('active');
        $trialEnd = now()->addDays(10)->startOfSecond();

        $this->sendEvent($this->subscriptionEvent('evt_2', 'customer.subscription.updated', [
            'status' => 'trialing',
            'trial_end' => $trialEnd->timestamp,
            'current_period_end' => $trialEnd->timestamp,
        ]))->assertOk();

        $fresh = $subscription->fresh();
        $this->assertSame('trial', $fresh->status);
        $this->assertSame($trialEnd->timestamp, $fresh->trial_ends_at->timestamp);
        $this->assertTrue($fresh->isTrial());
    }

    public function test_canceled_subscription_becomes_canceled(): void
    {
        $subscription = $this->localSubscription('active');

        $this->sendEvent($this->subscriptionEvent('evt_3', 'customer.subscription.updated', [
            'status' => 'canceled',
        ]))->assertOk();

        $this->assertSame('canceled', $subscription->fresh()->status);
    }

    public function test_incomplete_subscription_created_is_not_activated(): void
    {
        ['school' => $school, 'admin' => $admin] = $this->createSchool();
        Subscription::withoutGlobalScopes()->where('school_id', $school->id)->delete();
        $plan = \App\Models\Plan::firstOrFail();

        $this->sendEvent($this->subscriptionEvent('evt_4', 'customer.subscription.created', [
            'status' => 'incomplete',
            'current_period_end' => now()->addMonth()->timestamp,
            'metadata' => ['user_id' => $admin->id, 'plan_id' => $plan->id],
            'items' => ['data' => [['price' => ['id' => 'price_teste']]]],
        ]))->assertOk();

        $created = Subscription::withoutGlobalScopes()->where('user_id', $admin->id)->firstOrFail();
        $this->assertSame('expired', $created->status);
        $this->assertSame('price_teste', $created->stripe_price_id);
    }

    public function test_payment_failed_blocks_access(): void
    {
        $subscription = $this->localSubscription('active');

        $this->sendEvent([
            'id' => 'evt_5',
            'object' => 'event',
            'type' => 'invoice.payment_failed',
            'data' => ['object' => [
                'id' => 'in_teste',
                'object' => 'invoice',
                'subscription' => 'sub_teste',
            ]],
        ])->assertOk();

        $fresh = $subscription->fresh();
        $this->assertSame('expired', $fresh->status);
        $this->assertFalse($fresh->isActive());
    }

    public function test_repeated_event_is_processed_only_once(): void
    {
        $subscription = $this->localSubscription('active');

        $event = $this->subscriptionEvent('evt_duplicado', 'customer.subscription.updated', [
            'status' => 'canceled',
        ]);

        $this->sendEvent($event)->assertOk()->assertJsonMissing(['duplicate' => true]);
        $this->assertSame('canceled', $subscription->fresh()->status);

        // Alteracao manual para detectar reprocessamento (refresh primeiro,
        // senao o dirty check do Eloquent nao emite o update).
        $subscription->refresh()->update(['status' => 'active']);

        $this->sendEvent($event)->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertDatabaseCount('stripe_webhook_events', 1);
    }

    public function test_processed_events_are_recorded(): void
    {
        $this->localSubscription('active');

        $this->sendEvent($this->subscriptionEvent('evt_6', 'customer.subscription.deleted', []))
            ->assertOk();

        $this->assertDatabaseHas('stripe_webhook_events', [
            'event_id' => 'evt_6',
            'type' => 'customer.subscription.deleted',
        ]);

        $record = \App\Models\StripeWebhookEvent::where('event_id', 'evt_6')->firstOrFail();
        $this->assertNotNull($record->processed_at);
    }

    public function test_event_with_invalid_signature_is_not_recorded(): void
    {
        $payload = json_encode($this->subscriptionEvent('evt_7', 'customer.subscription.updated', [
            'status' => 'canceled',
        ]));

        $this->call(
            'POST',
            '/api/v1/webhooks/stripe',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => 't=' . time() . ',v1=assinatura-invalida',
            ],
            $payload
        )->assertStatus(400);

        $this->assertDatabaseMissing('stripe_webhook_events', ['event_id' => 'evt_7']);
    }
}
