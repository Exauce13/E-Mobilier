<?php

namespace App\Policies;

use App\Models\Proprietes;
use App\Models\User;

class ProprietePolicy
{
    /**
     * Rôles autorisés à publier un bien immobilier :
     * Client, Agent mobilier, Admin (legacy), Super Admin Principal,
     * Super Admin Technique, Secrétaire et Responsable de zone (Chef de zone).
     */
    public function create(User $user): bool
    {
        return $user->hasAnyRole([
            'Client',
            'Agent mobilier',
            'Admin',
            'Super Admin Principal',
            'Super Admin Technique',
            'Secrétaire',
            'Responsable de zone',
        ]) || $user->isAnyAdmin();
    }

    /**
     * Consultation d'une fiche de bien immobilier :
     * - Publié : accessible à tous.
     * - Non publié : auteur, Super Admins, Admin, Secrétaire,
     *   ou Responsable de zone uniquement si le bien appartient à sa zone.
     */
    public function view(?User $user, Proprietes $propriete): bool
    {
        if ($propriete->status === 'published') {
            return true;
        }

        if (! $user) {
            return false;
        }

        if ($propriete->user_id === $user->id) {
            return true;
        }

        if ($this->isSuperAdminOrLegacyAdmin($user) || $user->isSecretaire()) {
            return true;
        }

        if ($user->isResponsableZone() && $user->zone_id !== null && (int) $propriete->zone_id === (int) $user->zone_id) {
            return true;
        }

        return false;
    }

    /**
     * Modification d'un bien immobilier :
     * - Super Admin Principal, Super Admin Technique et Admin : tous les biens.
     * - Tous les autres rôles (Secrétaire, Responsable de zone, Agent mobilier, Client) :
     *   uniquement leurs propres biens (aucun privilège administratif élargi).
     */
    public function update(User $user, Proprietes $propriete): bool
    {
        if ($this->isSuperAdminOrLegacyAdmin($user)) {
            return true;
        }

        return (int) $propriete->user_id === (int) $user->id;
    }

    /**
     * Suppression d'un bien immobilier :
     * - Super Admin Principal, Super Admin Technique et Admin : tous les biens.
     * - Tous les autres rôles (Secrétaire, Responsable de zone, Agent mobilier, Client) :
     *   uniquement leurs propres biens.
     */
    public function delete(User $user, Proprietes $propriete): bool
    {
        if ($this->isSuperAdminOrLegacyAdmin($user)) {
            return true;
        }

        return (int) $propriete->user_id === (int) $user->id;
    }

    /**
     * Modification directe du statut de publication (published / pending / sold_rented) :
     * Réservé aux rôles modérateurs (Super Admins, Admin, Secrétaire).
     * Un Responsable de zone ne peut pas forcer le statut d'un bien d'autrui.
     */
    public function changeStatus(User $user, Proprietes $propriete): bool
    {
        return $this->isSuperAdminOrLegacyAdmin($user) || $user->isSecretaire();
    }

    /**
     * Consultation / téléchargement sécurisé des documents administratifs d'un bien.
     */
    public function viewDocuments(?User $user, Proprietes $propriete): bool
    {
        if ($user) {
            if ((int) $propriete->user_id === (int) $user->id) {
                return true;
            }

            if ($this->isSuperAdminOrLegacyAdmin($user) || $user->isSecretaire()) {
                return true;
            }

            if ($user->isResponsableZone()) {
                if ($propriete->status === 'published') {
                    return true;
                }
                if ($user->zone_id !== null && (int) $propriete->zone_id === (int) $user->zone_id) {
                    return true;
                }
            }
        }

        // Pour un bien publié : accessible si les paiements sont désactivés ou si la vue a été débloquée
        if ($propriete->status === 'published') {
            if (! config('payments.enabled', false)) {
                return true;
            }

            if ($user) {
                return \App\Models\Paiement_vue::where('client_id', $user->id)
                    ->where('property_id', $propriete->id)
                    ->exists();
            }
        }

        return false;
    }

    /**
     * Ajout, remplacement ou suppression de documents sur un bien.
     * Strictement réservé au propriétaire du bien, Super Admin (Principal/Technique) ou Admin.
     */
    public function manageDocuments(User $user, Proprietes $propriete): bool
    {
        $user->refreshRoleState();

        return $this->update($user, $propriete);
    }

    protected function isSuperAdminOrLegacyAdmin(User $user): bool
    {
        return $user->isSuperAdminPrincipal()
            || $user->isSuperAdminTechnique()
            || $user->hasRole('Admin');
    }
}
