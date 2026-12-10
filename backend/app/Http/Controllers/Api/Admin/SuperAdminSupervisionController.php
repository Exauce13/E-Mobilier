<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Demande_client;
use App\Models\DemandeDemasquage;
use App\Models\NotificationInterne;
use App\Models\Proprietes;
use App\Models\Retrait;
use App\Models\User;
use App\Models\Visite_client;
use App\Services\SuperAdminSupervisionNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;


use OpenApi\Attributes as OA;class SuperAdminSupervisionController extends Controller
{
    /**
     * Centre de notifications de supervision pour le Super Administrateur authentifié.
     * Supporte le filtrage par catégorie (publications | visites | recherches), unread_only et since_id (polling temps réel).
     */
    #[OA\Get(
        path: "/api/super-admin/supervision/notifications",
        summary: "Notifications (/api/super-admin/supervision/notifications)",
        tags: ["Super Admin"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function notifications(Request $request): JsonResponse
    {
        $user = $request->user();
        $category = (string) $request->input('category', 'all');
        $unreadOnly = $request->boolean('unread_only', false);
        $sinceId = $request->integer('since_id', 0);
        $perPage = min(50, max(1, $request->integer('per_page', 25)));

        $typeMap = [
            'publications' => [SuperAdminSupervisionNotificationService::TYPE_PUBLICATION],
            'visites' => [SuperAdminSupervisionNotificationService::TYPE_VISITE],
            'recherches' => [SuperAdminSupervisionNotificationService::TYPE_RECHERCHE],
        ];

        // Compteurs globaux non lus par catégorie (historique toujours conservé)
        $allUnreadByType = NotificationInterne::query()
            ->where('user_id', $user->id)
            ->where('lu', false)
            ->selectRaw('type, COUNT(*) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $pubUnread = (int) ($allUnreadByType[SuperAdminSupervisionNotificationService::TYPE_PUBLICATION] ?? 0);
        $visUnread = (int) ($allUnreadByType[SuperAdminSupervisionNotificationService::TYPE_VISITE] ?? 0);
        $recUnread = (int) ($allUnreadByType[SuperAdminSupervisionNotificationService::TYPE_RECHERCHE] ?? 0);
        $totalUnread = (int) $allUnreadByType->sum();
        $autresUnread = max(0, $totalUnread - $pubUnread - $visUnread - $recUnread);

        $query = NotificationInterne::query()
            ->where('user_id', $user->id)
            ->latest('id');

        if (isset($typeMap[$category])) {
            $query->whereIn('type', $typeMap[$category]);
        }

        if ($unreadOnly) {
            $query->where('lu', false);
        }

        if ($sinceId > 0) {
            $query->where('id', '>', $sinceId);
        }

        $paginated = $query->paginate($perPage);

        $formatNotification = static function (NotificationInterne $n): array {
            $data = is_array($n->data) ? $n->data : [];
            $resolvedCategory = $data['category'] ?? match ($n->type) {
                SuperAdminSupervisionNotificationService::TYPE_PUBLICATION => 'publications',
                SuperAdminSupervisionNotificationService::TYPE_VISITE => 'visites',
                SuperAdminSupervisionNotificationService::TYPE_RECHERCHE => 'recherches',
                default => 'autres',
            };

            return [
                'id' => $n->id,
                'type' => $n->type,
                'category' => $resolvedCategory,
                'titre' => $n->titre,
                'message' => $n->message,
                'data' => $data,
                'lu' => (bool) $n->lu,
                'lu_a' => $n->lu_a?->toIso8601String(),
                'created_at' => $n->created_at?->toIso8601String(),
            ];
        };

        $items = $paginated->getCollection()->map($formatNotification)->values();

        $latestId = (int) (NotificationInterne::where('user_id', $user->id)->max('id') ?? 0);
        $latestUnreadModel = NotificationInterne::query()
            ->where('user_id', $user->id)
            ->where('lu', false)
            ->latest('id')
            ->first();

        // Synchronisation temps réel des badges de la sidebar Super Admin (sur toutes les sections)
        $pubsPending = Proprietes::whereIn('status', ['pending', 'pending_payment'])->count();
        $visPending = Visite_client::where('status', 'pending')->count();
        $demUnassigned = Demande_client::where('status', 'active')->whereNull('gestionnaire_id')->count();
        $ttlPending = DemandeDemasquage::where('statut', 'en_attente')->count();
        $agentsKycPending = User::role('Agent mobilier')
            ->where('is_verifed', false)
            ->where('statut', '!=', 'suspendu')
            ->count();
        $retraitsPending = $user->isFinancialOwner()
            ? Retrait::whereIn('statut', ['en_attente_otp', 'en_cours_agregateur'])->count()
            : 0;

        return response()->json([
            'success' => true,
            'counts' => [
                'total_unread' => $totalUnread,
                'publications_unread' => $pubUnread,
                'visites_unread' => $visUnread,
                'recherches_unread' => $recUnread,
                'autres_unread' => $autresUnread,
                'total' => $paginated->total(),
            ],
            'sidebar_badges' => [
                'moderation' => $pubsPending,
                'visites' => $visPending + $demUnassigned,
                'demasquages' => $ttlPending,
                'equipe' => $agentsKycPending,
                'finance' => $retraitsPending,
            ],
            'latest_id' => $latestId,
            'latest_unread' => $latestUnreadModel ? $formatNotification($latestUnreadModel) : null,
            'data' => $items,
            'pagination' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
        ])->withHeaders([
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    /**
     * Fiche de supervision complète d'une publication immobilière (accessible AVANT validation).
     * Expose l'intégralité des informations du bien, médias, documents et profil complet de l'auteur.
     * Strictement réservé aux Super Administrateurs (middleware super_admin).
     */
    #[OA\Get(
        path: "/api/super-admin/supervision/publications/{id}",
        summary: "Show publication (/api/super-admin/supervision/publications/{id})",
        tags: ["Super Admin"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function showPublication(int $id): JsonResponse
    {
        $propriete = Proprietes::with([
            'user.roles',
            'user.zone:id,nom,code,commune',
            'zone:id,nom,code,commune,departement',
            'media',
            'documents',
        ])->findOrFail($id);

        $author = $propriete->user;
        $history = AuditLog::with('user:id,name,prenom,email')
            ->where('target_type', Proprietes::class)
            ->where('target_id', $propriete->id)
            ->where('is_financial', false)
            ->orderByDesc('created_at')
            ->limit(30)
            ->get()
            ->map(fn (AuditLog $log) => $this->formatAuditEntry($log))
            ->values();

        $mediaItems = $propriete->media->map(fn ($m) => [
            'id' => $m->id,
            'media_type' => $m->media_type ?? 'image',
            'media_url' => $m->media_url,
            'resolved_url' => $this->resolvePublicUrl($m->media_url),
        ])->values();

        $documents = $propriete->documents->map(fn ($d) => [
            'id' => $d->id,
            'type' => $d->document_type ?: $d->type,
            'document_type' => $d->document_type ?: $d->type,
            'document_label' => $d->document_label,
            'nom' => $d->original_name ?: $d->nom,
            'original_name' => $d->original_name ?: $d->nom,
            'mime_type' => $d->mime_type,
            'file_size' => $d->file_size,
            'created_at' => $d->created_at?->toIso8601String(),
        ])->values();

        return response()->json([
            'success' => true,
            'data' => [
                'reference' => 'PUB-' . str_pad((string) $propriete->id, 5, '0', STR_PAD_LEFT),
                'publication' => [
                    'id' => $propriete->id,
                    'type' => $propriete->type,
                    'transaction_type' => $propriete->transaction_type,
                    'prix' => $propriete->prix,
                    'is_negotiable' => (bool) $propriete->is_negotiable,
                    'avance_mois' => $propriete->avance_mois,
                    'rental_period' => $propriete->rental_period,
                    'rental_duration_min' => $propriete->rental_duration_min,
                    'rental_conditions' => $propriete->rental_conditions,
                    'parcelle_usage' => $propriete->parcelle_usage,
                    'surface' => $propriete->surface,
                    'nombres_chambres' => $propriete->nombres_chambres,
                    'commune' => $propriete->commune,
                    'arrondissement' => $propriete->arrondissement,
                    'quartier' => $propriete->quartier,
                    'location_details' => $propriete->location_details,
                    'accessibilite' => $propriete->accessibilite,
                    'eau_courant' => $propriete->eau_courant,
                    'description' => $propriete->description,
                    'status' => $propriete->status,
                    'motif_rejet' => $propriete->motif_rejet,
                    'rejected_at' => $propriete->rejected_at?->toIso8601String(),
                    'resubmitted_at' => $propriete->resubmitted_at?->toIso8601String(),
                    'author_role' => $propriete->author_role ?: $author?->primaryRoleName(),
                    'zone' => $propriete->zone ? [
                        'id' => $propriete->zone->id,
                        'nom' => $propriete->zone->nom,
                        'code' => $propriete->zone->code,
                        'commune' => $propriete->zone->commune,
                    ] : null,
                    'media' => $mediaItems,
                    'documents' => $documents,
                    'published_at' => $propriete->published_at?->toIso8601String(),
                    'created_at' => $propriete->created_at?->toIso8601String(),
                    'updated_at' => $propriete->updated_at?->toIso8601String(),
                ],
                'author' => $author ? $this->formatFullUserProfile($author) : null,
                'history' => $history,
                'moderation_histories' => $propriete->moderationHistories()->with('actor:id,name,prenom')->get()->map(fn ($h) => [
                    'id' => $h->id,
                    'action' => $h->action,
                    'actor_id' => $h->actor_id,
                    'actor_name' => $h->actor?->full_name,
                    'actor_role' => $h->actor_role,
                    'previous_status' => $h->previous_status,
                    'new_status' => $h->new_status,
                    'motif' => $h->motif,
                    'created_at' => $h->created_at?->toIso8601String(),
                ])->values(),
            ],
        ]);
    }

    /**
     * Fiche de supervision complète d'une demande de visite physique.
     * Expose toutes les informations de la visite, du bien, du demandeur et son historique de visites.
     */
    #[OA\Get(
        path: "/api/super-admin/supervision/visites/{id}",
        summary: "Show visite (/api/super-admin/supervision/visites/{id})",
        tags: ["Super Admin"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function showVisite(int $id): JsonResponse
    {
        $visite = Visite_client::with([
            'client.roles',
            'client.zone:id,nom,code,commune',
            'propriete.media',
            'propriete.zone:id,nom,code,commune',
            'zone:id,nom,code,commune',
            'chefDeZone:id,name,prenom,email,telephone,statut,zone_id',
            'agentAssigne:id,name,prenom,email,telephone',
            'assignedBy:id,name,prenom,email',
        ])->findOrFail($id);

        $requester = $visite->client;
        $requesterHistory = $requester
            ? Visite_client::with('propriete:id,type,transaction_type,commune,quartier,prix')
                ->where('client_id', $requester->id)
                ->latest('id')
                ->limit(15)
                ->get()
                ->map(fn (Visite_client $v) => [
                    'id' => $v->id,
                    'reference' => 'VIS-' . str_pad((string) $v->id, 5, '0', STR_PAD_LEFT),
                    'property_id' => $v->property_id,
                    'property_summary' => $v->propriete
                        ? ucfirst($v->propriete->type) . ' (' . $v->propriete->transaction_type . ') — ' . $v->propriete->commune
                        : "Bien #{$v->property_id}",
                    'scheduled_date' => $v->scheduled_date?->toIso8601String(),
                    'status' => $v->status,
                    'created_at' => $v->created_at?->toIso8601String(),
                ])->values()
            : collect();

        $auditHistory = AuditLog::with('user:id,name,prenom,email')
            ->where('target_type', Visite_client::class)
            ->where('target_id', $visite->id)
            ->where('is_financial', false)
            ->orderByDesc('created_at')
            ->limit(30)
            ->get()
            ->map(fn (AuditLog $log) => $this->formatAuditEntry($log))
            ->values();

        $prop = $visite->propriete;

        return response()->json([
            'success' => true,
            'data' => [
                'reference' => 'VIS-' . str_pad((string) $visite->id, 5, '0', STR_PAD_LEFT),
                'visite' => [
                    'id' => $visite->id,
                    'scheduled_date' => $visite->scheduled_date?->toIso8601String(),
                    'status' => $visite->status,
                    'is_fee_paid' => (bool) $visite->is_fee_paid,
                    'instructions_itineraire' => $visite->instructions_itineraire,
                    'compte_rendu' => $visite->compte_rendu,
                    'issue_cloture' => $visite->issue_cloture,
                    'is_escalade_haute' => (bool) $visite->is_escalade_haute,
                    'offre_montant' => $visite->offre_montant !== null ? (float) $visite->offre_montant : null,
                    'zone' => $visite->zone ? [
                        'id' => $visite->zone->id,
                        'nom' => $visite->zone->nom,
                        'code' => $visite->zone->code,
                        'commune' => $visite->zone->commune,
                    ] : null,
                    'chef_de_zone' => $visite->chefDeZone ? [
                        'id' => $visite->chefDeZone->id,
                        'nom_complet' => $visite->chefDeZone->full_name ?: $visite->chefDeZone->email,
                        'email' => $visite->chefDeZone->email,
                        'telephone' => $visite->chefDeZone->telephone,
                        'statut' => $visite->chefDeZone->statut,
                    ] : null,
                    'agent_assigne' => $visite->agentAssigne ? [
                        'id' => $visite->agentAssigne->id,
                        'nom_complet' => $visite->agentAssigne->full_name ?: $visite->agentAssigne->email,
                        'email' => $visite->agentAssigne->email,
                        'telephone' => $visite->agentAssigne->telephone,
                    ] : null,
                    'assigned_by' => $visite->assignedBy ? [
                        'id' => $visite->assignedBy->id,
                        'nom_complet' => $visite->assignedBy->full_name ?: $visite->assignedBy->email,
                    ] : null,
                    'assigned_at' => $visite->assigned_at?->toIso8601String(),
                    'created_at' => $visite->created_at?->toIso8601String(),
                    'updated_at' => $visite->updated_at?->toIso8601String(),
                ],
                'property' => $prop ? [
                    'id' => $prop->id,
                    'reference' => 'PUB-' . str_pad((string) $prop->id, 5, '0', STR_PAD_LEFT),
                    'type' => $prop->type,
                    'transaction_type' => $prop->transaction_type,
                    'prix' => $prop->prix,
                    'surface' => $prop->surface,
                    'nombres_chambres' => $prop->nombres_chambres,
                    'commune' => $prop->commune,
                    'arrondissement' => $prop->arrondissement,
                    'quartier' => $prop->quartier,
                    'location_details' => $prop->location_details,
                    'description' => $prop->description,
                    'status' => $prop->status,
                    'media' => $prop->media->map(fn ($m) => [
                        'id' => $m->id,
                        'media_type' => $m->media_type ?? 'image',
                        'media_url' => $m->media_url,
                        'resolved_url' => $this->resolvePublicUrl($m->media_url),
                    ])->values(),
                ] : null,
                'requester' => $requester ? $this->formatFullUserProfile($requester) : null,
                'requester_visits_history' => $requesterHistory,
                'history' => $auditHistory,
            ],
        ]);
    }

    /**
     * Fiche de supervision complète d'une demande de recherche immobilière.
     * Expose tous les critères de recherche, biens associés, historique et profil complet du demandeur.
     */
    #[OA\Get(
        path: "/api/super-admin/supervision/demandes/{id}",
        summary: "Show demande (/api/super-admin/supervision/demandes/{id})",
        tags: ["Super Admin"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function showDemande(int $id): JsonResponse
    {
        $demande = Demande_client::with([
            'client.roles',
            'client.zone:id,nom,code,commune',
            'zone:id,nom,code,commune',
            'gestionnaire:id,name,prenom,email',
            'matchedPropriete:id,type,transaction_type,commune,quartier,prix,status',
            'proprietesAssociees:id,type,transaction_type,commune,quartier,prix,status',
        ])->findOrFail($id);

        $requester = $demande->client;

        $auditHistory = AuditLog::with('user:id,name,prenom,email')
            ->where('target_type', Demande_client::class)
            ->where('target_id', $demande->id)
            ->where('is_financial', false)
            ->orderByDesc('created_at')
            ->limit(30)
            ->get()
            ->map(fn (AuditLog $log) => $this->formatAuditEntry($log))
            ->values();

        return response()->json([
            'success' => true,
            'data' => [
                'reference' => 'REC-' . str_pad((string) $demande->id, 5, '0', STR_PAD_LEFT),
                'demande' => [
                    'id' => $demande->id,
                    'property_type' => $demande->property_type,
                    'transaction_type' => $demande->transaction_type,
                    'target_commune' => $demande->target_commune,
                    'target_arrondissement' => $demande->target_arrondissement,
                    'target_quartier' => $demande->target_quartier,
                    'budget_max' => $demande->budget_max,
                    'criteria_details' => $demande->criteria_details,
                    'status' => $demande->status,
                    'workflow_status' => $demande->workflow_status,
                    'is_paid' => (bool) $demande->is_paid,
                    'zone' => $demande->zone ? [
                        'id' => $demande->zone->id,
                        'nom' => $demande->zone->nom,
                        'code' => $demande->zone->code,
                        'commune' => $demande->zone->commune,
                    ] : null,
                    'gestionnaire' => $demande->gestionnaire ? [
                        'id' => $demande->gestionnaire->id,
                        'nom_complet' => $demande->gestionnaire->full_name ?: $demande->gestionnaire->email,
                        'email' => $demande->gestionnaire->email,
                    ] : null,
                    'prise_en_charge_at' => $demande->prise_en_charge_at?->toIso8601String(),
                    'expires_at' => $demande->expires_at?->toIso8601String(),
                    'motif_cloture' => $demande->motif_cloture,
                    'motif_cloture_details' => $demande->motif_cloture_details,
                    'biens_associes' => $demande->proprietesAssociees->map(fn ($p) => [
                        'id' => $p->id,
                        'type' => $p->type,
                        'transaction_type' => $p->transaction_type,
                        'commune' => $p->commune,
                        'quartier' => $p->quartier,
                        'prix' => $p->prix,
                        'status' => $p->status,
                    ])->values(),
                    'created_at' => $demande->created_at?->toIso8601String(),
                    'updated_at' => $demande->updated_at?->toIso8601String(),
                ],
                'requester' => $requester ? $this->formatFullUserProfile($requester) : null,
                'history' => $auditHistory,
            ],
        ]);
    }

    /**
     * Sérialise le profil complet d'un auteur ou demandeur pour la supervision Super Administrateur uniquement.
     *
     * @return array<string, mixed>
     */
    protected function formatFullUserProfile(User $user): array
    {
        $user->loadMissing(['roles:id,name', 'zone:id,nom,code,commune']);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'prenom' => $user->prenom,
            'nom_complet' => $user->full_name ?: $user->email,
            'telephone' => $user->telephone,
            'email' => $user->email,
            'photo_profil' => $user->photo_profil,
            'photo_url' => $this->resolvePublicUrl($user->photo_profil),
            'roles' => $user->roles->pluck('name')->values()->all(),
            'primary_role' => $user->primaryRoleName(),
            'statut' => $user->statut ?? 'actif',
            'is_verifed' => (bool) $user->is_verifed,
            'zone' => $user->zone ? [
                'id' => $user->zone->id,
                'nom' => $user->zone->nom,
                'code' => $user->zone->code,
                'commune' => $user->zone->commune,
            ] : null,
            'properties_count' => $user->proprietes()->count(),
            'visits_count' => $user->visites()->count(),
            'search_requests_count' => $user->demandes()->count(),
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatAuditEntry(AuditLog $log): array
    {
        return [
            'id' => $log->id,
            'action' => $log->action,
            'details' => $log->details,
            'actor' => $log->user ? [
                'id' => $log->user->id,
                'nom_complet' => $log->user->full_name ?: $log->user->email,
                'email' => $log->user->email,
            ] : null,
            'created_at' => $log->created_at?->toIso8601String(),
        ];
    }

    protected function resolvePublicUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }
        if (str_starts_with($path, '/storage/')) {
            return url($path);
        }

        return url(Storage::url($path));
    }
}
