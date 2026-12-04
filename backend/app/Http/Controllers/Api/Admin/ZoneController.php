<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Zone;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;


use OpenApi\Attributes as OA;class ZoneController extends Controller
{
    /**
     * Liste l'ensemble des zones géographiques.
     * Accessible à tous les administrateurs.
     */
    #[OA\Get(
        path: "/api/admin/zones",
        summary: "Index (/api/admin/zones)",
        tags: ["Admin - Zones Géographiques"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $query = Zone::query();

        // Filtre optionnel par statut actif
        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $like = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';

        // Filtre par commune ou département
        if ($request->filled('commune')) {
            $query->where('commune', $like, '%' . $request->input('commune') . '%');
        }
        if ($request->filled('departement')) {
            $query->where('departement', $like, '%' . $request->input('departement') . '%');
        }

        $zones = $query->withCount(['users', 'proprietes', 'chefsDeZone'])
            ->orderBy('departement')
            ->orderBy('commune')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Référentiel des zones géographiques récupéré avec succès.',
            'count' => $zones->count(),
            'data' => $zones,
        ]);
    }

    /**
     * Retourne dynamiquement uniquement les Chefs de zone (rôle 'Responsable de zone')
     * effectivement rattachés à la zone géographique sélectionnée.
     */
    #[OA\Get(
        path: "/api/admin/zones/{id}/chefs-de-zone",
        summary: "Chefs de zone (/api/admin/zones/{id}/chefs-de-zone)",
        tags: ["Admin - Zones Géographiques"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function chefsDeZone(int $id): JsonResponse
    {
        $zone = Zone::findOrFail($id);

        $chefs = User::query()
            ->where('zone_id', $zone->id)
            ->whereHas('roles', fn ($q) => $q->where('name', 'Responsable de zone'))
            ->orderByRaw("CASE WHEN statut = 'actif' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->orderBy('prenom')
            ->get()
            ->map(function (User $u) use ($zone) {
                $photoUrl = null;
                if ($u->photo_profil) {
                    $photoUrl = str_starts_with($u->photo_profil, 'http')
                        ? $u->photo_profil
                        : url(Storage::url($u->photo_profil));
                }

                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'prenom' => $u->prenom,
                    'nom_complet' => $u->full_name ?: $u->email,
                    'email' => $u->email,
                    'telephone' => $u->telephone,
                    'photo_profil' => $u->photo_profil,
                    'photo_url' => $photoUrl,
                    'statut' => $u->statut ?? 'actif',
                    'is_active' => $u->isActif(),
                    'zone_id' => $zone->id,
                    'zone_nom' => $zone->nom,
                ];
            })
            ->values();

        return response()->json([
            'success' => true,
            'message' => $chefs->isEmpty()
                ? 'Aucun Chef de zone n\'est actuellement affecté à cette zone. Veuillez choisir une autre zone ou affecter d\'abord un Chef de zone.'
                : 'Chefs de zone récupérés avec succès.',
            'zone' => [
                'id' => $zone->id,
                'nom' => $zone->nom,
                'code' => $zone->code,
                'commune' => $zone->commune,
                'departement' => $zone->departement,
            ],
            'count' => $chefs->count(),
            'data' => $chefs,
        ]);
    }

    /**
     * Crée une nouvelle zone géographique.
     * Réservé aux Super Administrateurs.
     */
    #[OA\Post(
        path: "/api/admin/zones",
        summary: "Store (/api/admin/zones)",
        tags: ["Admin - Zones Géographiques"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nom' => ['required', 'string', 'max:255'],
            'departement' => ['required', 'string', 'max:100'],
            'commune' => ['required', 'string', 'max:100'],
            'arrondissements' => ['nullable', 'array'],
            'code' => ['required', 'string', 'max:50', 'unique:zones,code'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $zone = Zone::create($validated);

        AuditService::log('creation_zone', $zone, [
            'nom' => $zone->nom,
            'code' => $zone->code,
            'commune' => $zone->commune,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Zone géographique créée avec succès.',
            'data' => $zone,
        ], 201);
    }

    /**
     * Met à jour une zone géographique (limites ou activation/désactivation).
     * Réservé aux Super Administrateurs.
     */
    #[OA\Patch(
        path: "/api/admin/zones/{id}",
        summary: "Update (/api/admin/zones/{id})",
        tags: ["Admin - Zones Géographiques"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "id", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function update(Request $request, int $id): JsonResponse
    {
        $zone = Zone::findOrFail($id);

        $validated = $request->validate([
            'nom' => ['sometimes', 'string', 'max:255'],
            'departement' => ['sometimes', 'string', 'max:100'],
            'commune' => ['sometimes', 'string', 'max:100'],
            'arrondissements' => ['nullable', 'array'],
            'code' => ['sometimes', 'string', 'max:50', Rule::unique('zones', 'code')->ignore($zone->id)],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $zone->update($validated);

        AuditService::log('modification_zone', $zone, [
            'modifications' => $validated,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Zone géographique mise à jour avec succès.',
            'data' => $zone,
        ]);
    }
}

