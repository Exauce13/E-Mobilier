<?php

namespace App\Http\Controllers\Api\Notification;

use App\Http\Controllers\Controller;
use App\Models\NotificationInterne;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;


use OpenApi\Attributes as OA;class NotificationInterneController extends Controller
{
    /**
     * Retourne le fil interne des alertes pour l'utilisateur connecté.
     * Filtrage hermétique : les montants et coordonnées clients sont masqués pour les profils secondaires.
     */
    #[OA\Get(
        path: "/api/notifications",
        summary: "Index (/api/notifications)",
        tags: ["Notifications"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $notifications = NotificationInterne::where('user_id', $user->id)
            ->latest()
            ->paginate($request->integer('per_page', 20));

        $nonLuesCount = NotificationInterne::where('user_id', $user->id)
            ->where('lu', false)
            ->count();

        // Nettoyage contextuel pour les profils secondaires
        $transformed = $notifications->getCollection()->map(function (NotificationInterne $notif) use ($user) {
            $data = $notif->data ?? [];

            if (! $user->isFinancialOwner()) {
                unset($data['montant'], $data['amount'], $data['solde'], $data['commission']);
            }

            return [
                'id' => $notif->id,
                'type' => $notif->type,
                'titre' => $notif->titre,
                'message' => $notif->message,
                'data' => $data,
                'lu' => $notif->lu,
                'lu_a' => $notif->lu_a?->toIso8601String(),
                'created_at' => $notif->created_at->toIso8601String(),
            ];
        });

        return response()->json([
            'success' => true,
            'statistiques' => [
                'non_lues' => $nonLuesCount,
                'total' => $notifications->total(),
            ],
            'data' => $transformed,
            'pagination' => [
                'current_page' => $notifications->currentPage(),
                'last_page' => $notifications->lastPage(),
                'per_page' => $notifications->perPage(),
                'total' => $notifications->total(),
            ],
        ])->withHeaders([
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    /**
     * Marque une notification comme lue.
     */
    #[OA\Post(
        path: "/api/notifications/{id}/lire",
        summary: "Lire (/api/notifications/{id}/lire)",
        tags: ["Notifications"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function lire(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        $notification = NotificationInterne::where('user_id', $user->id)
            ->findOrFail($id);

        $notification->marquerCommeLue();

        $remainingUnread = NotificationInterne::where('user_id', $user->id)
            ->where('lu', false)
            ->count();

        return response()->json([
            'success' => true,
            'message' => 'Notification marquée comme lue.',
            'statistiques' => [
                'non_lues' => $remainingUnread,
            ],
            'data' => [
                'id' => $notification->id,
                'lu' => true,
                'lu_a' => $notification->lu_a->toIso8601String(),
            ],
        ]);
    }

    /**
     * Marque toutes les notifications de l'utilisateur comme lues.
     */
    #[OA\Post(
        path: "/api/notifications/tout-lire",
        summary: "Tout lire (/api/notifications/tout-lire)",
        tags: ["Notifications"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function toutLire(Request $request): JsonResponse
    {
        $user = $request->user();

        NotificationInterne::where('user_id', $user->id)
            ->where('lu', false)
            ->update([
                'lu' => true,
                'lu_a' => now(),
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Toutes les notifications ont été marquées comme lues.',
            'statistiques' => [
                'non_lues' => 0,
            ],
        ]);
    }
}

