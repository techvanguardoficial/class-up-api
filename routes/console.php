<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Aviso diario de mensalidade em atraso (WhatsApp).
Schedule::command('payments:remind-overdue')
    ->dailyAt((string) config('billing.reminders.daily_at', '09:00'))
    ->timezone(config('app.timezone'))
    ->withoutOverlapping()
    ->onOneServer();

// Rede de seguranca para webhook do Stripe perdido.
Schedule::command('subscriptions:reconcile')
    ->dailyAt('03:30')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping()
    ->onOneServer();
