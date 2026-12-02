<?php

namespace App\Http\Middleware;

use App\Services\AuditService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRegularUser
{
    /**
     * Autorise exclusivement les utilisateurs authentifiés qui ne sont PAS Super Administrateur
     * (Secrétaire, Chef de zone / Responsable de zone, Agent mobilier, Client, Admin, etc.).
     * Exclut explicitement tout compte Super Admin en vérifiant le rôle frais en base de données.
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
                    'redirect_to' => '/login',
                ], 401);
            }

            return redirect('/login');
        }

        // Relecture fraîche des rôles depuis la base de données
        $user->refreshRoleState();

        if ($user->isSuperAdmin()) {
            AuditService::securityAlert(
                'SUPER_ADMIN_REGULAR_ROUTE_BLOCKED',
                "Tentative d'accès d'un Super Administrateur (ID {$user->id}, {$user->email}) à un espace réservé aux utilisateurs classiques",
                [
                    'route' => $request->path(),
                    'method' => $request->method(),
                    'ip' => $request->ip(),
                ]
            );

            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'code' => 'SUPER_ADMIN_PORTAL_REQUIRED',
                    'message' => 'Accès réservé aux utilisateurs classiques. Veuillez utiliser votre tableau de bord Super Administrateur.',
                    'redirect_to' => '/super-admin/dashboard',
                ], 403);
            }

            return redirect('/super-admin/dashboard');
        }

        return $next($request);
    }
}
