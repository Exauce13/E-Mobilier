<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Visite_client extends Model
{
    use HasFactory;

    /**
     * Transitions de cycle de vie autorisées pour une visite physique.
     *
     * @var array<string, list<string>>
     */
    public const ALLOWED_TRANSITIONS = [
        'pending' => ['confirmed', 'cancelled'],
        'confirmed' => ['pending', 'completed', 'cancelled'],
        'completed' => [],
        'cancelled' => [],
    ];

    /**
     * Message métier officiel lorsqu'un utilisateur tente une seconde demande de visite sur un même bien.
     */
    public const DUPLICATE_VISIT_MESSAGE = 'Vous avez déjà effectué une demande de visite pour ce bien. Vous ne pouvez pas effectuer une deuxième demande.';

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'visite_clients';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'client_id',
        'property_id',
        'zone_id',
        'chef_zone_id',
        'assignment_version',
        'assigned_by_id',
        'assigned_at',
        'target_agent_id',
        'scheduled_date',
        'schedule_version',
        'status',
        'is_fee_paid',
        'instructions_itineraire',
        'compte_rendu',
        'issue_cloture',
        'is_escalade_haute',
        'offre_montant',
    ];

    /**
     * Vérifie si une transition de statut est valide selon le cycle de vie métier.
     */
    public function canTransitionTo(string $targetStatus): bool
    {
        if ($this->status === $targetStatus) {
            return true;
        }

        $allowed = self::ALLOWED_TRANSITIONS[$this->status] ?? [];

        return in_array($targetStatus, $allowed, true);
    }

    /**
     * Retourne la liste des statuts cibles autorisés depuis le statut courant.
     *
     * @return list<string>
     */
    public function allowedNextStatuses(): array
    {
        return self::ALLOWED_TRANSITIONS[$this->status] ?? [];
    }

    /**
     * Zone géographique rattachée à la visite.
     */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class, 'zone_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scheduled_date' => 'datetime',
            'assigned_at' => 'datetime',
            'schedule_version' => 'integer',
            'assignment_version' => 'integer',
            'is_fee_paid' => 'boolean',
            'is_escalade_haute' => 'boolean',
            'offre_montant' => 'decimal:2',
        ];
    }

    /**
     * Client demandeur de la visite.
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    /**
     * Propriété concernée par la visite.
     */
    public function propriete(): BelongsTo
    {
        return $this->belongsTo(Proprietes::class, 'property_id');
    }

    /**
     * Chef de zone (Responsable de zone) désigné comme responsable principal de cette visite.
     */
    public function chefDeZone(): BelongsTo
    {
        return $this->belongsTo(User::class, 'chef_zone_id');
    }

    /**
     * Administrateur ayant effectué la dernière affectation de la visite.
     */
    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_id');
    }

    /**
     * Vérifie si un utilisateur administratif (notamment un Chef de zone) est autorisé à consulter/gérer cette visite.
     * Règle stricte : lorsqu'un Chef de zone spécifique (chef_zone_id) est assigné, seul ce Chef de zone
     * (en plus des Super Admins / Secrétaire / Admin) peut consulter ou gérer la visite.
     */
    public function isAccessibleByAdminUser(User $user): bool
    {
        if (! $user->isResponsableZone() || $user->isSuperAdminPrincipal() || $user->isSuperAdminTechnique()) {
            return true;
        }

        if ($this->chef_zone_id !== null) {
            return (int) $this->chef_zone_id === (int) $user->id;
        }

        $userZoneId = $user->zone_id;
        $propZoneId = $this->propriete?->zone_id;
        $visiteZoneId = $this->zone_id;
        $isAssignedAgent = (int) $this->target_agent_id === (int) $user->id;
        $commune = $user->zone?->commune;
        $isSameCommune = $commune && $this->propriete?->commune
            && str_contains(mb_strtolower($this->propriete->commune), mb_strtolower($commune));

        return ($userZoneId !== null && ($visiteZoneId === $userZoneId || $propZoneId === $userZoneId))
            || $isAssignedAgent
            || $isSameCommune;
    }

    /**
     * Agent ou Responsable de zone assigné à la visite.
     */
    public function agentAssigne(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_agent_id');
    }

    /**
     * Alias anglais pour la propriété.
     */
    public function property(): BelongsTo
    {
        return $this->propriete();
    }

    /**
     * Vérifie si un utilisateur possède déjà une demande de visite pour un bien donné (quel que soit le statut).
     */
    public static function existsForUserAndProperty(int $userId, int $propertyId): bool
    {
        return static::query()
            ->where('client_id', $userId)
            ->where('property_id', $propertyId)
            ->exists();
    }

    /**
     * Récupère l'éventuelle demande de visite existante d'un utilisateur pour un bien donné (tous statuts inclus).
     */
    public static function findForUserAndProperty(int $userId, int $propertyId): ?self
    {
        return static::query()
            ->where('client_id', $userId)
            ->where('property_id', $propertyId)
            ->first();
    }

    /**
     * Agent immobilier assigné à la visite (si applicable).
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_agent_id');
    }

    /**
     * Rappels automatiques associés à cette visite.
     */
    public function reminders(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(VisitReminder::class, 'visit_id');
    }

    /**
     * Rappels encore actifs (en attente ou en file) pour cette visite.
     */
    public function activeReminders(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->reminders()->whereIn('status', [
            VisitReminder::STATUS_PENDING,
            VisitReminder::STATUS_QUEUED,
        ]);
    }
}
