<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class Proprietes_document extends Model
{
    use HasFactory;

    /**
     * Les 5 documents administratifs officiels proposés (tous facultatifs) pour les parcelles.
     */
    public const PARCELLE_DOCUMENT_TYPES = [
        'convention_vente' => 'Convention de vente',
        'permis_habiter' => "Permis d'habiter",
        'attestation_recasement' => 'Attestation de recasement',
        'titre_foncier' => 'Titre foncier',
        'certificat_etat_lieux' => "Certificat d'État des lieux (CEC)",
    ];

    /**
     * Types additionnels conservés pour rétrocompatibilité (maisons & données existantes).
     */
    public const LEGACY_DOCUMENT_TYPES = [
        'plan_cadastral' => 'Plan cadastral',
        'autre' => 'Autre document justificatif',
    ];

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'proprietes_documents';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'propriete_id',
        'document_type',
        'file_path',
        'storage_disk',
        'document_url',
        'original_name',
        'mime_type',
        'file_size',
        'uploaded_by',
    ];

    /**
     * Attributs calculés ajoutés automatiquement en JSON.
     *
     * @var list<string>
     */
    protected $appends = [
        'document_label',
        'download_url',
    ];

    /**
     * Casts d'attributs.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'uploaded_by' => 'integer',
        ];
    }

    /**
     * Liste complète de tous les types de documents acceptés.
     *
     * @return list<string>
     */
    public static function allowedTypes(): array
    {
        return array_keys(self::allDocumentTypeLabels());
    }

    /**
     * Dictionnaire complet code => libellé.
     *
     * @return array<string, string>
     */
    public static function allDocumentTypeLabels(): array
    {
        return array_merge(self::PARCELLE_DOCUMENT_TYPES, self::LEGACY_DOCUMENT_TYPES);
    }

    /**
     * Normalise les alias éventuels (ex: `cec` -> `certificat_etat_lieux`).
     */
    public static function normalizeDocumentType(?string $type): string
    {
        $clean = strtolower(trim((string) $type));

        return match ($clean) {
            'cec', 'certificat_etat_des_lieux', 'certificat_etat_lieux' => 'certificat_etat_lieux',
            'convention_de_vente', 'convention_vente' => 'convention_vente',
            'permis_habiter', 'permis_d_habiter' => 'permis_habiter',
            'attestation_recasement', 'attestation_de_recasement' => 'attestation_recasement',
            'titre_foncier' => 'titre_foncier',
            'plan_cadastral' => 'plan_cadastral',
            default => in_array($clean, self::allowedTypes(), true) ? $clean : 'autre',
        };
    }

    /**
     * Libellé lisible du type de document.
     */
    public function getDocumentLabelAttribute(): string
    {
        $labels = self::allDocumentTypeLabels();

        return $labels[$this->document_type] ?? ucfirst(str_replace('_', ' ', (string) $this->document_type));
    }

    /**
     * URL sécurisée API pour consulter / télécharger le document avec contrôle d'accès.
     */
    public function getDownloadUrlAttribute(): string
    {
        return "/api/proprietes/{$this->propriete_id}/documents/{$this->id}/download";
    }

    /**
     * Propriété parente.
     */
    public function propriete(): BelongsTo
    {
        return $this->belongsTo(Proprietes::class, 'propriete_id');
    }

    /**
     * Utilisateur ayant transmis le document.
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * Supprime physiquement un fichier UNIQUEMENT s'il n'est plus référencé par aucune autre ligne en base.
     */
    public static function safeDeletePhysicalFile(
        ?string $filePath,
        ?string $storageDisk = 'local',
        ?string $legacyUrl = null,
        ?int $ignoreDocumentId = null
    ): void {
        $disk = $storageDisk ?: 'local';
        $resolvedPath = $filePath;

        if (! $resolvedPath && $legacyUrl) {
            $parsedPath = parse_url($legacyUrl, PHP_URL_PATH) ?: $legacyUrl;
            if (str_contains($parsedPath, '/storage/')) {
                $disk = 'public';
                $resolvedPath = preg_replace('#^/?storage/#', '', (string) $parsedPath);
            }
        }

        if (! $resolvedPath) {
            return;
        }

        $stillReferenced = self::query()
            ->where('file_path', $resolvedPath)
            ->where('storage_disk', $disk)
            ->when($ignoreDocumentId !== null, fn ($q) => $q->where('id', '!=', $ignoreDocumentId))
            ->exists();

        if ($stillReferenced) {
            return;
        }

        if (Storage::disk($disk)->exists($resolvedPath)) {
            Storage::disk($disk)->delete($resolvedPath);
        }
    }
}
