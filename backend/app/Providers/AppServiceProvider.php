<?php

namespace App\Providers;

use App\Events\PhysicalVisitRequestedForSupervision;
use App\Events\PropertySubmittedForSupervision;
use App\Events\SearchRequestSubmittedForSupervision;
use App\Http\Controllers\Api\InscriptionController;
use App\Listeners\NotifySuperAdminsOfPlatformActivity;
use App\Logging\FinancialLogScrubber;
use App\Models\Proprietes;
use App\Policies\ProprietePolicy;
use App\Services\AuditService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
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
        Gate::policy(Proprietes::class, ProprietePolicy::class);

        // Notifications automatiques de supervision globale vers les Super Administrateurs
        Event::listen(PropertySubmittedForSupervision::class, [NotifySuperAdminsOfPlatformActivity::class, 'handlePublication']);
        Event::listen(PhysicalVisitRequestedForSupervision::class, [NotifySuperAdminsOfPlatformActivity::class, 'handleVisit']);
        Event::listen(SearchRequestSubmittedForSupervision::class, [NotifySuperAdminsOfPlatformActivity::class, 'handleSearchRequest']);

        // Filet anti-flood HTTP pour la connexion des utilisateurs classiques (/api/login, /api/authentification)
        // Le blocage strict des échecs (5 échecs max, remis à zéro après succès) est géré dans InscriptionController.
        RateLimiter::for('auth-login', function (Request $request) {
            $identifier = InscriptionController::normalizeLoginIdentifier(
                $request->input('telephone') ?? $request->input('phone')
            );
            $key = 'http-login:' . $identifier . '|' . $request->ip();
            $maxPerMinute = (int) config('emobilier.auth_rate_limit.regular_http_per_minute', 30);

            return Limit::perMinute($maxPerMinute)->by($key)->response(function () {
                return response()->json([
                    'success' => false,
                    'code' => 'TOO_MANY_ATTEMPTS',
                    'message' => 'Trop de requêtes de connexion. Veuillez patienter une minute avant de réessayer.',
                ], 429);
            });
        });

        // Filet anti-flood HTTP renforcé pour le portail Super Administrateur (/api/super-admin/login)
        RateLimiter::for('super-admin-login', function (Request $request) {
            $identifier = InscriptionController::normalizeLoginIdentifier(
                $request->input('telephone') ?? $request->input('phone')
            );
            $key = 'http-super-admin-login:' . $identifier . '|' . $request->ip();
            $maxPerMinute = (int) config('emobilier.auth_rate_limit.super_admin_http_per_minute', 20);

            return Limit::perMinute($maxPerMinute)->by($key)->response(function () use ($request, $identifier) {
                AuditService::securityAlert(
                    'SUPER_ADMIN_LOGIN_RATE_LIMITED',
                    "Flood HTTP excessif sur le portail Super Admin pour '{$identifier}' depuis {$request->ip()}",
                    ['ip' => $request->ip(), 'identifier' => $identifier]
                );

                return response()->json([
                    'success' => false,
                    'code' => 'TOO_MANY_ATTEMPTS',
                    'message' => 'Trop de tentatives de connexion sur le portail Super Administrateur. Accès temporairement verrouillé.',
                ], 429);
            });
        });

        // Rate Limiting pour la vérification / renvoi des codes OTP 2FA
        RateLimiter::for('auth-otp', function (Request $request) {
            $token = trim((string) $request->input('two_factor_token', ''));
            $key = 'otp:' . $token . '|' . $request->ip();
            $maxPerMinute = (int) config('emobilier.auth_rate_limit.otp_http_per_minute', 15);

            return Limit::perMinute($maxPerMinute)->by($key)->response(function () {
                return response()->json([
                    'success' => false,
                    'code' => 'TOO_MANY_ATTEMPTS',
                    'message' => 'Trop de tentatives de validation OTP. Veuillez patienter avant de réessayer.',
                ], 429);
            });
        });

        // Caviardage automatique des logs (Log Scrubber)
        try {
            $logger = Log::getLogger();
            if ($logger instanceof \Monolog\Logger) {
                $logger->pushProcessor(new FinancialLogScrubber());
            }
        } catch (\Throwable $e) {
            // Ignorer si logger non initialisé en CLI
        }
    }
}
