<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\StripeWebhookEvent;
use App\Models\Subscription;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeClient;

class StripeWebhookController extends Controller
{
    protected ?StripeClient $stripe = null;

    /**
     * Cliente Stripe resolvido sob demanda (ver SubscriptionController).
     */
    protected function stripe(): StripeClient
    {
        return $this->stripe ??= new StripeClient(config('services.stripe.secret'));
    }

    /**
     * Handle incoming Stripe webhook.
     */
    public function handle(Request $request)
    {
        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');
        $webhookSecret = config('services.stripe.webhook_secret');

        // Sem segredo nao ha como verificar a assinatura: recusar em vez de
        // processar um payload nao autenticado.
        if (! $webhookSecret) {
            return response()->json([
                'error' => 'Webhook is not configured',
                'code' => 'STRIPE_NOT_CONFIGURED',
            ], 503);
        }

        try {
            // Trabalha com o evento devolvido pela verificacao de assinatura,
            // nao com o payload cru.
            $event = \Stripe\Webhook::constructEvent(
                $payload,
                $sigHeader,
                $webhookSecret
            );
        } catch (SignatureVerificationException $e) {
            return response()->json(['error' => 'Invalid signature'], 400);
        } catch (\UnexpectedValueException $e) {
            return response()->json(['error' => 'Invalid payload'], 400);
        }

        // Idempotencia: o Stripe reenvia o mesmo evento em caso de timeout ou
        // de erro. A unique em event_id garante que apenas uma requisicao
        // processe; as repetidas respondem 200 sem reaplicar nada.
        try {
            $record = StripeWebhookEvent::create([
                'event_id' => $event->id,
                'type' => $event->type,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            return response()->json(['success' => true, 'duplicate' => true]);
        }

        try {
            match ($event->type) {
                'checkout.session.completed' => $this->handleCheckoutCompleted($event),
                'customer.subscription.created' => $this->handleSubscriptionCreated($event),
                'customer.subscription.updated' => $this->handleSubscriptionUpdated($event),
                'customer.subscription.deleted' => $this->handleSubscriptionDeleted($event),
                'invoice.payment_succeeded' => $this->handlePaymentSucceeded($event),
                'invoice.payment_failed' => $this->handlePaymentFailed($event),
                default => null,
            };
        } catch (\Throwable $e) {
            // Libera a trava para que o reenvio do Stripe possa tentar de novo.
            $record->delete();

            Log::error('Stripe webhook processing failed', [
                'event_id' => $event->id,
                'type' => $event->type,
                'message' => $e->getMessage(),
            ]);

            throw $e;
        }

        $record->update(['processed_at' => now()]);

        return response()->json(['success' => true]);
    }

    /**
     * Converte o status do Stripe para o enum de subscriptions.status
     * (active, trial, canceled, expired).
     *
     * Antes, a criacao usava um ternario de ramos iguais (sempre "active") e a
     * atualizacao gravava o status cru do Stripe: valores como past_due,
     * trialing ou unpaid nao existem no enum da coluna.
     */
    private function mapStripeStatus(?string $stripeStatus): string
    {
        return match ($stripeStatus) {
            'active' => 'active',
            'trialing' => 'trial',
            'canceled' => 'canceled',
            // past_due, unpaid, incomplete, incomplete_expired e paused:
            // acesso bloqueado ate o pagamento ser regularizado.
            default => 'expired',
        };
    }

    /**
     * Checkout concluido.
     *
     * E o primeiro evento que o Stripe envia depois do pagamento, e o unico
     * que carrega os metadados que ligam a sessao ao usuario e ao plano.
     * Antes era ignorado, e a assinatura so aparecia se
     * customer.subscription.created chegasse com metadata.
     */
    private function handleCheckoutCompleted(Event $event): void
    {
        $session = $event->data->object;
        $metadata = $session->metadata ?? null;

        if (! $metadata || ! isset($metadata->user_id, $metadata->plan_id)) {
            return;
        }

        $user = User::find($metadata->user_id);
        $plan = Plan::find($metadata->plan_id);

        if (! $user || ! $plan) {
            return;
        }

        $stripeSubscriptionId = is_string($session->subscription ?? null)
            ? $session->subscription
            : ($session->subscription->id ?? null);

        Subscription::updateOrCreate(
            [
                'user_id' => $user->id,
                'school_id' => $user->school_id,
            ],
            array_filter([
                'plan_id' => $plan->id,
                'stripe_customer_id' => is_string($session->customer ?? null) ? $session->customer : null,
                'stripe_subscription_id' => $stripeSubscriptionId,
                'status' => 'active',
                'payment_method' => 'stripe',
                'starts_at' => now(),
            ], fn ($value) => $value !== null)
        );
    }

    /**
     * Handle subscription created event.
     */
    private function handleSubscriptionCreated(Event $event): void
    {
        $stripeSubscription = $event->data->object;
        $metadata = $stripeSubscription->metadata ?? null;

        // Get user and plan from metadata
        if (!$metadata || !isset($metadata->user_id, $metadata->plan_id)) {
            return;
        }

        $user = User::find($metadata->user_id);
        $plan = Plan::find($metadata->plan_id);

        if (!$user || !$plan) {
            return;
        }

        // Extract price ID from subscription items
        $priceId = $stripeSubscription->items->data[0]->price->id ?? null;

        // Create or update subscription
        Subscription::updateOrCreate(
            [
                'user_id' => $user->id,
                'school_id' => $user->school_id,
            ],
            [
                'plan_id' => $plan->id,
                'stripe_customer_id' => $stripeSubscription->customer,
                'stripe_subscription_id' => $stripeSubscription->id,
                'stripe_price_id' => $priceId,
                'status' => $this->mapStripeStatus($stripeSubscription->status ?? null),
                'payment_method' => 'stripe',
                'starts_at' => now(),
                'ends_at' => ($stripeSubscription->current_period_end ?? null)
                    ? Carbon::createFromTimestamp($stripeSubscription->current_period_end)
                    : null,
                'trial_ends_at' => ($stripeSubscription->trial_end ?? null)
                    ? Carbon::createFromTimestamp($stripeSubscription->trial_end)
                    : null,
            ]
        );
    }

    /**
     * Handle subscription updated event.
     */
    private function handleSubscriptionUpdated(Event $event): void
    {
        $stripeSubscription = $event->data->object;

        $subscription = Subscription::where(
            'stripe_subscription_id',
            $stripeSubscription->id
        )->first();

        if (!$subscription) {
            return;
        }

        // Update subscription details
        $subscription->update([
            'status' => $this->mapStripeStatus($stripeSubscription->status ?? null),
            'ends_at' => ($stripeSubscription->current_period_end ?? null)
                ? Carbon::createFromTimestamp($stripeSubscription->current_period_end)
                : $subscription->ends_at,
            'trial_ends_at' => ($stripeSubscription->trial_end ?? null)
                ? Carbon::createFromTimestamp($stripeSubscription->trial_end)
                : $subscription->trial_ends_at,
            'cancel_at_period_end' => $stripeSubscription->cancel_at_period_end ?? false,
        ]);
    }

    /**
     * Handle subscription deleted event.
     */
    private function handleSubscriptionDeleted(Event $event): void
    {
        $stripeSubscription = $event->data->object;

        $subscription = Subscription::where(
            'stripe_subscription_id',
            $stripeSubscription->id
        )->first();

        if (!$subscription) {
            return;
        }

        $subscription->update([
            'status' => 'canceled',
            'ends_at' => now(),
        ]);
    }

    /**
     * Handle payment succeeded event.
     */
    private function handlePaymentSucceeded(Event $event): void
    {
        $invoice = $event->data->object;

        if (!$invoice->subscription) {
            return;
        }

        $subscription = Subscription::where(
            'stripe_subscription_id',
            $invoice->subscription
        )->first();

        if (!$subscription) {
            return;
        }

        // Payment succeeded - mark as active
        $subscription->update([
            'status' => 'active',
            'payment_method' => 'stripe',
        ]);
    }

    /**
     * Handle payment failed event.
     */
    private function handlePaymentFailed(Event $event): void
    {
        $invoice = $event->data->object;

        if (!$invoice->subscription) {
            return;
        }

        $subscription = Subscription::where(
            'stripe_subscription_id',
            $invoice->subscription
        )->first();

        if (!$subscription) {
            return;
        }

        // Pagamento falhou: bloqueia o acesso ate ser regularizado.
        // ("past_due" nao existe no enum da coluna status.)
        $subscription->update([
            'status' => 'expired',
        ]);
    }
}
