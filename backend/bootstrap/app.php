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

        $exceptions->render(function (\Illuminate\Database\QueryException|\PDOException $e, Request $request) {
            if (! ($request->is('api/*') || $request->expectsJson())) {
                return null;
            }

            \Illuminate\Support\Facades\Log::error('[API_DB_ERROR] ' . $e->getMessage(), [
                'exception' => $e::class,
                'code' => $e->getCode(),
                'method' => $request->method(),
                'path' => $request->path(),
            ]);

            $raw = strtolower((string) $e->getMessage());
            $sqlState = (string) $e->getCode();
            $isConnectionFailure = in_array($sqlState, ['2002', '2006', '1045', '08001', '08006'], true)
                || str_contains($raw, 'connection refused')
                || str_contains($raw, 'no such file or directory')
                || str_contains($raw, 'server has gone away')
                || str_contains($raw, 'access denied for user')
                || str_contains($raw, 'unknown database')
                || str_contains($raw, 'could not find driver');

            return response()->json([
                'success' => false,
                'code' => $isConnectionFailure ? 'SERVICE_UNAVAILABLE' : 'INTERNAL_SERVER_ERROR',
                'message' => $isConnectionFailure
                    ? 'Le service est momentanément indisponible. Veuillez réessayer dans quelques instants.'
                    : 'Une erreur interne est survenue. Veuillez réessayer dans quelques instants.',
            ], $isConnectionFailure ? 503 : 500);
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e, Request $request) {
            if (! ($request->is('api/*') || $request->expectsJson())) {
                return null;
            }

            if ($e->getPrevious() instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                return response()->json([
                    'success' => false,
                    'code' => 'NOT_FOUND',
                    'message' => 'Ressource introuvable.',
                ], 404);
            }

            return null;
        });

        $exceptions->render(function (\Throwable $e, Request $request) {
            if (! ($request->is('api/*') || $request->expectsJson())) {
                return null;
            }

            if (
                $e instanceof \Illuminate\Validation\ValidationException
                || $e instanceof \Illuminate\Auth\AuthenticationException
                || $e instanceof \Illuminate\Auth\Access\AuthorizationException
                || $e instanceof \Illuminate\Session\TokenMismatchException
                || $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
            ) {
                return null;
            }

            \Illuminate\Support\Facades\Log::error('[API_UNHANDLED_ERROR] ' . $e->getMessage(), [
                'exception' => $e::class,
                'method' => $request->method(),
                'path' => $request->path(),
            ]);

            return response()->json([
                'success' => false,
                'code' => 'INTERNAL_SERVER_ERROR',
                'message' => 'Une erreur interne est survenue. Veuillez réessayer dans quelques instants.',
            ], 500);
        });
    })->create();
