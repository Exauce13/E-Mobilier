<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'prenom', 'email', 'telephone', 'photo_profil', 'is_verifed', 'password', 'device_token', 'zone_id', 'statut', 'two_factor_token', 'two_factor_otp_hash', 'two_factor_otp_expires_at', 'two_factor_otp_tentatives'])]
#[Hidden(['password', 'remember_token', 'two_factor_token', 'two_factor_otp_hash'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, HasRoles;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'is_verifed' => 'boolean',
            'password' => 'hashed',
            'two_factor_otp_expires_at' => 'datetime',
            'two_factor_otp_tentatives' => 'integer',
        ];
    }

    /**
     * Get full name attribute.
     */
    public function getFullNameAttribute(): string
    {
        return trim("{$this->prenom} {$this->name}");
    }

    /**
     * Propriétés publiées par l'utilisateur.
     */
    public function proprietes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Proprietes::class, 'user_id');
    }

    /**
     * Demandes de recherche soumises par l'utilisateur.
     */
    public function demandes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Demande_client::class, 'client_id');
    }

    /**
     * Visites demandées par l'utilisateur en tant que client.
     */
    public function visites(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Visite_client::class, 'client_id');
    }

    /**
     * Visites assignées à l'utilisateur en tant qu'agent.
     */
    public function visitesAgent(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Visite_client::class, 'target_agent_id');
    }

    /**
     * Visites physiques attribuées à l'utilisateur en tant que Chef de zone responsable.
     */
    public function visitesChefDeZone(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Visite_client::class, 'chef_zone_id');
    }

    /**
     * Rappels de visites programmés pour cet utilisateur.
     */
    public function visitReminders(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(VisitReminder::class, 'user_id');
    }

    /**
     * Paiements effectués par l'utilisateur.
     */
    public function paiements(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Paiement::class, 'user_id');
    }

    /**
     * Vues de coordonnées débloquées par l'utilisateur.
     */
    public function paiementVues(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Paiement_vue::class, 'client_id');
    }

    /**
     * Zone géographique de rattachement (pour les Responsables de zone).
     */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class, 'zone_id');
    }

    /**
     * Signatures de documents légaux de l'utilisateur.
     */
    public function signaturesLegales(): HasMany
    {
        return $this->hasMany(SignatureLegale::class, 'user_id');
    }

    /**
     * Logs d'audit générés par cet utilisateur.
     */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class, 'user_id');
    }

    /**
     * Jetons de notification push (web, android, ios) de l'utilisateur.
     */
    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class, 'user_id');
    }

    /**
     * Notifications internes reçues par l'utilisateur.
     */
    public function notificationsInternes(): HasMany
    {
        return $this->hasMany(NotificationInterne::class, 'user_id');
    }

    public function isActif(): bool
    {
        return $this->statut === 'actif';
    }

    public function isSuspendu(): bool
    {
        return $this->statut === 'suspendu';
    }

    public function isSuperAdminPrincipal(): bool
    {
        $ownerEmail = config('emobilier.super_admin_principal_email');
        if ($ownerEmail && strtolower($this->email) === strtolower($ownerEmail)) {
            return true;
        }

        $ownerId = config('emobilier.super_admin_principal_id');
        if ($ownerId && (int) $this->id === (int) $ownerId) {
            return true;
        }

        return $this->hasRole('Super Admin Principal');
    }

    /**
     * Titulaire financier exclusif du compte marchand (MAGNIDE Justin).
     * Monopole absolu sur les soldes, le Grand Livre et les retraits (Payouts OTP).
     */
    public function isFinancialOwner(): bool
    {
        $ownerEmail = config('emobilier.super_admin_principal_email');
        $isOwnerEmail = $ownerEmail && strtolower((string) $this->email) === strtolower($ownerEmail);

        $ownerId = config('emobilier.super_admin_principal_id');
        $isOwnerId = $ownerId && (int) $this->id === (int) $ownerId;

        return ($isOwnerEmail || $isOwnerId) && $this->hasRole('Super Admin Principal');
    }

    public function isSuperAdminTechnique(): bool
    {
        return $this->hasRole('Super Admin Technique');
    }

    /**
     * Vérifie si l'utilisateur possède un rôle Super Administrateur (Principal ou Technique).
     */
    public function isSuperAdmin(): bool
    {
        return $this->isSuperAdminPrincipal() || $this->isSuperAdminTechnique();
    }

    /**
     * Vérifie si l'utilisateur relève du portail classique (tous les rôles sauf Super Admin).
     */
    public function isRegularPortalUser(): bool
    {
        return ! $this->isSuperAdmin();
    }

    /**
     * Recharge l'utilisateur et ses rôles Spatie depuis la base de données pour prendre en compte
     * immédiatement tout changement de rôle en cours de session.
     */
    public function refreshRoleState(): static
    {
        $this->refresh();
        $this->unsetRelation('roles');
        $this->unsetRelation('permissions');

        return $this;
    }

    /**
     * Détermine la route frontend de destination selon le rôle réel en base de données.
     */
    public function resolveDashboardPath(): string
    {
        if ($this->isSuperAdmin()) {
            return '/super-admin/dashboard';
        }
        if ($this->isSecretaire() || $this->isResponsableZone() || $this->hasRole('Admin')) {
            return '/admin';
        }
        if ($this->hasRole('Agent mobilier')) {
            return '/agent';
        }

        return '/client';
    }

    public function isSecretaire(): bool
    {
        return $this->hasRole('Secrétaire');
    }

    public function isResponsableZone(): bool
    {
        return $this->hasRole('Responsable de zone');
    }

    public function isAnyAdmin(): bool
    {
        return $this->isSuperAdminPrincipal()
            || $this->isSuperAdminTechnique()
            || $this->isSecretaire()
            || $this->isResponsableZone()
            || $this->hasRole('Admin');
    }

    /**
     * Retourne le rôle métier principal de l'utilisateur (pour la traçabilité d'auteur).
     */
    public function primaryRoleName(): string
    {
        if ($this->isSuperAdminPrincipal()) {
            return 'Super Admin Principal';
        }
        if ($this->isSuperAdminTechnique()) {
            return 'Super Admin Technique';
        }
        if ($this->isSecretaire()) {
            return 'Secrétaire';
        }
        if ($this->isResponsableZone()) {
            return 'Responsable de zone';
        }
        if ($this->hasRole('Admin')) {
            return 'Admin';
        }
        if ($this->hasRole('Agent mobilier')) {
            return 'Agent mobilier';
        }
        if ($this->hasRole('Client')) {
            return 'Client';
        }

        return (string) ($this->getRoleNames()->first() ?? 'Utilisateur');
    }

    public function hasSignedCurrentCharte(): bool
    {
        $charte = DocumentLegal::courante('charte_non_contournement');
        if (! $charte) {
            return true; // Aucune charte active requise
        }

        return $this->signaturesLegales()
            ->where('document_legal_id', $charte->id)
            ->exists();
    }

    /**
     * Génère et initialise un code OTP de double authentification.
     */
    public function generateTwoFactorOtp(?string $existingSessionToken = null): string
    {
        $codeOtp = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
        $ttlMinutes = (int) config('emobilier.admin_2fa_otp_ttl_minutes', 5);
        $sessionToken = $existingSessionToken ?: bin2hex(random_bytes(32));

        $this->update([
            'two_factor_token' => $sessionToken,
            'two_factor_otp_hash' => hash('sha256', $codeOtp),
            'two_factor_otp_expires_at' => now()->addMinutes($ttlMinutes),
            'two_factor_otp_tentatives' => 0,
        ]);

        return $codeOtp;
    }

    /**
     * Réinitialise et purge la session de double authentification.
     */
    public function clearTwoFactorOtp(): void
    {
        $this->update([
            'two_factor_token' => null,
            'two_factor_otp_hash' => null,
            'two_factor_otp_expires_at' => null,
            'two_factor_otp_tentatives' => 0,
        ]);
    }

    /**
     * Vérifie si l'utilisateur possède une session 2FA active et valide.
     */
    public function hasValidTwoFactorSession(): bool
    {
        return $this->two_factor_token !== null
            && $this->two_factor_otp_expires_at !== null
            && now()->lte($this->two_factor_otp_expires_at);
    }
}
