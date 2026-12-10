<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\VisiteClientResource;
use App\Models\AuditLog;
use App\Models\NotificationInterne;
use App\Models\User;
use App\Models\Visite_client;
use App\Models\Zone;
use App\Services\AuditService;
use App\Services\VisitReminderService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;


use OpenApi\Attributes as OA;class VisiteAdminController extends Controller
{
    /**
     * Liste paginée des visites avec masquage conditionnel, filtrage territorial,
     * recherche multicritères et statistiques réelles.
     */
    #[OA\Get(
        path: "/api/admin/visites",
        summary: "Index (/api/admin/visites)",
        tags: ["Admin - Visites"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $like = DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';

        $baseQuery = Visite_client::query();

        // 1. CLOISONNEMENT TERRITORIAL POUR LE RESPONSABLE DE ZONE
        if ($user->isResponsableZone() && ! $user->isSuperAdminPrincipal() && ! $user->isSuperAdminTechnique()) {
            if (! $user->zone_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Aucune zone géographique n\'est assignée à votre profil.',
                ], 403);
            }

            $userZone = $user->zone;
            $commune = $userZone?->commune;

            $baseQuery->where(function ($q) use ($user, $commune, $like) {
                // 1. Demandes explicitement attribuées à ce Chef de zone
                $q->where('chef_zone_id', $user->id)
                    // 2. OU demandes non encore attribuées à un Chef de zone spécifique mais relevant de sa zone
                    ->orWhere(function ($unassignedQ) use ($user, $commune, $like) {
                        $unassignedQ->whereNull('chef_zone_id')
                            ->where(function ($zoneQ) use ($user, $commune, $like) {
                                $zoneQ->where('zone_id', $user->zone_id)
                                    ->orWhere('target_agent_id', $user->id)
                                    ->orWhereHas('propriete', function ($propQ) use ($user, $commune, $like) {
                                        $propQ->where('zone_id', $user->zone_id);
                                        if ($commune) {
                                            $propQ->orWhere('commune', $like, '%' . $commune . '%');
                                        }
                                    });
                            });
                    });
            });
        }

        // 2. Statistiques réelles calculées sur la portée de l'utilisateur
        $stats = $this->computeStats(clone $baseQuery);

        // 3. Filtres optionnels
        $query = (clone $baseQuery)
            ->with(['client', 'propriete.zone', 'propriete.media', 'agentAssigne', 'chefDeZone', 'assignedBy', 'zone'])
            ->latest('scheduled_date');

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('zone_id') && $request->input('zone_id') !== 'all') {
            $zId = (int) $request->input('zone_id');
            $query->where(function ($q) use ($zId) {
                $q->where('zone_id', $zId)
                    ->orWhereHas('propriete', fn ($pq) => $pq->where('zone_id', $zId));
            });
        }
        if ($request->filled('chef_zone_id') && $request->input('chef_zone_id') !== 'all') {
            if ($request->input('chef_zone_id') === 'unassigned') {
                $query->whereNull('chef_zone_id');
            } elseif ($request->input('chef_zone_id') === 'me') {
                $query->where('chef_zone_id', $user->id);
            } else {
                $query->where('chef_zone_id', (int) $request->input('chef_zone_id'));
            }
        }
        if ($request->filled('agent_id') && $request->input('agent_id') !== 'all') {
            if ($request->input('agent_id') === 'unassigned') {
                $query->whereNull('target_agent_id');
            } elseif ($request->input('agent_id') === 'me') {
                $query->where(function ($q) use ($user) {
                    $q->where('chef_zone_id', $user->id)->orWhere('target_agent_id', $user->id);
                });
            } else {
                $idFilter = (int) $request->input('agent_id');
                $query->where(function ($q) use ($idFilter) {
                    $q->where('chef_zone_id', $idFilter)->orWhere('target_agent_id', $idFilter);
                });
            }
        }
        if ($request->filled('is_fee_paid')) {
            $query->where('is_fee_paid', $request->boolean('is_fee_paid'));
        }
        if ($request->filled('date')) {
            $query->whereDate('scheduled_date', $request->input('date'));
        }
        if ($request->filled('period') && $request->input('period') !== 'all') {
            $period = (string) $request->input('period');
            if ($period === 'today') {
                $query->whereDate('scheduled_date', now()->toDateString());
            } elseif ($period === 'week') {
                $query->where('scheduled_date', '>=', now()->subDays(7)->startOfDay());
            } elseif ($period === 'month') {
                $query->where('scheduled_date', '>=', now()->startOfMonth());
            }
        }
        if ($request->filled('date_debut')) {
            try {
                $query->where('scheduled_date', '>=', Carbon::parse($request->input('date_debut'))->startOfDay());
            } catch (\Throwable) {
            }
        }
        if ($request->filled('date_fin')) {
            try {
                $query->where('scheduled_date', '<=', Carbon::parse($request->input('date_fin'))->endOfDay());
            } catch (\Throwable) {
            }
        }

        // Recherche multicritères (référence, bien, commune, quartier, client si autorisé, agent)
        if ($request->filled('search')) {
            $rawTerm = trim((string) $request->input('search'));
            $term = '%' . $rawTerm . '%';
            $numericId = null;
            if (preg_match('/^(?:VIS-?)?0*(\d+)$/i', $rawTerm, $m)) {
                $numericId = (int) $m[1];
            }
            $canSearchClientName = $user->isSuperAdminPrincipal();

            $query->where(function ($q) use ($term, $like, $numericId, $canSearchClientName) {
                $q->where('instructions_itineraire', $like, $term)
                    ->orWhere('compte_rendu', $like, $term)
                    ->orWhereHas('propriete', function ($pq) use ($term, $like) {
                        $pq->where('type', $like, $term)
                            ->orWhere('commune', $like, $term)
                            ->orWhere('arrondissement', $like, $term)
                            ->orWhere('quartier', $like, $term);
                    })
                    ->orWhereHas('agentAssigne', function ($aq) use ($term, $like) {
                        $aq->where('name', $like, $term)->orWhere('prenom', $like, $term);
                    })
                    ->orWhereHas('chefDeZone', function ($czq) use ($term, $like) {
                        $czq->where('name', $like, $term)->orWhere('prenom', $like, $term);
                    });

                if ($numericId !== null) {
                    $q->orWhere('id', $numericId);
                }

                if ($canSearchClientName) {
                    $q->orWhereHas('client', function ($cq) use ($term, $like) {
                        $cq->where('name', $like, $term)
                            ->orWhere('prenom', $like, $term)
                            ->orWhere('telephone', $like, $term);
                    });
                }
            });
        }

        $perPage = min(50, max(1, (int) $request->input('per_page', 15)));
        $visites = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'message' => 'Liste des visites récupérée avec succès.',
            'stats' => $stats,
            'data' => VisiteClientResource::collection($visites)->response($request)->getData(true),
        ]);
    }

    /**
     * Fiche unitaire d'une visite avec protection Anti-IDOR.
     */
    #[OA\Get(
        path: "/api/admin/visites/{id}",
        summary: "Show (/api/admin/visites/{id})",
        tags: ["Admin - Visites"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $visite = Visite_client::with(['client', 'propriete.zone', 'propriete.media', 'agentAssigne', 'chefDeZone', 'assignedBy', 'zone'])->findOrFail($id);

        if (! $this->canAccessVisite($user, $visite)) {
            return response()->json([
                'success' => false,
                'message' => 'Accès refusé (Anti-IDOR) : Cette visite relève d\'une zone en dehors de votre affectation.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'message' => 'Détail de la visite récupéré avec succès.',
            'data' => new VisiteClientResource($visite),
        ]);
    }

    /**
     * Historique d'audit d'une visite physique issu du système de journalisation globale (audit_logs).
     */
    #[OA\Get(
        path: "/api/admin/visites/{id}/historique",
        summary: "Historique (/api/admin/visites/{id}/historique)",
        tags: ["Admin - Visites"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function historique(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $visite = Visite_client::with('propriete')->findOrFail($id);

        if (! $this->canAccessVisite($user, $visite)) {
            return response()->json([
                'success' => false,
                'message' => 'Accès refusé (Anti-IDOR) : Historique hors de votre zone d\'affectation.',
            ], 403);
        }

        $logs = AuditLog::with('user:id,name,prenom,email')
            ->where('target_type', Visite_client::class)
            ->where('target_id', $visite->id)
            ->where('is_financial', false)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(function (AuditLog $log) {
                return [
                    'id' => $log->id,
                    'action' => $log->action,
                    'details' => $log->details,
                    'actor' => $log->user ? [
                        'id' => $log->user->id,
                        'nom_complet' => $log->user->full_name,
                        'email' => $log->user->email,
                    ] : null,
                    'created_at' => $log->created_at?->toIso8601String(),
                ];
            });

        return response()->json([
            'success' => true,
            'reference' => 'VIS-' . str_pad((string) $visite->id, 5, '0', STR_PAD_LEFT),
            'data' => $logs,
        ]);
    }

    /**
     * Met à jour le statut opérationnel d'une visite avec validation stricte des transitions.
     */
    #[OA\Patch(
        path: "/api/admin/visites/{id}/statut",
        summary: "Update statut (/api/admin/visites/{id}/statut)",
        tags: ["Admin - Visites"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function updateStatut(Request $request, int $id, VisitReminderService $reminderService): JsonResponse
    {
        $user = $request->user();
        $visite = Visite_client::with('propriete')->findOrFail($id);

        if (! $this->canAccessVisite($user, $visite)) {
            return response()->json([
                'success' => false,
                'message' => 'Action refusée (Anti-IDOR) : Vous ne pouvez pas modifier le statut d\'une visite hors de votre zone.',
            ], 403);
        }

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in([
                'pending', 'confirmed', 'completed', 'cancelled',
                'Programmée', 'Effectuée', 'Reportée', 'Clôturée', 'Annulée',
            ])],
            'motif' => ['nullable', 'string', 'max:500'],
        ]);

        // Normalisation des statuts (support labels d'interface)
        $statusMap = [
            'Programmée' => 'confirmed',
            'Effectuée' => 'completed',
            'Reportée' => 'pending',
            'Clôturée' => 'completed',
            'Annulée' => 'cancelled',
            'pending' => 'pending',
            'confirmed' => 'confirmed',
            'completed' => 'completed',
            'cancelled' => 'cancelled',
        ];

        $normalise = $statusMap[$validated['status']] ?? $validated['status'];
        $ancienStatut = $visite->status;

        // Validation stricte du cycle de vie pour empêcher les transitions incohérentes
        if (! $visite->canTransitionTo($normalise)) {
            return response()->json([
                'success' => false,
                'message' => "Transition de statut interdite : impossible de passer une visite de '{$ancienStatut}' à '{$normalise}'.",
            ], 422);
        }

        if ($ancienStatut === $normalise) {
            return response()->json([
                'success' => false,
                'message' => "La visite est déjà au statut '{$normalise}'.",
            ], 422);
        }

        DB::transaction(function () use ($visite, $normalise, $reminderService) {
            $visite->update(['status' => $normalise]);

            if ($normalise === 'confirmed') {
                $reminderService->syncForScheduledVisit($visite, false);
            } else {
                $reminderService->cancelPendingReminders($visite, 'status_' . $normalise);
            }
        });

        AuditService::log('modification_statut_visite', $visite, [
            'ancien_statut' => $ancienStatut,
            'nouveau_statut' => $normalise,
            'statut_affiche' => $validated['status'],
            'motif' => $validated['motif'] ?? null,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Statut de la visite mis à jour avec succès : {$validated['status']}.",
            'data' => new VisiteClientResource($visite->fresh(['client', 'propriete.zone', 'propriete.media', 'agentAssigne', 'chefDeZone', 'assignedBy', 'zone'])),
        ]);
    }

    /**
     * Assigne dynamiquement une visite physique à une zone géographique et à un Chef de zone
     * (rôle 'Responsable de zone') effectivement rattaché à cette zone, avec option d'Agent terrain secondaire.
     * Crée automatiquement la notification interne correspondante de manière atomique.
     * Réservé aux Super Admins et à la Secrétaire.
     */
    #[OA\Post(
        path: "/api/admin/visites/{id}/assigner-zone",
        summary: "Assigner zone (/api/admin/visites/{id}/assigner-zone)",
        tags: ["Admin - Visites"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function assignerZone(Request $request, int $id, VisitReminderService $reminderService): JsonResponse
    {
        $actor = $request->user();
        $visite = Visite_client::with(['propriete', 'chefDeZone', 'zone'])->findOrFail($id);

        if (in_array($visite->status, ['completed', 'cancelled'], true)) {
            return response()->json([
                'success' => false,
                'message' => "Impossible de réassigner la zone d'une visite déjà {$visite->status}.",
            ], 422);
        }

        $validated = $request->validate([
            'zone_id' => ['required', 'integer', 'exists:zones,id'],
            'chef_zone_id' => ['required', 'integer', 'exists:users,id'],
            'target_agent_id' => ['nullable', 'integer', 'exists:users,id'],
        ], [
            'zone_id.required' => 'Veuillez sélectionner une zone géographique.',
            'chef_zone_id.required' => 'Veuillez sélectionner un Chef de zone responsable rattaché à cette zone.',
        ]);

        $zone = Zone::findOrFail($validated['zone_id']);
        $chefZone = User::with('roles')->findOrFail($validated['chef_zone_id']);

        // Sécurité stricte 1 : l'utilisateur sélectionné doit impérativement avoir le rôle Chef de zone (Responsable de zone)
        if (! $chefZone->isResponsableZone()) {
            return response()->json([
                'success' => false,
                'code' => 'INVALID_CHEF_DE_ZONE_ROLE',
                'message' => 'L\'utilisateur sélectionné doit posséder le rôle Chef de zone (Responsable de zone).',
            ], 422);
        }

        // Sécurité stricte 2 : le Chef de zone doit être actif
        if (! $chefZone->isActif()) {
            return response()->json([
                'success' => false,
                'code' => 'INACTIVE_CHEF_DE_ZONE',
                'message' => 'Ce Chef de zone n\'est pas actif et ne peut pas recevoir d\'affectation.',
            ], 422);
        }

        // Sécurité stricte 3 : le Chef de zone doit réellement être rattaché à la zone sélectionnée
        if ((int) $chefZone->zone_id !== (int) $zone->id) {
            return response()->json([
                'success' => false,
                'code' => 'CHEF_DE_ZONE_WRONG_ZONE',
                'message' => 'Ce Chef de zone n\'est pas rattaché à la zone sélectionnée.',
            ], 422);
        }

        // Affectation secondaire facultative d'un Agent mobilier (ne remplace jamais le Chef de zone)
        if (! empty($validated['target_agent_id'])) {
            $agent = User::with('roles')->findOrFail($validated['target_agent_id']);
            if (! $agent->hasRole('Agent mobilier')) {
                return response()->json([
                    'success' => false,
                    'code' => 'INVALID_SECONDARY_AGENT_ROLE',
                    'message' => 'L\'agent secondaire facultatif doit posséder le rôle Agent mobilier.',
                ], 422);
            }
            if (! $agent->isActif()) {
                return response()->json([
                    'success' => false,
                    'message' => 'L\'agent sélectionné n\'est pas actif.',
                ], 422);
            }
        }

        $ancienZoneId = $visite->zone_id ? (int) $visite->zone_id : null;
        $ancienChefZoneId = $visite->chef_zone_id ? (int) $visite->chef_zone_id : null;
        $ancienChefZoneNom = $visite->chefDeZone?->full_name;
        $ancienAgentId = $visite->target_agent_id ? (int) $visite->target_agent_id : null;

        $isReassignment = $ancienChefZoneId !== null && $ancienChefZoneId !== (int) $chefZone->id;
        $shouldNotifyChef = $ancienChefZoneId !== (int) $chefZone->id || $ancienZoneId !== (int) $zone->id;

        $notificationSent = false;

        DB::transaction(function () use (
            $visite,
            $zone,
            $chefZone,
            $actor,
            $validated,
            $ancienZoneId,
            $ancienChefZoneId,
            $ancienChefZoneNom,
            $ancienAgentId,
            $isReassignment,
            $shouldNotifyChef,
            $reminderService,
            &$notificationSent
        ) {
            $updatePayload = [
                'zone_id' => $zone->id,
                'chef_zone_id' => $chefZone->id,
                'assigned_by_id' => $actor->id,
                'assigned_at' => now(),
            ];

            if (array_key_exists('target_agent_id', $validated)) {
                $updatePayload['target_agent_id'] = $validated['target_agent_id'];
            }

            $visite->update($updatePayload);

            if ($ancienChefZoneId !== (int) $chefZone->id) {
                $reminderService->syncForAssignmentChange($visite);
            }

            AuditService::log(
                $isReassignment ? 'reaffectation_chef_zone_visite' : 'assignation_zone_visite',
                $visite,
                [
                    'ancien_zone_id' => $ancienZoneId,
                    'zone_id' => $zone->id,
                    'zone_nom' => $zone->nom,
                    'ancien_chef_zone_id' => $ancienChefZoneId,
                    'ancien_chef_zone_nom' => $ancienChefZoneNom,
                    'chef_zone_id' => $chefZone->id,
                    'chef_zone_nom' => $chefZone->full_name ?: $chefZone->email,
                    'assigned_by_id' => $actor->id,
                    'assigned_by_nom' => $actor->full_name ?: $actor->email,
                    'assigned_at' => $visite->assigned_at?->toIso8601String(),
                    'ancien_agent_id' => $ancienAgentId,
                    'target_agent_id' => $visite->target_agent_id,
                    'est_reaffectation' => $isReassignment,
                ]
            );

            if ($shouldNotifyChef) {
                $reference = 'VIS-' . str_pad((string) $visite->id, 5, '0', STR_PAD_LEFT);
                $prop = $visite->propriete;

                $typeLabel = match ($prop?->type) {
                    'parcelle' => 'Parcelle',
                    'chambre' => 'Chambre',
                    default => 'Maison',
                };
                $txLabel = ($prop?->transaction_type === 'vente') ? 'en vente' : 'en location';
                $bienConcerne = "{$typeLabel} {$txLabel}";

                $localisationParts = array_values(array_filter([
                    $prop?->quartier,
                    $prop?->commune,
                ]));
                $localisation = ! empty($localisationParts)
                    ? implode(', ', $localisationParts)
                    : $zone->commune;

                $dateFormatee = $visite->scheduled_date
                    ? $visite->scheduled_date->format('d/m/Y à H\hi')
                    : 'Date à confirmer';

                $chefNom = $chefZone->full_name ?: $chefZone->email;
                $adminLabel = $actor->isSuperAdminPrincipal() || $actor->isSuperAdminTechnique()
                    ? 'le Super Administrateur'
                    : ($actor->full_name ?: 'l\'administrateur');

                $message = "Bonjour {$chefNom},\n\n"
                    . "Une nouvelle demande de visite physique vous a été attribuée par {$adminLabel}.\n\n"
                    . "Informations de la demande :\n"
                    . "- Référence de la visite : {$reference}\n"
                    . "- Bien concerné : {$bienConcerne}\n"
                    . "- Localisation : {$localisation}\n"
                    . "- Date souhaitée : {$dateFormatee}\n"
                    . "- Zone géographique : {$zone->nom}\n\n"
                    . 'Veuillez consulter votre espace pour prendre connaissance de cette demande et assurer son suivi.';

                NotificationInterne::create([
                    'user_id' => $chefZone->id,
                    'type' => 'visite_assignee_chef_zone',
                    'titre' => 'Nouvelle demande de visite physique à prendre en charge',
                    'message' => $message,
                    'data' => [
                        'visite_id' => $visite->id,
                        'reference_visite' => $reference,
                        'property_id' => $visite->property_id,
                        'bien_concerne' => $bienConcerne,
                        'localisation' => $localisation,
                        'scheduled_date' => $visite->scheduled_date?->toIso8601String(),
                        'date_souhaitee_formatee' => $dateFormatee,
                        'zone_id' => $zone->id,
                        'zone_nom' => $zone->nom,
                        'assigned_by_id' => $actor->id,
                        'assigned_by_nom' => $actor->full_name ?: $actor->email,
                        'action_label' => 'Consulter la demande',
                        'action_url' => "/admin?tab=visites&visiteId={$visite->id}",
                        'is_reassignment' => $isReassignment,
                    ],
                    'lu' => false,
                ]);

                $notificationSent = true;
            }
        });

        $chefNom = $chefZone->full_name ?: $chefZone->email;

        return response()->json([
            'success' => true,
            'notification_sent' => $notificationSent,
            'message' => $isReassignment
                ? "La visite a été réaffectée à {$chefNom} ({$zone->nom}) et une notification lui a été envoyée."
                : "La visite a été affectée à {$chefNom} ({$zone->nom})" . ($notificationSent ? ' et une notification lui a été envoyée.' : '.'),
            'data' => new VisiteClientResource($visite->fresh(['client', 'propriete.zone', 'propriete.media', 'agentAssigne', 'chefDeZone', 'assignedBy', 'zone'])),
        ]);
    }

    protected function computeStats(Builder $scopedQuery): array
    {
        $counts = $scopedQuery->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $enAttente = (int) ($counts['pending'] ?? 0);
        $programmees = (int) ($counts['confirmed'] ?? 0);
        $effectuees = (int) ($counts['completed'] ?? 0);
        $annulees = (int) ($counts['cancelled'] ?? 0);

        return [
            'total_visites' => $enAttente + $programmees + $effectuees + $annulees,
            'en_attente' => $enAttente,
            'programmees' => $programmees,
            'effectuees' => $effectuees,
            'annulees' => $annulees,
        ];
    }

    protected function canAccessVisite(User $user, Visite_client $visite): bool
    {
        return $visite->isAccessibleByAdminUser($user);
    }
}
