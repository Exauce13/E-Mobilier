<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePaymentsEnabled
{
    /**
     * Bloque centralement toute route initiant ou traitant un paiement
     * lorsque PAYMENTS_ENABLED=false dans la configuration Laravel.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('payments.enabled', false)) {
            return response()->json([
                'success' => false,
                'code' => 'PAYMENTS_DISABLED',
                'payments_enabled' => false,
                'message' => (string) config(
                    'payments.disabled_message',
                    'Les paiements sont temporairement indisponibles sur la plateforme.'
                ),
            ], 503);
        }

        return $next($request);
    }
}
