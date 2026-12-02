<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(function (Request $request) {
            if ($request->is('super-admin*') || $request->is('api/super-admin*')) {
                return '/super-admin/login';
            }

            return '/login';
        });

        $middleware->alias([
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
            'active' => \App\Http\Middleware\EnsureActiveAccount::class,
            'charte.signed' => \App\Http\Middleware\EnsureCharteSigned::class,
            'super_admin' => \App\Http\Middleware\EnsureSuperAdmin::class,
            'super_admin_principal' => \App\Http\Middleware\EnsureSuperAdminPrincipal::class,
            'regular_user' => \App\Http\Middleware\EnsureRegularUser::class,
            'financial_owner' => \App\Http\Middleware\EnsureFinancialOwner::class,
            'payments.enabled' => \App\Http\Middleware\EnsurePaymentsEnabled::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (\Illuminate\Http\Exceptions\PostTooLargeException $e, Request $request) {
            $postMax = (string) ini_get('post_max_size') ?: '8M';

            return response()->json([
                'success' => false,
                'code' => 'POST_TOO_LARGE',
                'message' => "La taille totale des fichiers envoyés dépasse la limite autorisée par le serveur ({$postMax}). Réduisez la taille ou le nombre de fichiers.",
            ], 413);
        });

        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $e, Request $request) {
            $redirectTo = ($request->is('super-admin*') || $request->is('api/super-admin*'))
                ? '/super-admin/login'
                : '/login';

            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'code' => 'UNAUTHENTICATED',
                    'message' => 'Authentification requise pour accéder à cette ressource.',
                    'redirect_to' => $redirectTo,
                ], 401);
            }

            return redirect()->guest($redirectTo);
        });

        $exceptions->render(function (\Spatie\Permission\Exceptions\UnauthorizedException $e, Request $request) {
            $roles = $e->getRequiredRoles();
            if ($roles === ['Admin']) {
                $message = 'Accès refusé. Cette section est strictement réservée aux administrateurs.';
            } elseif (in_array('Client', $roles) && ! in_array('Agent mobilier', $roles)) {
                $message = 'Accès refusé. Seuls les clients sont autorisés à publier des demandes de recherche de biens.';
            } else {
                $message = 'Accès refusé. Vous ne disposez pas du rôle requis pour accéder à cette ressource.';
            }

            return response()->json([
                'success' => false,
                'message' => $message,
            ], 403);
        });
    })->create();
