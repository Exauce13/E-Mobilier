<?php

namespace App\Http\Controllers\Api\Finance;

use App\Http\Controllers\Controller;
use App\Services\SecurityAuditHardeningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;


use OpenApi\Attributes as OA;class FinancialSecurityController extends Controller
{
    public function __construct(
        protected SecurityAuditHardeningService $securityService
    ) {}

    /**
     * Parcourt toute la chaîne cryptographique du Grand Livre (HMAC Hash Chaining).
     * Accessible UNIQUEMENT par M. Justin MAGNIDE (financial_owner).
     */
    #[OA\Post(
        path: "/api/finance/securite/verifier-integrite",
        summary: "Verifier integrite (/api/finance/securite/verifier-integrite)",
        tags: ["Finance - Sécurité"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function verifierIntegrite(): JsonResponse
    {
        $result = $this->securityService->verifierIntegriteGrandLivre();

        return response()->json([
            'success' => true,
            'message' => $result['chaine_intacte']
                ? 'Intégrité cryptographique du Grand Livre certifiée. Aucune altération détectée.'
                : 'ALERTE : Rupture de chaîne détectée ! Le Grand Livre a été altéré.',
            'data' => $result,
        ], $result['chaine_intacte'] ? 200 : 409);
    }

    /**
     * Active le coupe-circuit d'urgence suspendant immédiatement tous les retraits financiers.
     */
    #[OA\Post(
        path: "/api/finance/securite/geler-retraits",
        summary: "Geler retraits (/api/finance/securite/geler-retraits)",
        tags: ["Finance - Sécurité"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function gelerRetraits(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'motif' => ['required', 'string', 'max:255'],
        ]);

        $payload = $this->securityService->gelerRetraits(
            $validated['motif'],
            $request->user()->id
        );

        return response()->json([
            'success' => true,
            'message' => 'Coupe-circuit activé : tous les ordres de retrait sont désormais gelés.',
            'data' => $payload,
        ]);
    }

    /**
     * Lève le gel d'urgence des retraits.
     */
    #[OA\Post(
        path: "/api/finance/securite/degeler-retraits",
        summary: "Degeler retraits (/api/finance/securite/degeler-retraits)",
        tags: ["Finance - Sécurité"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function degelerRetraits(Request $request): JsonResponse
    {
        $res = $this->securityService->degelerRetraits($request->user()->id);

        return response()->json([
            'success' => true,
            'message' => $res['message'],
        ]);
    }

    /**
     * Statut de sécurité du Coffre-Fort.
     */
    #[OA\Get(
        path: "/api/finance/securite/statut",
        summary: "Statut (/api/finance/securite/statut)",
        tags: ["Finance - Sécurité"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function statut(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'retraits_geles' => $this->securityService->isRetraitsGeles(),
            ],
        ]);
    }
}

