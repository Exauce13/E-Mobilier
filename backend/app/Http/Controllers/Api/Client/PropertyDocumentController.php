<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Models\Proprietes;
use App\Models\Proprietes_document;
use App\Services\AuditService;
use Exception;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;


use OpenApi\Attributes as OA;class PropertyDocumentController extends Controller
{
    /**
     * Liste les documents administratifs d'une propriété (avec contrôle d'accès).
     */
    #[OA\Get(
        path: "/api/proprietes/{propertyId}/documents",
        summary: "Index (/api/proprietes/{propertyId}/documents)",
        tags: ["Documents Fonciers"],
        parameters: [
            new OA\Parameter(name: "propertyId", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
        ]
    )]
    public function index(Request $request, int|string $propertyId): JsonResponse
    {
        $user = $request->user('sanctum') ?? $request->user();
        $propriete = Proprietes::with('documents')->find($propertyId);

        if (! $propriete) {
            return response()->json([
                'success' => false,
                'message' => 'Propriété introuvable.',
            ], 404);
        }

        if (! Gate::forUser($user)->allows('viewDocuments', $propriete)) {
            return response()->json([
                'success' => false,
                'message' => "Vous n'êtes pas autorisé à consulter les documents de ce bien.",
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'property_id' => $propriete->id,
                'document_types' => Proprietes_document::PARCELLE_DOCUMENT_TYPES,
                'documents' => $propriete->documents->values(),
            ],
        ], 200);
    }

    /**
     * Consultation ou téléchargement sécurisé d'un document administratif.
     * Les fichiers sensibles ne sont pas exposés publiquement : contrôle d'accès serveur obligatoire.
     */
    #[OA\Get(
        path: "/api/proprietes/{propertyId}/documents/{documentId}/download",
        summary: "Download (/api/proprietes/{propertyId}/documents/{documentId}/download)",
        tags: ["Documents Fonciers"],
        parameters: [
            new OA\Parameter(name: "propertyId", in: "path", required: true, schema: new OA\Schema(type: "string")),
            new OA\Parameter(name: "documentId", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
        ]
    )]
    public function download(Request $request, int|string $propertyId, int|string $documentId): StreamedResponse|JsonResponse
    {
        $user = $request->user('sanctum') ?? $request->user();
        $propriete = Proprietes::find($propertyId);

        if (! $propriete) {
            return response()->json([
                'success' => false,
                'message' => 'Propriété introuvable.',
            ], 404);
        }

        if (! Gate::forUser($user)->allows('viewDocuments', $propriete)) {
            return response()->json([
                'success' => false,
                'message' => "Vous n'êtes pas autorisé à télécharger ce document.",
            ], 403);
        }

        $document = Proprietes_document::where('propriete_id', $propriete->id)
            ->where('id', $documentId)
            ->first();

        if (! $document) {
            return response()->json([
                'success' => false,
                'message' => 'Document introuvable pour cette propriété.',
            ], 404);
        }

        $inline = filter_var($request->query('inline', false), FILTER_VALIDATE_BOOLEAN);

        return $this->streamDocumentFile($document, $inline);
    }

    /**
     * Génère une URL signée temporaire (TTL 2 minutes) pour permettre la consultation /
     * le téléchargement sécurisé depuis les applications mobiles natives (iOS/Android)
     * sans jamais exposer de token d'authentification dans l'URL.
     */
    #[OA\Post(
        path: "/api/proprietes/{propertyId}/documents/{documentId}/signed-url",
        summary: "Signed url (/api/proprietes/{propertyId}/documents/{documentId}/signed-url)",
        tags: ["Documents Fonciers"],
        parameters: [
            new OA\Parameter(name: "propertyId", in: "path", required: true, schema: new OA\Schema(type: "string")),
            new OA\Parameter(name: "documentId", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
        ]
    )]
    public function signedUrl(Request $request, int|string $propertyId, int|string $documentId): JsonResponse
    {
        $user = $request->user('sanctum') ?? $request->user();
        $propriete = Proprietes::find($propertyId);

        if (! $propriete) {
            return response()->json([
                'success' => false,
                'message' => 'Propriété introuvable.',
            ], 404);
        }

        if (! Gate::forUser($user)->allows('viewDocuments', $propriete)) {
            return response()->json([
                'success' => false,
                'message' => "Vous n'êtes pas autorisé à accéder à ce document.",
            ], 403);
        }

        $document = Proprietes_document::where('propriete_id', $propriete->id)
            ->where('id', $documentId)
            ->first();

        if (! $document) {
            return response()->json([
                'success' => false,
                'message' => 'Document introuvable pour cette propriété.',
            ], 404);
        }

        $inline = filter_var($request->input('inline', $request->query('inline', false)), FILTER_VALIDATE_BOOLEAN);
        $expiresAt = now()->addMinutes(2);

        $signedUrl = URL::temporarySignedRoute(
            'api.proprietes.documents.signed-download',
            $expiresAt,
            [
                'propertyId' => $propriete->id,
                'documentId' => $document->id,
                'inline' => $inline ? 1 : 0,
            ]
        );

        return response()->json([
            'success' => true,
            'data' => [
                'url' => $signedUrl,
                'expires_at' => $expiresAt->toIso8601String(),
                'document_id' => $document->id,
                'original_name' => $document->original_name,
            ],
        ], 200);
    }

    /**
     * Téléchargement sécurisé par signature HMAC temporaire Laravel (middleware `signed`).
     */
    #[OA\Get(
        path: "/api/proprietes/{propertyId}/documents/{documentId}/signed-download",
        summary: "Signed download (/api/proprietes/{propertyId}/documents/{documentId}/signed-download)",
        tags: ["Documents Fonciers"],
        parameters: [
            new OA\Parameter(name: "propertyId", in: "path", required: true, schema: new OA\Schema(type: "string")),
            new OA\Parameter(name: "documentId", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
        ]
    )]
    public function signedDownload(Request $request, int|string $propertyId, int|string $documentId): StreamedResponse|JsonResponse
    {
        if (! $request->hasValidSignature()) {
            return response()->json([
                'success' => false,
                'message' => 'Lien de téléchargement invalide ou expiré.',
            ], 403);
        }

        $document = Proprietes_document::where('propriete_id', $propertyId)
            ->where('id', $documentId)
            ->first();

        if (! $document) {
            return response()->json([
                'success' => false,
                'message' => 'Document introuvable pour cette propriété.',
            ], 404);
        }

        $inline = filter_var($request->query('inline', false), FILTER_VALIDATE_BOOLEAN);

        return $this->streamDocumentFile($document, $inline);
    }

    /**
     * Streame physiquement le fichier documentaire depuis son disque privé ou legacy.
     */
    protected function streamDocumentFile(Proprietes_document $document, bool $inline): StreamedResponse|JsonResponse
    {
        $disk = $document->storage_disk ?: 'local';
        $filePath = $document->file_path;

        if (! $filePath && $document->document_url) {
            $parsedPath = parse_url($document->document_url, PHP_URL_PATH) ?: $document->document_url;
            if (str_contains($parsedPath, '/storage/')) {
                $disk = 'public';
                $filePath = preg_replace('#^/?storage/#', '', (string) $parsedPath);
            }
        }

        /** @var FilesystemAdapter $storage */
        $storage = Storage::disk($disk);

        if (! $filePath || ! $storage->exists($filePath)) {
            return response()->json([
                'success' => false,
                'message' => 'Fichier introuvable dans le stockage sécurisé.',
            ], 404);
        }

        $fileName = $document->original_name ?: basename($filePath);
        $mimeType = $document->mime_type ?: ($storage->mimeType($filePath) ?: 'application/octet-stream');

        $headers = [
            'Content-Type' => $mimeType,
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($inline) {
            return $storage->response($filePath, $fileName, $headers);
        }

        return $storage->download($filePath, $fileName, $headers);
    }

    /**
     * Ajoute un ou plusieurs documents administratifs après publication d'un bien.
     */
    #[OA\Post(
        path: "/api/proprietes/{propertyId}/documents",
        summary: "Store (/api/proprietes/{propertyId}/documents)",
        tags: ["Documents Fonciers"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "propertyId", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function store(Request $request, int|string $propertyId): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Utilisateur non authentifié.'], 401);
        }

        $propriete = Proprietes::find($propertyId);
        if (! $propriete) {
            return response()->json(['success' => false, 'message' => 'Propriété introuvable.'], 404);
        }

        if (! Gate::forUser($user)->allows('manageDocuments', $propriete)) {
            return response()->json([
                'success' => false,
                'message' => "Vous n'êtes pas autorisé à ajouter des documents à cette propriété.",
            ], 403);
        }

        $allowedTypes = implode(',', array_merge(Proprietes_document::allowedTypes(), ['cec']));

        $request->validate([
            'file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:12288'],
            'document_type' => ['nullable', 'string', "in:{$allowedTypes}"],
            'convention_vente' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:12288'],
            'permis_habiter' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:12288'],
            'attestation_recasement' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:12288'],
            'titre_foncier' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:12288'],
            'certificat_etat_lieux' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:12288'],
            'cec' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:12288'],
            'plan_cadastral' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:12288'],
            'autre_document' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:12288'],
            'documents' => ['nullable', 'array'],
            'documents.*' => ['file', 'mimes:pdf,jpg,jpeg,png', 'max:12288'],
            'document_types' => ['nullable', 'array'],
            'document_types.*' => ['string', "in:{$allowedTypes}"],
        ]);

        $itemsToStore = [];

        if ($request->hasFile('file')) {
            $itemsToStore[] = [
                'file' => $request->file('file'),
                'type' => Proprietes_document::normalizeDocumentType($request->input('document_type', 'autre')),
            ];
        }

        $namedMap = [
            'convention_vente' => 'convention_vente',
            'permis_habiter' => 'permis_habiter',
            'attestation_recasement' => 'attestation_recasement',
            'titre_foncier' => 'titre_foncier',
            'certificat_etat_lieux' => 'certificat_etat_lieux',
            'cec' => 'certificat_etat_lieux',
            'plan_cadastral' => 'plan_cadastral',
            'autre_document' => 'autre',
        ];

        foreach ($namedMap as $field => $docType) {
            if ($request->hasFile($field)) {
                $itemsToStore[] = [
                    'file' => $request->file($field),
                    'type' => $docType,
                ];
            }
        }

        if ($request->hasFile('documents')) {
            $docs = (array) $request->file('documents');
            $types = (array) $request->input('document_types', []);
            foreach ($docs as $idx => $file) {
                $itemsToStore[] = [
                    'file' => $file,
                    'type' => Proprietes_document::normalizeDocumentType($types[$idx] ?? 'autre'),
                ];
            }
        }

        if (empty($itemsToStore)) {
            return response()->json([
                'success' => false,
                'message' => 'Aucun fichier documentaire valide fourni.',
            ], 422);
        }

        try {
            $created = DB::transaction(function () use ($propriete, $itemsToStore, $user) {
                $saved = [];
                foreach ($itemsToStore as $item) {
                    /** @var UploadedFile $file */
                    $file = $item['file'];
                    if (! $file || ! $file->isValid()) {
                        continue;
                    }
                    $saved[] = self::persistUploadedDocument($propriete, $file, $item['type'], $user->id);
                }

                return $saved;
            });

            AuditService::log('propriete_documents_ajoutes', $propriete, [
                'count' => count($created),
                'document_ids' => array_map(fn ($d) => $d->id, $created),
            ], false, $user->id);

            return response()->json([
                'success' => true,
                'message' => count($created) . ' document(s) enregistré(s) avec succès.',
                'data' => [
                    'added' => $created,
                    'documents' => $propriete->documents()->get(),
                ],
            ], 201);
        } catch (Exception $e) {
            Log::error('Erreur lors de l\'ajout de documents : ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => "Une erreur est survenue lors de l'enregistrement du document.",
            ], 500);
        }
    }

    /**
     * Remplace un document administratif existant (fichier et/ou type) avec nettoyage sécurisé de l'ancien fichier.
     */
    #[OA\Put(
        path: "/api/proprietes/{propertyId}/documents/{documentId}",
        summary: "Replace (/api/proprietes/{propertyId}/documents/{documentId})",
        tags: ["Documents Fonciers"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "propertyId", in: "path", required: true, schema: new OA\Schema(type: "string")),
            new OA\Parameter(name: "documentId", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function replace(Request $request, int|string $propertyId, int|string $documentId): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Utilisateur non authentifié.'], 401);
        }

        $propriete = Proprietes::find($propertyId);
        if (! $propriete) {
            return response()->json(['success' => false, 'message' => 'Propriété introuvable.'], 404);
        }

        if (! Gate::forUser($user)->allows('manageDocuments', $propriete)) {
            return response()->json([
                'success' => false,
                'message' => "Vous n'êtes pas autorisé à remplacer ce document.",
            ], 403);
        }

        $document = Proprietes_document::where('propriete_id', $propriete->id)
            ->where('id', $documentId)
            ->first();

        if (! $document) {
            return response()->json(['success' => false, 'message' => 'Document introuvable.'], 404);
        }

        $allowedTypes = implode(',', array_merge(Proprietes_document::allowedTypes(), ['cec']));
        $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:12288'],
            'document_type' => ['nullable', 'string', "in:{$allowedTypes}"],
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');
        $newType = $request->filled('document_type')
            ? Proprietes_document::normalizeDocumentType($request->input('document_type'))
            : $document->document_type;

        $oldFilePath = $document->file_path;
        $oldDisk = $document->storage_disk;
        $oldUrl = $document->document_url;

        try {
            $newPath = $file->store('proprietes/documents', 'local');

            DB::transaction(function () use ($document, $newPath, $file, $newType, $user, $propriete) {
                $document->update([
                    'document_type' => $newType,
                    'file_path' => $newPath,
                    'storage_disk' => 'local',
                    'document_url' => "/api/proprietes/{$propriete->id}/documents/{$document->id}/download",
                    'original_name' => $file->getClientOriginalName(),
                    'mime_type' => $file->getClientMimeType() ?: $file->getMimeType(),
                    'file_size' => $file->getSize(),
                    'uploaded_by' => $user->id,
                ]);
            });

            // Suppression sécurisée de l'ancien fichier (vérifie qu'il n'est plus référencé ailleurs)
            Proprietes_document::safeDeletePhysicalFile($oldFilePath, $oldDisk, $oldUrl, $document->id);

            AuditService::log('propriete_document_remplace', $propriete, [
                'document_id' => $document->id,
                'document_type' => $newType,
            ], false, $user->id);

            return response()->json([
                'success' => true,
                'message' => 'Document remplacé avec succès.',
                'data' => [
                    'document' => $document->fresh(),
                    'documents' => $propriete->documents()->get(),
                ],
            ], 200);
        } catch (Exception $e) {
            Log::error('Erreur lors du remplacement du document : ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Une erreur est survenue lors du remplacement du document.',
            ], 500);
        }
    }

    /**
     * Supprime un document administratif existant et son fichier physique si non partagé.
     */
    #[OA\Delete(
        path: "/api/proprietes/{propertyId}/documents/{documentId}",
        summary: "Destroy (/api/proprietes/{propertyId}/documents/{documentId})",
        tags: ["Documents Fonciers"],
        security: [["sanctum" => []]],
        parameters: [
            new OA\Parameter(name: "propertyId", in: "path", required: true, schema: new OA\Schema(type: "string")),
            new OA\Parameter(name: "documentId", in: "path", required: true, schema: new OA\Schema(type: "string")),
        ],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function destroy(Request $request, int|string $propertyId, int|string $documentId): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Utilisateur non authentifié.'], 401);
        }

        $propriete = Proprietes::find($propertyId);
        if (! $propriete) {
            return response()->json(['success' => false, 'message' => 'Propriété introuvable.'], 404);
        }

        if (! Gate::forUser($user)->allows('manageDocuments', $propriete)) {
            return response()->json([
                'success' => false,
                'message' => "Vous n'êtes pas autorisé à supprimer ce document.",
            ], 403);
        }

        $document = Proprietes_document::where('propriete_id', $propriete->id)
            ->where('id', $documentId)
            ->first();

        if (! $document) {
            return response()->json(['success' => false, 'message' => 'Document introuvable.'], 404);
        }

        $oldFilePath = $document->file_path;
        $oldDisk = $document->storage_disk;
        $oldUrl = $document->document_url;
        $deletedId = $document->id;
        $deletedType = $document->document_type;

        $document->delete();
        Proprietes_document::safeDeletePhysicalFile($oldFilePath, $oldDisk, $oldUrl, $deletedId);

        AuditService::log('propriete_document_supprime', $propriete, [
            'document_id' => $deletedId,
            'document_type' => $deletedType,
        ], false, $user->id);

        return response()->json([
            'success' => true,
            'message' => 'Document supprimé avec succès.',
            'data' => [
                'documents' => $propriete->documents()->get(),
            ],
        ], 200);
    }

    /**
     * Utilitaire partagé pour persister un document sur le disque privé `local` avec toutes ses métadonnées.
     */
    public static function persistUploadedDocument(
        Proprietes $propriete,
        UploadedFile $file,
        string $documentType,
        ?int $uploadedBy = null
    ): Proprietes_document {
        $normalizedType = Proprietes_document::normalizeDocumentType($documentType);
        $path = $file->store('proprietes/documents', 'local');

        $doc = Proprietes_document::create([
            'propriete_id' => $propriete->id,
            'document_type' => $normalizedType,
            'file_path' => $path,
            'storage_disk' => 'local',
            'document_url' => '',
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getClientMimeType() ?: $file->getMimeType(),
            'file_size' => $file->getSize(),
            'uploaded_by' => $uploadedBy,
        ]);

        $doc->update([
            'document_url' => "/api/proprietes/{$propriete->id}/documents/{$doc->id}/download",
        ]);

        return $doc->fresh();
    }
}
