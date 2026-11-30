<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;

/**
 * Reconcilia as assinaturas locais com o Stripe.
 *
 * Rede de seguranca para webhook perdido: o Stripe desiste depois de alguns
 * dias de tentativa, e sem isso a assinatura ficaria eternamente com o
 * status errado no banco.
 */
class ReconcileStripeSubscriptions extends Command
{
    protected $signature = 'subscriptions:reconcile
                            {--id= : Reconcilia apenas uma assinatura local}
                            {--dry-run : Apenas mostra as diferencas}';

    protected $description = 'Compara as assinaturas locais com o Stripe e corrige divergencias';

    /** Mapa dos status do Stripe para o enum local. */
    private const STATUS_MAP = [
        'active' => 'active',
        'trialing' => 'trial',
        'canceled' => 'canceled',
    ];

    public function handle(): int
    {
        $secret = config('services.stripe.secret');

        if (! $secret) {
            $this->warn('STRIPE_SECRET nao configurado: nada a reconciliar.');

            return self::SUCCESS;
        }

        $stripe = new StripeClient($secret);

        $query = Subscription::withoutGlobalScopes()->whereNotNull('stripe_subscription_id');

        if ($id = $this->option('id')) {
            $query->whereKey($id);
        }

        $subscriptions = $query->get();

        if ($subscriptions->isEmpty()) {
            $this->info('Nenhuma assinatura com ID do Stripe.');

            return self::SUCCESS;
        }

        $diverged = 0;

        foreach ($subscriptions as $subscription) {
            try {
                $remote = $stripe->subscriptions->retrieve($subscription->stripe_subscription_id);
            } catch (ApiErrorException $e) {
                $this->error("#{$subscription->id}: falha ao consultar o Stripe - {$e->getMessage()}");

                continue;
            }

            $expected = self::STATUS_MAP[$remote->status] ?? 'expired';
            $endsAt = isset($remote->current_period_end)
                ? Carbon::createFromTimestamp($remote->current_period_end)
                : null;

            $changes = [];

            if ($subscription->status !== $expected) {
                $changes['status'] = $expected;
            }

            if ($endsAt && (! $subscription->ends_at || ! $subscription->ends_at->equalTo($endsAt))) {
                $changes['ends_at'] = $endsAt;
            }

            $cancelAtPeriodEnd = (bool) ($remote->cancel_at_period_end ?? false);

            if ((bool) $subscription->cancel_at_period_end !== $cancelAtPeriodEnd) {
                $changes['cancel_at_period_end'] = $cancelAtPeriodEnd;
            }

            if ($changes === []) {
                continue;
            }

            $diverged++;
            $this->line(sprintf(
                '  #%d %s: %s -> %s%s',
                $subscription->id,
                $subscription->stripe_subscription_id,
                $subscription->status,
                $changes['status'] ?? $subscription->status,
                $this->option('dry-run') ? ' [dry-run]' : ''
            ));

            if (! $this->option('dry-run')) {
                $subscription->update($changes);
            }
        }

        $this->info("Assinaturas verificadas: {$subscriptions->count()}; divergentes: {$diverged}.");

        return self::SUCCESS;
    }
}
