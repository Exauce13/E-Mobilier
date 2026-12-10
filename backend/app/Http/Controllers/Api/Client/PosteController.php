<?php

namespace App\Http\Controllers\Api\Client;

use App\Events\PropertySubmittedForSupervision;
use App\Http\Controllers\Controller;
use App\Http\Requests\PosteRequest;
use App\Http\Requests\UpdatePosteRequest;
use App\Models\Paiement;
use App\Models\Paiement_vue;
use App\Models\PropertyModerationHistory;
use App\Models\Proprietes;
use App\Models\Proprietes_document;
use App\Models\Proprietes_media;
use App\Models\User;
use App\Models\Visite_client;
use App\Models\Zone;
use App\Services\AuditService;
use App\Services\KkiapayService;
use App\Services\PlatformSettingsService;
use App\Services\SuperAdminSupervisionNotificationService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;


use OpenApi\Attributes as OA;class PosteController extends Controller
{
    protected KkiapayService $kkiapayService;
    protected PlatformSettingsService $settings;

    public function __construct(KkiapayService $kkiapayService, PlatformSettingsService $settings)
    {
        $this->kkiapayService = $kkiapayService;
        $this->settings = $settings;
    }

    /**
     * Liste les différents postes créés par l'utilisateur connecté.
     */
    #[OA\Get(
        path: "/api/mes-proprietes",
        summary: "Mes proprietes (/api/mes-proprietes)",
        tags: ["Propriétés"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function mesProprietes(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Utilisateur non authentifié.',
            ], 401);
        }

        $query = Proprietes::where('user_id', $user->id)
            ->with(['media', 'documents', 'paiements', 'rejectedBy:id,name,prenom', 'moderationHistories.actor:id,name,prenom'])
            ->latest();

        // Filtre optionnel par statut (pending, published, sold_rented, etc.)
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        // Filtre optionnel par type de bien (parcelle, maison, chambre)
        if ($request->filled('type') || $request->filled('property_type')) {
            $query->where('type', $request->input('type', $request->input('property_type')));
        }

        // Filtre optionnel par type de transaction (vente, location)
        if ($request->filled('transaction_type')) {
            $query->where('transaction_type', $request->input('transaction_type'));
        }

        // Recherche libre dans les biens de l'utilisateur connecté
        if ($request->filled('search')) {
            $term = '%' . trim((string) $request->input('search')) . '%';
            $like = DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(function ($q) use ($term, $like) {
                $q->where('commune', $like, $term)
                    ->orWhere('arrondissement', $like, $term)
                    ->orWhere('quartier', $like, $term)
                    ->orWhere('type', $like, $term)
                    ->orWhere('description', $like, $term);
            });
        }

        $perPage = min(50, max(1, (int) $request->input('per_page', 12)));
        $proprietes = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'message' => 'Vos annonces ont été récupérées avec succès.',
            'data' => $proprietes,
        ], 200);
    }

    /**
     * Fil d'actualité des biens immobiliers publiés.
     * Accessible aux clients et visiteurs avec défilement et filtres de recherche.
     * Pour les utilisateurs n'ayant pas débloqué le bien (50 FCFA), les coordonnées et documents sont masqués.
     */
    #[OA\Get(
        path: "/api/fil-actualite",
        summary: "Fil actualite (/api/fil-actualite)",
        tags: ["Propriétés"],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
        ]
    )]
    #[OA\Get(
        path: "/api/proprietes",
        summary: "Fil actualite (/api/proprietes)",
        tags: ["Propriétés"],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
        ]
    )]
    public function filActualite(Request $request): JsonResponse
    {
        $user = $request->user('sanctum') ?? $request->user();

        $query = Proprietes::with(['media', 'documents', 'user:id,name,prenom,telephone,email'])
            ->where('status', 'published');

        // Filtre par type de bien (parcelle, maison, chambre)
        if ($request->filled('type') || $request->filled('property_type')) {
            $query->where('type', $request->input('type', $request->input('property_type')));
        }

        // Filtre par type d'opération (location, vente)
        if ($request->filled('transaction_type')) {
            $query->where('transaction_type', $request->input('transaction_type'));
        }

        $like = DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';

        // Filtres géographiques
        if ($request->filled('commune')) {
            $query->where('commune', $like, '%' . $request->input('commune') . '%');
        }
        if ($request->filled('arrondissement')) {
            $query->where('arrondissement', $like, '%' . $request->input('arrondissement') . '%');
        }
        if ($request->filled('quartier')) {
            $query->where('quartier', $like, '%' . $request->input('quartier') . '%');
        }

        // Filtres de budget
        if ($request->filled('prix_min')) {
            $query->where('prix', '>=', (float) $request->input('prix_min'));
        }
        if ($request->filled('prix_max')) {
            $query->where('prix', '<=', (float) $request->input('prix_max'));
        }

        // Filtre par surface minimale
        if ($request->filled('surface_min')) {
            $query->where('surface', '>=', (float) $request->input('surface_min'));
        }

        // Filtre par nombre de chambres
        if ($request->filled('nombres_chambres')) {
            $query->where('nombres_chambres', '>=', (int) $request->input('nombres_chambres'));
        }

        // Filtre négociable uniquement
        if ($request->filled('is_negotiable')) {
            $negotiable = filter_var($request->input('is_negotiable'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($negotiable !== null) {
                $query->where('is_negotiable', $negotiable);
            }
        }

        // Filtres commodités, accessibilité & modalités location/parcelle
        if ($request->filled('eau_courant')) {
            $query->where('eau_courant', $like, '%' . $request->input('eau_courant') . '%');
        }
        if ($request->filled('accessibilite')) {
            $query->where('accessibilite', $like, '%' . $request->input('accessibilite') . '%');
        }
        if ($request->filled('rental_period')) {
            $query->where('rental_period', $request->input('rental_period'));
        }
        if ($request->filled('parcelle_usage')) {
            $query->where('parcelle_usage', $like, '%' . $request->input('parcelle_usage') . '%');
        }

        // Recherche multi-critères globale
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search, $like) {
                $q->where('commune', $like, "%{$search}%")
                    ->orWhere('arrondissement', $like, "%{$search}%")
                    ->orWhere('quartier', $like, "%{$search}%")
                    ->orWhere('description', $like, "%{$search}%")
                    ->orWhere('accessibilite', $like, "%{$search}%")
                    ->orWhere('eau_courant', $like, "%{$search}%")
                    ->orWhere('parcelle_usage', $like, "%{$search}%")
                    ->orWhere('rental_conditions', $like, "%{$search}%");
            });
        }

        // Tri des résultats
        match ($request->input('sort', 'recent')) {
            'prix_asc' => $query->orderBy('prix', 'asc'),
            'prix_desc' => $query->orderBy('prix', 'desc'),
            'surface_desc' => $query->orderBy('surface', 'desc'),
            default => $query->latest(),
        };

        $perPage = (int) $request->input('per_page', 15);
        $paginated = $query->paginate($perPage);

        // Transformation avec masquage des détails si non débloqué
        $paginated->getCollection()->transform(function ($propriete) use ($user) {
            return $this->formatPropertyForUser($propriete, $user);
        });

        return response()->json([
            'success' => true,
            'message' => 'Fil d\'actualité des biens immobiliers récupéré avec succès.',
            'data' => $paginated,
        ], 200);
    }

    /**
     * Alias standard REST pour le fil d'actualité.
     */
    public function index(Request $request): JsonResponse
    {
        return $this->filActualite($request);
    }

    /**
     * Affiche les détails d'un poste spécifique.
     * Si l'utilisateur n'a pas encore payé les 50 FCFA (et n'est ni propriétaire ni admin),
     * les coordonnées exactes et documents sont masqués.
     */
    #[OA\Get(
        path: "/api/proprietes/{id}",
        summary: "Show (/api/proprietes/{id})",
        tags: ["Propriétés"],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
        ]
    )]
    public function show(Request $request, int|string $id): JsonResponse
    {
        $user = $request->user('sanctum') ?? $request->user();

        $propriete = Proprietes::with(['media', 'documents', 'paiements', 'user'])
            ->find($id);

        if (! $propriete) {
            return response()->json([
                'success' => false,
                'message' => 'Propriété introuvable.',
            ], 404);
        }

        // Vérifier l'autorisation via ProprietePolicy
        if (! Gate::forUser($user)->allows('view', $propriete)) {
            return response()->json([
                'success' => false,
                'message' => "Vous n'avez pas l'autorisation d'accéder à cette annonce.",
            ], 403);
        }

        if ($user && ((int) $propriete->user_id === (int) $user->id || $user->isAnyAdmin())) {
            $propriete->load(['rejectedBy:id,name,prenom', 'moderationHistories.actor:id,name,prenom']);
        }

        return response()->json([
            'success' => true,
            'data' => $this->formatPropertyForUser($propriete, $user),
        ], 200);
    }

    /**
     * Débloque les coordonnées et détails masqués d'un bien immobilier moyennant 50 FCFA.
     * Si le client a déjà payé pour ce même bien, il ne repaye plus.
     */
    #[OA\Post(
        path: "/api/proprietes/{id}/debloquer",
        summary: "Debloquer details (/api/proprietes/{id}/debloquer)",
        tags: ["Propriétés"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    #[OA\Post(
        path: "/api/proprietes/{id}/payer-vue",
        summary: "Debloquer details (/api/proprietes/{id}/payer-vue)",
        tags: ["Propriétés"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function debloquerDetails(Request $request, int|string $id): JsonResponse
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

        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Utilisateur non authentifié.',
            ], 401);
        }

        $propriete = Proprietes::with(['media', 'documents', 'user'])->find($id);

        if (! $propriete) {
            return response()->json([
                'success' => false,
                'message' => 'Propriété introuvable.',
            ], 404);
        }

        // Le propriétaire et l'administrateur ont déjà un accès complet gratuit
        if ($propriete->user_id === $user->id || $user->isAnyAdmin()) {
            return response()->json([
                'success' => true,
                'message' => 'Vous disposez d\'un accès complet à cette annonce.',
                'already_unlocked' => true,
                'data' => $this->formatPropertyForUser($propriete, $user),
            ], 200);
        }

        // Vérification si déjà débloqué par ce client
        $alreadyUnlocked = Paiement_vue::where('client_id', $user->id)
            ->where('property_id', $propriete->id)
            ->exists();

        if ($alreadyUnlocked) {
            return response()->json([
                'success' => true,
                'message' => 'Vous avez déjà débloqué les coordonnées de ce bien. Aucun paiement supplémentaire n\'est requis.',
                'already_unlocked' => true,
                'data' => $this->formatPropertyForUser($propriete, $user),
            ], 200);
        }

        // Montant dynamique du déblocage de vue (centralisé en BDD)
        $fraisDeblocage = (int) $this->settings->getTarifs()['deblocage_coordonnees'];
        $paymentReference = trim((string) ($request->input('payment_reference') ?: $request->input('reference') ?: ''));
        $transactionId = trim((string) ($request->input('kkiapay_transaction_id') ?: $request->input('transaction_id') ?: ''));

        if ($paymentReference === '' && $transactionId === '') {
            return response()->json([
                'success' => false,
                'message' => "Le paiement vérifié des frais de {$fraisDeblocage} FCFA via Kkiapay est obligatoire.",
            ], 402);
        }

        // Vérifier d'abord si le paiement est déjà confirmé côté serveur, sinon réconcilier S2S auprès de Kkiapay
        $verifiedPayment = null;
        if ($paymentReference !== '') {
            $verifiedPayment = Paiement::where('transaction_reference', $paymentReference)
                ->where('user_id', $user->id)
                ->first();
        }
        if (! $verifiedPayment && $transactionId !== '') {
            $verifiedPayment = Paiement::where('gateway_transaction_id', $transactionId)
                ->orWhere('transaction_reference', $transactionId)
                ->first();
        }

        if (! $verifiedPayment || $verifiedPayment->status !== 'successful') {
            if ($transactionId === '') {
                return response()->json([
                    'success' => false,
                    'message' => "Le paiement de {$fraisDeblocage} FCFA n'est pas encore confirmé par Kkiapay.",
                ], 402);
            }

            $reconcile = app(\App\Http\Controllers\Api\Finance\PaymentController::class)->reconcilePayment(
                app(\App\Services\Gateways\PaymentGatewayManager::class)->gateway(),
                $transactionId,
                ['reference' => $paymentReference ?: null],
                $request->ip(),
                $user,
                false
            );

            if (empty($reconcile['success']) || empty($reconcile['paiement'])) {
                return response()->json([
                    'success' => false,
                    'message' => "Échec de validation du paiement de {$fraisDeblocage} FCFA via Kkiapay : " . ($reconcile['message'] ?? 'Paiement non confirmé.'),
                ], $reconcile['status_code'] ?? 422);
            }

            $verifiedPayment = $reconcile['paiement'];
        }

        try {
            $consumeError = DB::transaction(function () use ($user, $propriete, $fraisDeblocage, $verifiedPayment) {
                $lockedPayment = Paiement::where('id', $verifiedPayment->id)->lockForUpdate()->first();

                if (! $lockedPayment || $lockedPayment->status !== 'successful') {
                    return ['status' => 402, 'message' => 'Paiement non confirmé côté serveur.'];
                }
                if ($lockedPayment->user_id !== $user->id) {
                    return ['status' => 403, 'message' => 'Ce paiement appartient à un autre utilisateur.'];
                }
                if ((int) round((float) $lockedPayment->amount) < $fraisDeblocage) {
                    return ['status' => 422, 'message' => 'Montant payé insuffisant pour débloquer ce bien.'];
                }
                if ($lockedPayment->related_entity_id !== null && (int) $lockedPayment->related_entity_id !== (int) $propriete->id) {
                    return ['status' => 409, 'message' => 'Cette transaction Kkiapay a déjà été utilisée pour un autre bien.'];
                }
                if ($lockedPayment->payment_type !== 'view_details' && $lockedPayment->payment_type !== 'visit_fee') {
                    return ['status' => 422, 'message' => 'Ce paiement ne correspond pas à un déblocage de coordonnées.'];
                }

                // 1. Enregistrement idempotent dans la table paiement_vues
                Paiement_vue::firstOrCreate(
                    [
                        'client_id' => $user->id,
                        'property_id' => $propriete->id,
                    ],
                    [
                        'amount_paid' => $fraisDeblocage,
                    ]
                );

                // 2. Liaison atomique du paiement confirmé à cette propriété
                $lockedPayment->update([
                    'property_id' => $propriete->id,
                    'related_entity_id' => $propriete->id,
                    'payment_type' => 'view_details',
                ]);

                return null;
            });

            if ($consumeError !== null) {
                return response()->json([
                    'success' => false,
                    'message' => $consumeError['message'],
                ], $consumeError['status']);
            }

            return response()->json([
                'success' => true,
                'message' => "Coordonnées et détails complets du bien débloqués avec succès pour {$fraisDeblocage} FCFA.",
                'already_unlocked' => false,
                'data' => $this->formatPropertyForUser($propriete->fresh(['media', 'documents', 'user']), $user),
            ], 200);
        } catch (Exception $e) {
            Log::error('Erreur lors du déblocage de la vue du bien : ' . $e->getMessage(), [
                'user_id' => $user->id,
                'property_id' => $propriete->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Une erreur est survenue lors du déblocage du bien.',
            ], 500);
        }
    }

    /**
     * Formate une propriété pour l'utilisateur en appliquant strictement :
     * 1. Verrou 50 F : avant paiement, seul l'aperçu public minimal est exposé.
     * 2. Monopole E-Mobilier : même après paiement des 50 F, les coordonnées directes
     *    du propriétaire/agent ne sont JAMAIS exposées aux clients (visite encadrée 500 F obligatoire).
     */
    protected function formatPropertyForUser(Proprietes $propriete, ?User $user): array
    {
        $isOwner = $user && $propriete->user_id === $user->id;
        $isAdmin = $user && $user->isAnyAdmin();
        $canSeeOwnerContact = $isOwner || ($user && $user->isSuperAdminPrincipal());
        $paymentsEnabled = (bool) config('payments.enabled', false);
        $hasPaidView = $user ? Paiement_vue::where('client_id', $user->id)
            ->where('property_id', $propriete->id)
            ->exists() : false;

        // Lorsque PAYMENTS_ENABLED=false, l'utilisateur ne doit pas être bloqué par le paywall 50 F
        // pour consulter la fiche détaillée (sans simuler aucun paiement ni exposer les contacts directs).
        $isUnlocked = $isOwner || $isAdmin || $hasPaidView || ! $paymentsEnabled;

        $tarifs = $this->settings->getTarifs();
        $unlockFee = $paymentsEnabled ? $tarifs['deblocage_coordonnees'] : 0;
        $visitFee = $paymentsEnabled ? $tarifs['visite'] : 0;

        $userVisit = ($user && ! $isOwner)
            ? Visite_client::findForUserAndProperty((int) $user->id, (int) $propriete->id)
            : null;

        $data = $propriete->toArray();
        if (! $isOwner && ! $isAdmin) {
            unset(
                $data['motif_rejet'],
                $data['rejected_at'],
                $data['rejected_by'],
                $data['resubmitted_at'],
                $data['moderation_histories'],
                $data['rejected_by_user']
            );
        }
        $data['is_unlocked'] = $isUnlocked;
        $data['payments_enabled'] = $paymentsEnabled;
        $data['unlock_fee'] = $unlockFee;
        $data['visit_fee'] = $visitFee;
        $data['has_existing_visit'] = $userVisit !== null;
        $data['user_visit'] = $userVisit ? [
            'id' => $userVisit->id,
            'status' => $userVisit->status,
            'scheduled_date' => $userVisit->scheduled_date,
            'is_fee_paid' => (bool) $userVisit->is_fee_paid,
            'instructions_itineraire' => $userVisit->instructions_itineraire,
            'compte_rendu' => $userVisit->compte_rendu,
            'created_at' => $userVisit->created_at,
        ] : null;

        if (! $isUnlocked) {
            // Verrouillage strict avant paiement des frais de déblocage (50 FCFA)
            $data['location_details'] = "Informations détaillées et repères masqués. Débloquez la fiche complète pour {$unlockFee} FCFA.";
            $data['description'] = null;
            $data['accessibilite'] = null;
            $data['eau_courant'] = null;
            $data['documents'] = [];
            $data['user'] = null;

            // Ne conserver que la première photo de couverture pour l'aperçu catalogue
            if (! empty($data['media']) && is_array($data['media'])) {
                $coverPhoto = collect($data['media'])->first(fn ($m) => ($m['media_type'] ?? '') !== 'video');
                $data['media'] = $coverPhoto ? [$coverPhoto] : [];
            }
        } elseif (! $canSeeOwnerContact) {
            // Monopole strict E-Mobilier : même après déblocage 50 F, zéro contact direct propriétaire/agent
            $data['user'] = null;
        }

        // Sécurisation des documents administratifs : seuls l'auteur et les modérateurs habilités
        // peuvent recevoir les métadonnées complètes et URLs de téléchargement.
        // Les visiteurs / clients tiers voient uniquement les types de documents fournis.
        $canViewRawDocuments = $user !== null && Gate::forUser($user)->allows('viewDocuments', $propriete);
        if (! $canViewRawDocuments && $isUnlocked) {
            $data['documents'] = $propriete->documents->map(fn ($doc) => [
                'id' => $doc->id,
                'document_type' => $doc->document_type,
                'document_label' => $doc->document_label,
                'status' => 'Fourni',
                'is_provided' => true,
            ])->values()->all();
        }

        return $data;
    }

    /**
     * Publie une nouvelle propriété avec souscription Kkiapay selon le rôle :
     * - Seules les maisons et chambres peuvent être louées (une parcelle ne se loue pas).
     * - Pour la location : les documents ne sont pas nécessaires.
     * - Pour la vente de maison ou parcelle : au moins un document justificatif (max 12 Mo) est obligatoire.
     * - Avance_mois : existe seulement en cas de location (en vente, il vaut 0).
     * - Frais de souscription Kkiapay :
     *     * Client : 500 FCFA (owner_post_submission)
     *     * Agent immobilier : 100 FCFA (agent_post)
     *     * Admin : 0 FCFA
     */
    #[OA\Post(
        path: "/api/poste-proprietes",
        summary: "Poste proprietes (/api/poste-proprietes)",
        tags: ["Propriétés"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    #[OA\Post(
        path: "/api/proprietes",
        summary: "Poste proprietes (/api/proprietes)",
        tags: ["Propriétés"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function posteProprietes(PosteRequest $postrequest): JsonResponse
    {
        $user = $postrequest->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Utilisateur non authentifié.',
            ], 401);
        }

        if (! Gate::forUser($user)->allows('create', Proprietes::class)) {
            return response()->json([
                'success' => false,
                'message' => "Vous n'êtes pas autorisé à faire de postes.",
            ], 403);
        }

        $type = $postrequest->input('type');
        $transactionType = $postrequest->input('transaction_type');

        // Règle 1 : L'avance de loyer (en mois, 1 à 12) et les modalités locatives existent uniquement en location
        $avanceMois = ($transactionType === 'location') ? (int) ($postrequest->input('avance_mois') ?? 0) : 0;
        $rentalPeriod = ($transactionType === 'location') ? ($postrequest->input('rental_period') ?: 'mensuel') : null;
        $rentalDurationMin = ($transactionType === 'location' && $postrequest->filled('rental_duration_min'))
            ? (int) $postrequest->input('rental_duration_min')
            : null;
        $rentalConditions = ($transactionType === 'location') ? $postrequest->input('rental_conditions') : null;
        $parcelleUsage = $postrequest->input('parcelle_usage');

        // Règle 2 : Nombre de chambres (0 pour une parcelle)
        $nombresChambres = ($type === 'parcelle') ? 0 : (int) $postrequest->input('nombres_chambres', 0);

        // Règle 4 : Calcul dynamique des frais de souscription selon le rôle (centralisés en BDD)
        // Lorsque PAYMENTS_ENABLED=false, aucune transaction financière n'est exigée ni simulée.
        $paymentsEnabled = (bool) config('payments.enabled', false);
        $tarifs = $this->settings->getTarifs();
        if (! $paymentsEnabled) {
            $fraisSouscription = 0;
            $paymentType = $user->hasRole('Agent mobilier') ? 'agent_post' : 'owner_post_submission';
        } elseif ($user->hasRole('Agent mobilier')) {
            $fraisSouscription = $tarifs['post_agent'];
            $paymentType = 'agent_post';
        } elseif ($user->hasRole('Client')) {
            $fraisSouscription = $tarifs['post_client'];
            $paymentType = 'owner_post_submission';
        } else {
            // Admin ou dispensé
            $fraisSouscription = 0;
            $paymentType = 'agent_post';
        }

        // Vérification stricte du paiement serveur-à-serveur Kkiapay (AUCUN contournement autorisé)
        $verifiedPaymentId = null;
        if ($fraisSouscription > 0) {
            $paymentReference = trim((string) (
                $postrequest->input('payment_reference')
                ?: $postrequest->input('reference')
                ?: ''
            ));
            $kkiapayTransactionId = trim((string) (
                $postrequest->input('kkiapay_transaction_id')
                ?: $postrequest->input('transaction_id')
                ?: $postrequest->input('transaction_reference')
                ?: ''
            ));

            if ($paymentReference === '' && $kkiapayTransactionId === '') {
                return response()->json([
                    'success' => false,
                    'message' => "Le paiement confirmé des frais de souscription de {$fraisSouscription} FCFA via Kkiapay est obligatoire avant toute publication.",
                    'kkiapay' => $this->kkiapayService->getWidgetConfig(
                        $fraisSouscription,
                        "Frais de publication ({$fraisSouscription} FCFA) - E-Mobilier"
                    ),
                ], 402);
            }

            // Rechercher un paiement déjà vérifié/initié en base par référence interne ou gateway_transaction_id
            $candidatePayment = null;
            if ($paymentReference !== '') {
                $candidatePayment = Paiement::where('transaction_reference', $paymentReference)->first();
            }
            if (! $candidatePayment && $kkiapayTransactionId !== '') {
                $candidatePayment = Paiement::where('gateway_transaction_id', $kkiapayTransactionId)
                    ->orWhere('transaction_reference', $kkiapayTransactionId)
                    ->first();
            }

            // Si pas encore confirmé côté serveur, exécuter la réconciliation serveur-à-serveur Kkiapay
            if (! $candidatePayment || $candidatePayment->status !== 'successful') {
                if ($kkiapayTransactionId === '') {
                    return response()->json([
                        'success' => false,
                        'message' => "Le paiement de {$fraisSouscription} FCFA n'est pas encore confirmé par Kkiapay.",
                    ], 402);
                }

                $reconcile = app(\App\Http\Controllers\Api\Finance\PaymentController::class)->reconcilePayment(
                    app(\App\Services\Gateways\PaymentGatewayManager::class)->gateway(),
                    $kkiapayTransactionId,
                    ['reference' => $paymentReference ?: null],
                    $postrequest->ip(),
                    $user,
                    false
                );

                if (empty($reconcile['success']) || empty($reconcile['paiement'])) {
                    return response()->json([
                        'success' => false,
                        'message' => $reconcile['message'] ?? 'Échec de vérification du paiement auprès de Kkiapay.',
                        'code' => $reconcile['code'] ?? 'PAYMENT_UNVERIFIED',
                        'kkiapay' => $this->kkiapayService->getWidgetConfig(
                            $fraisSouscription,
                            "Frais de publication ({$fraisSouscription} FCFA) - E-Mobilier"
                        ),
                    ], $reconcile['status_code'] ?? 422);
                }

                $candidatePayment = $reconcile['paiement'];
            }

            $verifiedPaymentId = $candidatePayment->id;
        }

        DB::beginTransaction();

        try {
            $lockedPaiement = null;
            if ($fraisSouscription > 0) {
                $lockedPaiement = Paiement::where('id', $verifiedPaymentId)->lockForUpdate()->first();

                if (! $lockedPaiement || $lockedPaiement->status !== 'successful') {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'Paiement non confirmé par le serveur. Publication refusée.',
                    ], 402);
                }

                if ($lockedPaiement->user_id !== $user->id) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'Ce paiement appartient à un autre utilisateur.',
                    ], 403);
                }

                if ($lockedPaiement->property_id !== null || $lockedPaiement->related_entity_id !== null) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'Cette transaction Kkiapay a déjà été utilisée pour valider une autre publication.',
                    ], 422);
                }

                if (! in_array($lockedPaiement->payment_type, ['agent_post', 'owner_post_submission'], true) && $lockedPaiement->payment_type !== 'visit_fee') {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'Ce paiement ne correspond pas à des frais de publication.',
                    ], 422);
                }

                if ((int) round((float) $lockedPaiement->amount) !== (int) $fraisSouscription) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => "Montant payé (" . (int) round((float) $lockedPaiement->amount) . " FCFA) différent des frais de publication requis ({$fraisSouscription} FCFA).",
                    ], 422);
                }
            }

            // Résolution de la zone de rattachement et traçabilité auteur/rôle
            $authorRole = $user->primaryRoleName();
            $communeClean = trim((string) $postrequest->input('commune'));
            $zoneId = null;
            if ($user->isResponsableZone() && $user->zone_id) {
                $zoneId = $user->zone_id;
            } elseif ($postrequest->filled('zone_id')) {
                $zoneId = (int) $postrequest->input('zone_id');
            } else {
                $zoneId = Zone::whereRaw('LOWER(commune) = ?', [mb_strtolower($communeClean)])->value('id');
            }

            // Toute nouvelle publication (quel que soit le rôle de l'auteur) est soumise en attente de vérification
            // afin que le Super Administrateur conserve le pouvoir de décision avant mise en ligne publique.
            $initialStatus = 'pending';
            $publishedAt = null;

            // 1. Création de la propriété
            $propriete = Proprietes::create([
                'user_id' => $user->id,
                'author_role' => $authorRole,
                'zone_id' => $zoneId,
                'type' => $type,
                'transaction_type' => $transactionType,
                'commune' => $communeClean,
                'arrondissement' => trim((string) $postrequest->input('arrondissement')),
                'quartier' => trim((string) $postrequest->input('quartier')),
                'location_details' => $postrequest->input('location_details'),
                'accessibilite' => $postrequest->input('accessibilite'),
                'eau_courant' => $postrequest->input('eau_courant'),
                'surface' => ($type === 'chambre' && $transactionType === 'location')
                    ? ($postrequest->filled('surface') ? $postrequest->input('surface') : null)
                    : $postrequest->input('surface'),
                'nombres_chambres' => $nombresChambres,
                'avance_mois' => $avanceMois,
                'rental_period' => $rentalPeriod,
                'rental_duration_min' => $rentalDurationMin,
                'rental_conditions' => $rentalConditions,
                'parcelle_usage' => $parcelleUsage,
                'prix' => $postrequest->input('prix'),
                'is_negotiable' => filter_var($postrequest->input('is_negotiable', false), FILTER_VALIDATE_BOOLEAN),
                'description' => $postrequest->input('description'),
                'status' => $initialStatus,
                'published_at' => $publishedAt,
            ]);

            // 2. Traitement et stockage des médias (photos & vidéos)
            $this->storePropertyMedia($propriete, $postrequest);

            // 3. Traitement et stockage des documents (convention_vente, permis_habiter, attestation_recasement, titre_foncier, plan_cadastral)
            $this->storePropertyDocuments($propriete, $postrequest);

            // 4. Liaison atomique du paiement confirmé à la propriété créée
            $paiement = null;
            if ($lockedPaiement) {
                $lockedPaiement->update([
                    'property_id' => $propriete->id,
                    'related_entity_id' => $propriete->id,
                    'payment_type' => $paymentType,
                ]);
                $paiement = $lockedPaiement->fresh();
            }

            DB::commit();

            AuditService::log('propriete_publiee', $propriete, [
                'author_id' => $user->id,
                'author_role' => $authorRole,
                'type' => $propriete->type,
                'transaction_type' => $propriete->transaction_type,
                'zone_id' => $propriete->zone_id,
                'status' => $propriete->status,
                'published_at' => $propriete->published_at?->toIso8601String(),
            ], false, $user->id);

            // Notification automatique de supervision à tous les Super Administrateurs (après enregistrement réussi uniquement)
            PropertySubmittedForSupervision::dispatch($propriete);

            // Charger les relations pour la réponse
            $propriete->load(['media', 'documents', 'paiements', 'zone']);

            return response()->json([
                'success' => true,
                'message' => 'Propriété enregistrée avec succès.' . ($paiement ? " Frais de souscription de {$fraisSouscription} FCFA validés via Kkiapay." : ''),
                'data' => [
                    'propriete' => $propriete,
                    'souscription' => $paiement ? [
                        'montant' => $fraisSouscription,
                        'passerelle' => 'kkiapay',
                        'type' => $paymentType,
                        'reference' => $paiement->transaction_reference,
                        'gateway_transaction_id' => $paiement->gateway_transaction_id,
                        'status' => $paiement->status,
                    ] : null,
                ],
            ], 201);
        } catch (Exception $e) {
            DB::rollBack();

            Log::error('Erreur lors de la publication de la propriété : ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => "Une erreur est survenue lors de l'enregistrement de la propriété.",
            ], 500);
        }
    }

    /**
     * Modifie un poste existant appartenant à l'utilisateur (ou modifiable par un Admin).
     */
    #[OA\Put(
        path: "/api/proprietes/{id}",
        summary: "Update (/api/proprietes/{id})",
        tags: ["Propriétés"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function update(UpdatePosteRequest $request, int|string $id): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Utilisateur non authentifié.',
            ], 401);
        }

        $propriete = Proprietes::find($id);

        if (! $propriete) {
            return response()->json([
                'success' => false,
                'message' => 'Propriété introuvable.',
            ], 404);
        }

        // Contrôle strict via ProprietePolicy (auteur ou Super Admin / Admin uniquement)
        if (! Gate::forUser($user)->allows('update', $propriete)) {
            return response()->json([
                'success' => false,
                'message' => "Vous n'êtes pas autorisé à modifier cette annonce.",
            ], 403);
        }

        $type = $request->input('type', $propriete->type);
        $transactionType = $request->input('transaction_type', $propriete->transaction_type);

        DB::beginTransaction();

        try {
            $dataToUpdate = [];

            $fields = [
                'commune',
                'arrondissement',
                'quartier',
                'location_details',
                'accessibilite',
                'eau_courant',
                'surface',
                'parcelle_usage',
                'prix',
                'description',
            ];

            // Seuls les rôles modérateurs habilités peuvent changer directement le statut de publication
            if (Gate::forUser($user)->allows('changeStatus', $propriete)) {
                $fields[] = 'status';
            }

            foreach ($fields as $field) {
                if ($request->has($field)) {
                    $value = $request->input($field);
                    if ($field === 'arrondissement' && $value !== null && $value !== '') {
                        $value = trim((string) $value);
                    } elseif ($field === 'quartier' && is_string($value)) {
                        $value = trim($value);
                    }
                    $dataToUpdate[$field] = $value;
                }
            }

            if (isset($dataToUpdate['status']) && $dataToUpdate['status'] === 'published' && ! $propriete->published_at) {
                $dataToUpdate['published_at'] = now();
            }

            if ($request->has('type')) {
                $dataToUpdate['type'] = $type;
                if ($type === 'parcelle') {
                    $dataToUpdate['nombres_chambres'] = 0;
                }
            }

            if ($request->has('transaction_type')) {
                $dataToUpdate['transaction_type'] = $transactionType;
                if ($transactionType === 'vente') {
                    $dataToUpdate['avance_mois'] = 0;
                    $dataToUpdate['rental_period'] = null;
                    $dataToUpdate['rental_duration_min'] = null;
                    $dataToUpdate['rental_conditions'] = null;
                } elseif (! $propriete->rental_period && ! $request->filled('rental_period')) {
                    $dataToUpdate['rental_period'] = 'mensuel';
                }
            }

            if ($request->has('nombres_chambres') && $type !== 'parcelle') {
                $dataToUpdate['nombres_chambres'] = (int) $request->input('nombres_chambres');
            }

            if ($transactionType === 'location') {
                if ($request->has('avance_mois')) {
                    $dataToUpdate['avance_mois'] = (int) $request->input('avance_mois');
                }
                if ($request->has('rental_period')) {
                    $dataToUpdate['rental_period'] = $request->input('rental_period') ?: 'mensuel';
                }
                if ($request->has('rental_duration_min')) {
                    $val = $request->input('rental_duration_min');
                    $dataToUpdate['rental_duration_min'] = ($val !== null && $val !== '') ? (int) $val : null;
                }
                if ($request->has('rental_conditions')) {
                    $dataToUpdate['rental_conditions'] = $request->input('rental_conditions');
                }
            }

            if ($request->has('is_negotiable')) {
                $dataToUpdate['is_negotiable'] = filter_var($request->input('is_negotiable'), FILTER_VALIDATE_BOOLEAN);
            }

            $wasRejected = $propriete->status === 'rejected';
            $shouldResubmit = $wasRejected && ! isset($dataToUpdate['status']);

            if ($shouldResubmit) {
                $dataToUpdate['status'] = 'pending';
                $dataToUpdate['motif_rejet'] = null;
                $dataToUpdate['resubmitted_at'] = now();
            }

            if (! empty($dataToUpdate)) {
                $propriete->update($dataToUpdate);
            }

            if ($shouldResubmit) {
                PropertyModerationHistory::create([
                    'propriete_id' => $propriete->id,
                    'actor_id' => $user->id,
                    'actor_role' => $user->primaryRoleName(),
                    'action' => 'resubmitted',
                    'previous_status' => 'rejected',
                    'new_status' => 'pending',
                    'motif' => null,
                ]);
            }

            // 1. Suppression facultative d'anciens médias
            if ($request->has('delete_media_ids')) {
                $mediaIds = (array) $request->input('delete_media_ids');
                $mediasToDelete = Proprietes_media::where('propriete_id', $propriete->id)
                    ->whereIn('id', $mediaIds)
                    ->get();

                foreach ($mediasToDelete as $media) {
                    $this->deletePhysicalFile($media->media_url);
                    $media->delete();
                }
            }

            // 2. Suppression facultative d'anciens documents (nettoyage sécurisé)
            if ($request->has('delete_document_ids')) {
                $docIds = (array) $request->input('delete_document_ids');
                $docsToDelete = Proprietes_document::where('propriete_id', $propriete->id)
                    ->whereIn('id', $docIds)
                    ->get();

                foreach ($docsToDelete as $doc) {
                    $filePath = $doc->file_path;
                    $disk = $doc->storage_disk;
                    $legacyUrl = $doc->document_url;
                    $docId = $doc->id;
                    $doc->delete();
                    Proprietes_document::safeDeletePhysicalFile($filePath, $disk, $legacyUrl, $docId);
                }
            }

            // 3. Ajout de nouveaux médias éventuels
            $this->storePropertyMedia($propriete, $request);

            // 4. Ajout de nouveaux documents éventuels
            $this->storePropertyDocuments($propriete, $request);

            DB::commit();

            if ($shouldResubmit) {
                DB::afterCommit(function () use ($propriete) {
                    app(SuperAdminSupervisionNotificationService::class)->notifyResubmittedPublication($propriete);
                });
            }

            $propriete->load(['media', 'documents', 'paiements', 'rejectedBy:id,name,prenom', 'moderationHistories.actor:id,name,prenom']);

            return response()->json([
                'success' => true,
                'message' => $shouldResubmit
                    ? 'Votre publication corrigée a été soumise à nouveau pour validation.'
                    : 'Propriété modifiée avec succès.',
                'data' => $propriete,
            ], 200);
        } catch (Exception $e) {
            DB::rollBack();

            Log::error('Erreur lors de la modification de la propriété : ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Une erreur est survenue lors de la modification de la propriété.',
            ], 500);
        }
    }

    /**
     * Supprime un poste de propriété et tous ses fichiers physiques associés.
     */
    #[OA\Delete(
        path: "/api/proprietes/{id}",
        summary: "Destroy (/api/proprietes/{id})",
        tags: ["Propriétés"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function destroy(Request $request, int|string $id): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Utilisateur non authentifié.',
            ], 401);
        }

        $propriete = Proprietes::with(['media', 'documents'])->find($id);

        if (! $propriete) {
            return response()->json([
                'success' => false,
                'message' => 'Propriété introuvable.',
            ], 404);
        }

        // Contrôle strict via ProprietePolicy (auteur ou Super Admin / Admin uniquement)
        if (! Gate::forUser($user)->allows('delete', $propriete)) {
            return response()->json([
                'success' => false,
                'message' => "Vous n'êtes pas autorisé à supprimer cette annonce.",
            ], 403);
        }

        DB::beginTransaction();

        try {
            // 1. Suppression des fichiers physiques des médias
            foreach ($propriete->media as $media) {
                $this->deletePhysicalFile($media->media_url);
            }

            // 2. Suppression sécurisée des fichiers physiques des documents
            $docFilesToCleanup = $propriete->documents->map(fn ($doc) => [
                'id' => $doc->id,
                'file_path' => $doc->file_path,
                'storage_disk' => $doc->storage_disk,
                'document_url' => $doc->document_url,
            ])->all();

            // 3. Suppression de l'enregistrement (les relations en cascade nettoient la base)
            $propriete->delete();

            foreach ($docFilesToCleanup as $df) {
                Proprietes_document::safeDeletePhysicalFile($df['file_path'], $df['storage_disk'], $df['document_url'], $df['id']);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Propriété et ses fichiers associés supprimés avec succès.',
            ], 200);
        } catch (Exception $e) {
            DB::rollBack();

            Log::error('Erreur lors de la suppression de la propriété : ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Une erreur est survenue lors de la suppression de la propriété.',
            ], 500);
        }
    }

    /**
     * Stocke les fichiers médias (photos & vidéos) pour la propriété.
     */
    protected function storePropertyMedia(Proprietes $propriete, Request $request): void
    {
        $allMediaFiles = [];

        // Support de photos[] et photo
        if ($request->hasFile('photos')) {
            $files = $request->file('photos');
            $allMediaFiles = array_merge($allMediaFiles, is_array($files) ? $files : [$files]);
        }
        if ($request->hasFile('photo')) {
            $allMediaFiles[] = $request->file('photo');
        }

        // Support de videos[] et video
        if ($request->hasFile('videos')) {
            $files = $request->file('videos');
            $allMediaFiles = array_merge($allMediaFiles, is_array($files) ? $files : [$files]);
        }
        if ($request->hasFile('video')) {
            $allMediaFiles[] = $request->file('video');
        }

        // Support de medias[] et media_json[]
        if ($request->hasFile('medias')) {
            $files = $request->file('medias');
            $allMediaFiles = array_merge($allMediaFiles, is_array($files) ? $files : [$files]);
        }
        if ($request->hasFile('media_json')) {
            $files = $request->file('media_json');
            $allMediaFiles = array_merge($allMediaFiles, is_array($files) ? $files : [$files]);
        }

        foreach ($allMediaFiles as $file) {
            if (! $file || ! $file->isValid()) {
                continue;
            }

            $mime = $file->getMimeType() ?: '';
            $mediaType = str_starts_with($mime, 'video/') ? 'video' : 'image';

            $path = $file->store('proprietes/media', 'public');
            if ($path === false) {
                throw new Exception("Impossible d'enregistrer le fichier média « {$file->getClientOriginalName()} » sur le stockage.");
            }
            $url = Storage::url($path);

            Proprietes_media::create([
                'propriete_id' => $propriete->id,
                'media_url' => $url,
                'media_type' => $mediaType,
            ]);
        }
    }

    /**
     * Stocke les documents administratifs associés à la propriété dans le stockage privé sécurisé (`local`).
     * Supporte individuellement ou simultanément les 5 documents facultatifs de parcelle :
     * convention_vente, permis_habiter, attestation_recasement, titre_foncier, certificat_etat_lieux (alias cec),
     * ainsi que les types rétrocompatibles (plan_cadastral, autre).
     */
    protected function storePropertyDocuments(Proprietes $propriete, Request $request): void
    {
        $uploaderId = $request->user()?->id;

        $namedDocuments = [
            'convention_vente' => 'convention_vente',
            'permis_habiter' => 'permis_habiter',
            'attestation_recasement' => 'attestation_recasement',
            'titre_foncier' => 'titre_foncier',
            'certificat_etat_lieux' => 'certificat_etat_lieux',
            'cec' => 'certificat_etat_lieux',
            'plan_cadastral' => 'plan_cadastral',
            'autre_document' => 'autre',
        ];

        foreach ($namedDocuments as $field => $documentType) {
            if ($request->hasFile($field)) {
                $file = $request->file($field);
                if ($file && $file->isValid()) {
                    PropertyDocumentController::persistUploadedDocument($propriete, $file, $documentType, $uploaderId);
                }
            }
        }

        // Support d'un tableau documents[] avec document_types[]
        if ($request->hasFile('documents')) {
            $documents = (array) $request->file('documents');
            $documentTypes = (array) $request->input('document_types', []);

            foreach ($documents as $index => $file) {
                if ($file && $file->isValid()) {
                    $docType = Proprietes_document::normalizeDocumentType($documentTypes[$index] ?? 'autre');
                    PropertyDocumentController::persistUploadedDocument($propriete, $file, $docType, $uploaderId);
                }
            }
        }
    }

    /**
     * Supprime physiquement un fichier du disque public à partir de son URL relative ou absolue.
     */
    protected function deletePhysicalFile(?string $url): void
    {
        if (! $url) {
            return;
        }

        $path = parse_url($url, PHP_URL_PATH) ?: $url;
        // Supprimer le préfixe /storage/ pour obtenir le chemin relatif dans storage/app/public/
        $cleanPath = preg_replace('#^/?storage/#', '', $path);

        if (Storage::disk('public')->exists($cleanPath)) {
            Storage::disk('public')->delete($cleanPath);
        }
    }

    /**
     * Soumet à nouveau une publication rejetée pour validation par le Super Admin.
     */
    public function resoumettre(Request $request, int|string $id): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Utilisateur non authentifié.'], 401);
        }

        $propriete = Proprietes::find($id);
        if (! $propriete) {
            return response()->json(['success' => false, 'message' => 'Propriété introuvable.'], 404);
        }

        if (! Gate::forUser($user)->allows('update', $propriete)) {
            return response()->json(['success' => false, 'message' => "Vous n'êtes pas autorisé à modifier cette annonce."], 403);
        }

        if ($propriete->status !== 'rejected') {
            return response()->json([
                'success' => false,
                'message' => 'Seule une publication rejetée peut être soumise à nouveau.',
            ], 422);
        }

        DB::transaction(function () use ($propriete, $user) {
            $propriete->update([
                'status' => 'pending',
                'motif_rejet' => null,
                'resubmitted_at' => now(),
            ]);

            PropertyModerationHistory::create([
                'propriete_id' => $propriete->id,
                'actor_id' => $user->id,
                'actor_role' => $user->primaryRoleName(),
                'action' => 'resubmitted',
                'previous_status' => 'rejected',
                'new_status' => 'pending',
                'motif' => null,
            ]);
        });

        DB::afterCommit(function () use ($propriete) {
            app(SuperAdminSupervisionNotificationService::class)->notifyResubmittedPublication($propriete);
        });

        return response()->json([
            'success' => true,
            'message' => 'Votre publication a été soumise à nouveau pour validation.',
            'data' => $propriete->fresh(['media', 'documents', 'moderationHistories.actor:id,name,prenom']),
        ]);
    }

    /**
     * Consulte le motif de rejet et l'historique de modération d'une publication.
     * Strictement réservé à l'auteur ou aux administrateurs autorisés.
     */
    public function moderationHistorique(Request $request, int|string $id): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Utilisateur non authentifié.'], 401);
        }

        $propriete = Proprietes::with(['media', 'rejectedBy:id,name,prenom', 'moderationHistories.actor:id,name,prenom'])->find($id);
        if (! $propriete) {
            return response()->json(['success' => false, 'message' => 'Propriété introuvable.'], 404);
        }

        $isOwner = (int) $propriete->user_id === (int) $user->id;
        $isModerator = $user->isSuperAdminPrincipal()
            || $user->isSuperAdminTechnique()
            || $user->isSecretaire()
            || $user->isAnyAdmin();

        if (! $isOwner && ! $isModerator) {
            return response()->json([
                'success' => false,
                'message' => "Accès refusé : vous n'êtes pas autorisé à consulter les décisions de modération de cette publication.",
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'propriete' => [
                    'id' => $propriete->id,
                    'type' => $propriete->type,
                    'transaction_type' => $propriete->transaction_type,
                    'commune' => $propriete->commune,
                    'quartier' => $propriete->quartier,
                    'prix' => $propriete->prix,
                    'status' => $propriete->status,
                    'motif_rejet' => $propriete->motif_rejet,
                    'rejected_at' => $propriete->rejected_at?->toIso8601String(),
                    'rejected_by' => $propriete->rejectedBy ? [
                        'id' => $propriete->rejectedBy->id,
                        'nom_complet' => $propriete->rejectedBy->full_name,
                    ] : null,
                    'resubmitted_at' => $propriete->resubmitted_at?->toIso8601String(),
                    'cover_media' => $propriete->media->first(),
                ],
                'histories' => $propriete->moderationHistories->map(fn ($h) => [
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
}
