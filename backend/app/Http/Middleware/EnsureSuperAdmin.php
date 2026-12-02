<?php

namespace App\Http\Middleware;

use App\Services\AuditService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSuperAdmin
{
    /**
     * Vérifie que l'utilisateur est soit Super Admin Principal, soit Super Admin Technique.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'code' => 'UNAUTHENTICATED',
                    'message' => 'Utilisateur non authentifié.',
                    'redirect_to' => '/super-admin/login',
                ], 401);
            }

            return redirect('/super-admin/login');
        }

        // Relecture fraîche des rôles depuis la base de données
        $user->refreshRoleState();

        if (! $user->isSuperAdmin()) {
            AuditService::securityAlert('ACCES_REFUSE_SUPER_ADMIN', "Tentative d'accès non autorisée à une route Super Admin par l'utilisateur ID {$user->id} ({$user->email})", [
                'route' => $request->path(),
                'method' => $request->method(),
                'ip' => $request->ip(),
            ]);

            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'code' => 'SUPER_ADMIN_ONLY',
                    'message' => 'Accès refusé. Cette action est strictement réservée aux Super Administrateurs (Principal ou Technique).',
                    'redirect_to' => $user->resolveDashboardPath(),
                ], 403);
            }

            abort(403, 'Accès refusé. Espace réservé au Super Administrateur.');
        }

        return $next($request);
    }
}

