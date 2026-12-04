<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Proprietes;
use App\Services\AuditService;
use App\Services\Notifications\MultiChannelNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;


use OpenApi\Attributes as OA;class CatalogModerationController extends Controller
{
    /**
     * Liste l'ensemble des posts (annonces) publiés par les Clients et les Agents immobiliers.
     * Filtres supportés : author_role (client|agent), status, search.
     */
    #[OA\Get(
        path: "/api/admin/proprietes",
        summary: "Index (/api/admin/proprietes)",
        tags: ["Admin - Modération Catalogue"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = Proprietes::with([
            'user:id,name,prenom,email,telephone',
            'user.roles:id,name',
            'zone:id,nom',
            'documents',
            'media',
        ])->latest();

        if ($user->isResponsableZone() && ! $user->isSuperAdminPrincipal() && ! $user->isSuperAdminTechnique()) {
            $query->where('zone_id', $user->zone_id);
        }

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $status = $request->input('status');
            if ($status === 'pending') {
                $query->whereIn('status', ['pending', 'pending_payment']);
            } elseif ($status === 'conclu') {
                $query->whereIn('status', ['conclu', 'sold', 'rented', 'sold_rented']);
            } else {
                $query->where('status', $status);
            }
        }

        if ($request->filled('author_role') && $request->input('author_role') !== 'all') {
            $authorRole = $request->input('author_role');
            if ($authorRole === 'agent') {
                $query->whereHas('user.roles', fn ($q) => $q->where('name', 'Agent mobilier'));
            } elseif ($authorRole === 'client') {
                $query->whereHas('user', function ($uq) {
                    $uq->whereDoesntHave('roles', fn ($rq) => $rq->whereIn('name', [
                        'Agent mobilier',
                        'Super Admin Principal',
                        'Super Admin Technique',
                        'Secrétaire',
                        'Responsable de zone',
                        'Admin',
                    ]));
                });
            } elseif ($authorRole === 'admin' || $authorRole === 'staff') {
                $query->whereHas('user.roles', fn ($q) => $q->whereIn('name', [
                    'Super Admin Principal',
                    'Super Admin Technique',
                    'Secrétaire',
                    'Responsable de zone',
                    'Admin',
                ]));
            } else {
                $query->where('author_role', $authorRole);
            }
        }

        if ($request->filled('search')) {
            $term = '%' . trim((string) $request->input('search')) . '%';
            $like = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(function ($q) use ($term, $like) {
                $q->where('commune', $like, $term)
                    ->orWhere('quartier', $like, $term)
                    ->orWhere('type', $like, $term)
                    ->orWhere('description', $like, $term)
                    ->orWhereHas('user', function ($uq) use ($term, $like) {
                        $uq->where('name', $like, $term)
                            ->orWhere('prenom', $like, $term);
                    });
            });
        }

        $biens = $query->paginate($request->integer('per_page', 30));

        return response()->json([
            'success' => true,
            'data' => $biens->items(),
            'pagination' => [
                'current_page' => $biens->currentPage(),
                'last_page' => $biens->lastPage(),
                'per_page' => $biens->perPage(),
                'total' => $biens->total(),
            ],
        ]);
    }

    /**
     * Liste les biens soumis en attente de modération.
     * Filtrage territorial automatique si Responsable de zone.
     */
    #[OA\Get(
        path: "/api/admin/proprietes/en-attente",
        summary: "En attente (/api/admin/proprietes/en-attente)",
        tags: ["Admin - Modération Catalogue"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function enAttente(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = Proprietes::with(['user:id,name,prenom,email,telephone', 'zone:id,nom', 'documents'])
            ->whereIn('status', ['pending', 'pending_payment'])
            ->latest();

        // Scope territorial Anti-IDOR pour Responsable de zone
        if ($user->isResponsableZone() && ! $user->isSuperAdminPrincipal() && ! $user->isSuperAdminTechnique()) {
            $query->where('zone_id', $user->zone_id);
        }

        $biens = $query->paginate($request->integer('per_page', 20));

        return response()->json([
            'success' => true,
            'data' => $biens->items(),
            'pagination' => [
                'current_page' => $biens->currentPage(),
                'last_page' => $biens->lastPage(),
                'per_page' => $biens->perPage(),
                'total' => $biens->total(),
            ],
        ]);
    }

    /**
     * Valide la publication de l'annonce dans le catalogue public.
     */
    #[OA\Post(
        path: "/api/admin/proprietes/{id}/valider",
        summary: "Valider (/api/admin/proprietes/{id}/valider)",
        tags: ["Admin - Modération Catalogue"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function valider(Request $request, int $id, MultiChannelNotificationService $notificationService): JsonResponse
    {
        $user = $request->user();

        // Super Admins et Secrétaire uniquement
        if (! $user->isSuperAdminPrincipal() && ! $user->isSuperAdminTechnique() && ! $user->isSecretaire()) {
            return response()->json(['success' => false, 'message' => 'Action non autorisée.'], 403);
        }

        $propriete = Proprietes::findOrFail($id);
        $propriete->update([
            'status' => 'published',
            'published_at' => $propriete->published_at ?? now(),
            'motif_rejet' => null,
        ]);

        AuditService::log('moderation_propriete_validee', $propriete, [
            'moderateur_id' => $user->id,
            'statut_precedent' => 'pending',
            'nouveau_statut' => 'published',
        ]);

        // Notification du créateur du bien
        if ($propriete->user) {
            $notificationService->dispatchWithFallback(
                canal: 'push',
                filePriorite: 'notifications-paiement',
                destinataireType: 'agent',
                destinataireIdentifiant: $propriete->user->telephone ?? $propriete->user->email,
                sujet: 'Annonce validée et publiée',
                contenuPublic: "Votre bien #{$propriete->id} ({$propriete->type} à {$propriete->commune}) a été validé et est désormais visible en ligne.",
                userId: $propriete->user_id,
                referenceEvenement: "PROP-{$propriete->id}"
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'L\'annonce a été validée et est désormais visible dans le catalogue public.',
            'propriete' => $propriete,
        ]);
    }

    /**
     * Rejette la publication de l'annonce avec motif obligatoire.
     */
    #[OA\Post(
        path: "/api/admin/proprietes/{id}/rejeter",
        summary: "Rejeter (/api/admin/proprietes/{id}/rejeter)",
        tags: ["Admin - Modération Catalogue"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function rejeter(Request $request, int $id, MultiChannelNotificationService $notificationService): JsonResponse
    {
        $user = $request->user();

        if (! $user->isSuperAdminPrincipal() && ! $user->isSuperAdminTechnique() && ! $user->isSecretaire()) {
            return response()->json(['success' => false, 'message' => 'Action non autorisée.'], 403);
        }

        $validated = $request->validate([
            'motif' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $propriete = Proprietes::findOrFail($id);
        $propriete->update([
            'status' => 'rejected',
            'motif_rejet' => $validated['motif'],
        ]);

        AuditService::log('moderation_propriete_rejetee', $propriete, [
            'moderateur_id' => $user->id,
            'motif' => $validated['motif'],
        ]);

        if ($propriete->user) {
            $notificationService->dispatchWithFallback(
                canal: 'sms',
                filePriorite: 'notifications-paiement',
                destinataireType: 'agent',
                destinataireIdentifiant: $propriete->user->telephone ?? $propriete->user->email,
                sujet: 'Publication refusée',
                contenuPublic: "Votre annonce #{$propriete->id} a été rejetée. Motif: {$validated['motif']}",
                userId: $propriete->user_id,
                referenceEvenement: "PROP-{$propriete->id}"
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'L\'annonce a été rejetée avec succès.',
            'propriete' => $propriete,
        ]);
    }

    /**
     * Marque le bien comme vendu ou loué et le retire du fil public.
     */
    #[OA\Post(
        path: "/api/admin/proprietes/{id}/marquer-conclu",
        summary: "Marquer conclu (/api/admin/proprietes/{id}/marquer-conclu)",
        tags: ["Admin - Modération Catalogue"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function marquerConclu(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $propriete = Proprietes::findOrFail($id);

        // Anti-IDOR pour Responsable de zone
        if ($user->isResponsableZone() && ! $user->isSuperAdminPrincipal() && ! $user->isSuperAdminTechnique()) {
            if ($propriete->zone_id !== $user->zone_id) {
                return response()->json(['success' => false, 'message' => 'Accès interdit : ce bien n\'appartient pas à votre zone géographique.'], 403);
            }
        }

        $propriete->update(['status' => 'sold_rented']);

        AuditService::log('propriete_marquage_conclu', $propriete, [
            'gestionnaire_id' => $user->id,
            'statut' => 'sold_rented',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Le bien a été marqué comme conclu (vendu/loué) et retiré de la publication active.',
            'propriete' => $propriete,
        ]);
    }

    /**
     * Consultation sécurisée des documents fonciers (Titres fonciers, attestations).
     */
    #[OA\Get(
        path: "/api/admin/proprietes/{id}/documents",
        summary: "Documents (/api/admin/proprietes/{id}/documents)",
        tags: ["Admin - Modération Catalogue"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function documents(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        if (! $user->isSuperAdminPrincipal() && ! $user->isSuperAdminTechnique() && ! $user->isSecretaire()) {
            return response()->json(['success' => false, 'message' => 'Accès réservé aux auditeurs légaux et administrateurs autorisés.'], 403);
        }

        $propriete = Proprietes::with('documents')->findOrFail($id);

        $documents = $propriete->documents->map(function ($doc) {
            return [
                'id' => $doc->id,
                'propriete_id' => $doc->propriete_id,
                'type' => $doc->document_type,
                'document_type' => $doc->document_type,
                'document_label' => $doc->document_label,
                'nom' => $doc->original_name ?: basename((string) ($doc->file_path ?: $doc->document_url)),
                'original_name' => $doc->original_name,
                'mime_type' => $doc->mime_type,
                'file_size' => $doc->file_size,
                'uploaded_by' => $doc->uploaded_by,
                'url_consultation' => $doc->download_url,
                'download_url' => $doc->download_url,
                'created_at' => $doc->created_at?->toIso8601String(),
            ];
        });

        return response()->json([
            'success' => true,
            'propriete_id' => $propriete->id,
            'documents' => $documents,
        ]);
    }
}
