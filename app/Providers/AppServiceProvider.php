<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
    }

    /**
     * Limites de requisicao da API.
     *
     * "api" cobre todo o grupo de rotas (por usuario autenticado, ou por IP
     * quando anonimo). "auth" e bem mais estreito e protege login, registro
     * e recuperacao de senha de forca bruta.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute((int) config('app.rate_limits.api'))
                ->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('auth', function (Request $request) {
            // Chaveado por e-mail + IP: uma tentativa contra um e-mail nao
            // bloqueia os outros usuarios atras do mesmo IP.
            $email = (string) $request->input('email');

            return [
                Limit::perMinute((int) config('app.rate_limits.auth'))
                    ->by(strtolower($email) . '|' . $request->ip()),
                Limit::perMinute((int) config('app.rate_limits.auth_per_ip'))
                    ->by($request->ip()),
            ];
        });
    }
}
