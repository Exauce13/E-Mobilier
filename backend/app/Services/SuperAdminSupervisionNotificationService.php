<?php

namespace App\Services;

use App\Models\Demande_client;
use App\Models\NotificationInterne;
use App\Models\Proprietes;
use App\Models\User;
use App\Models\Visite_client;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

class SuperAdminSupervisionNotificationService
{
    public const TYPE_PUBLICATION = 'supervision_nouvelle_publication';
    public const TYPE_VISITE = 'supervision_nouvelle_visite';
    public const TYPE_RECHERCHE = 'supervision_nouvelle_recherche';

    /**
     * Retourne tous les comptes actifs disposant réellement d'un rôle Super Administrateur
     * (Super Admin Principal et Super Admin Technique uniquement).
     *
     * @return Collection<int, User>
     */
    public function resolveSuperAdmins(): Collection
    {
        return User::query()
            ->where('statut', 'actif')
            ->whereHas('roles', function ($q) {
                $q->whereIn('name', ['Super Admin Principal', 'Super Admin Technique']);
            })
            ->get();
    }

    /**
     * Notification de supervision : Nouvelle publication immobilière à vérifier.
     * Distincte de la validation : la publication reste soumise à décision du Super Administrateur.
     */
    public function notifyNewPublication(Proprietes $propriete): int
    {
        try {
            $propriete->loadMissing(['user.roles', 'zone']);
            $superAdmins = $this->resolveSuperAdmins();
            if ($superAdmins->isEmpty()) {
                return 0;
            }

            $reference = 'PUB-' . str_pad((string) $propriete->id, 5, '0', STR_PAD_LEFT);
            $eventKey = "pub:{$propriete->id}";

            $author = $propriete->user;
            $authorName = $author?->full_name ?: ($author?->email ?? "Utilisateur #{$propriete->user_id}");
            $authorRole = $propriete->author_role ?: ($author?->primaryRoleName() ?? 'Client');

            $typeLabel = match ($propriete->type) {
                'parcelle' => 'parcelle',
                'chambre' => 'chambre',
                default => 'maison',
            };
            $txLabel = $propriete->transaction_type === 'vente' ? 'à vendre' : 'à louer';

            $locParts = array_values(array_filter([$propriete->commune, $propriete->quartier]));
            $localisation = ! empty($locParts) ? implode(', ', $locParts) : 'Non précisée';

            $prix = number_format((float) $propriete->prix, 0, ',', ' ') . ' FCFA';
            if ($propriete->transaction_type === 'location') {
                $period = match ($propriete->rental_period) {
                    'jour', 'journalier' => ' / jour',
                    'semaine', 'hebdomadaire' => ' / semaine',
                    'trimestre', 'trimestriel' => ' / trimestre',
                    'semestre', 'semestriel' => ' / semestre',
                    'an', 'annuel' => ' / an',
                    default => ' / mois',
                };
                $prix .= $period;
            }

            $message = "Un utilisateur ({$authorRole}) a soumis une {$typeLabel} {$txLabel} à vérifier.\n"
                . "- Auteur : {$authorName}\n"
                . "- Localisation : {$localisation}\n"
                . "- Prix : {$prix}\n"
                . "- Référence : {$reference}";

            $payload = [
                'event_key' => $eventKey,
                'category' => 'publications',
                'notification_scope' => 'supervision',
                'entity_type' => 'publication',
                'entity_id' => $propriete->id,
                'reference' => $reference,
                'author_id' => $propriete->user_id,
                'author_name' => $authorName,
                'author_role' => $authorRole,
                'property_type' => $propriete->type,
                'transaction_type' => $propriete->transaction_type,
                'localisation' => $localisation,
                'prix_formate' => $prix,
                'status' => $propriete->status,
                'action_label' => 'Consulter la publication',
                'action_url' => "/super-admin/dashboard?section=moderation&inspectType=publication&inspectId={$propriete->id}",
            ];

            return $this->dispatchToSuperAdmins(
                $superAdmins,
                self::TYPE_PUBLICATION,
                $eventKey,
                'Nouvelle publication à vérifier',
                $message,
                $payload
            );
        } catch (\Throwable $e) {
            Log::error('[SUPERVISION_NOTIF_PUBLICATION_ERROR] ' . $e->getMessage(), [
                'property_id' => $propriete->id,
            ]);

            return 0;
        }
    }

    /**
     * Notification de supervision : Nouvelle demande de visite physique.
     */
    public function notifyNewVisitRequest(Visite_client $visite): int
    {
        try {
            $visite->loadMissing(['client', 'propriete', 'zone']);
            $superAdmins = $this->resolveSuperAdmins();
            if ($superAdmins->isEmpty()) {
                return 0;
            }

            $reference = 'VIS-' . str_pad((string) $visite->id, 5, '0', STR_PAD_LEFT);
            $eventKey = "vis:{$visite->id}";

            $requester = $visite->client;
            $requesterName = $requester?->full_name ?: ($requester?->email ?? "Utilisateur #{$visite->client_id}");

            $prop = $visite->propriete;
            $typeLabel = match ($prop?->type) {
                'parcelle' => 'Parcelle',
                'chambre' => 'Chambre',
                default => 'Maison',
            };
            $txLabel = $prop?->transaction_type === 'vente' ? 'à vendre' : 'à louer';
            $bienConcerne = "{$typeLabel} {$txLabel}";

            $locParts = array_values(array_filter([$prop?->commune, $prop?->quartier]));
            $localisation = ! empty($locParts) ? implode(', ', $locParts) : ($visite->zone?->commune ?? 'Non précisée');

            $dateFormatee = $visite->scheduled_date
                ? $visite->scheduled_date->format('d/m/Y à H\hi')
                : 'Date à confirmer';

            $message = "Une nouvelle demande de visite physique vient d'être enregistrée.\n"
                . "- Demandeur : {$requesterName}\n"
                . "- Bien concerné : {$bienConcerne}\n"
                . "- Localisation : {$localisation}\n"
                . "- Date souhaitée : {$dateFormatee}\n"
                . "- Référence : {$reference}";

            $payload = [
                'event_key' => $eventKey,
                'category' => 'visites',
                'notification_scope' => 'supervision',
                'entity_type' => 'visite',
                'entity_id' => $visite->id,
                'reference' => $reference,
                'requester_id' => $visite->client_id,
                'requester_name' => $requesterName,
                'property_id' => $visite->property_id,
                'bien_concerne' => $bienConcerne,
                'localisation' => $localisation,
                'date_souhaitee' => $dateFormatee,
                'status' => $visite->status,
                'action_label' => 'Consulter la demande',
                'action_url' => "/super-admin/dashboard?section=visites&subTab=visites&inspectType=visite&inspectId={$visite->id}",
            ];

            return $this->dispatchToSuperAdmins(
                $superAdmins,
                self::TYPE_VISITE,
                $eventKey,
                'Nouvelle demande de visite physique',
                $message,
                $payload
            );
        } catch (\Throwable $e) {
            Log::error('[SUPERVISION_NOTIF_VISITE_ERROR] ' . $e->getMessage(), [
                'visite_id' => $visite->id,
            ]);

            return 0;
        }
    }

    /**
     * Notification de supervision : Nouvelle demande de recherche immobilière.
     */
    public function notifyNewSearchRequest(Demande_client $demande): int
    {
        try {
            $demande->loadMissing(['client', 'zone']);
            $superAdmins = $this->resolveSuperAdmins();
            if ($superAdmins->isEmpty()) {
                return 0;
            }

            $reference = 'REC-' . str_pad((string) $demande->id, 5, '0', STR_PAD_LEFT);
            $eventKey = "rec:{$demande->id}";

            $requester = $demande->client;
            $requesterName = $requester?->full_name ?: ($requester?->email ?? "Utilisateur #{$demande->client_id}");

            $typeLabel = match ($demande->property_type) {
                'parcelle' => 'Parcelle',
                'chambre' => 'Chambre',
                default => 'Maison',
            };
            $txLabel = $demande->transaction_type === 'vente' ? 'Vente' : 'Location';
            $commune = $demande->target_commune ?: 'Non précisée';
            $budget = number_format((float) $demande->budget_max, 0, ',', ' ') . ' FCFA';

            $message = "Une nouvelle demande de recherche immobilière vient d'être soumise.\n"
                . "- Demandeur : {$requesterName}\n"
                . "- Type de bien recherché : {$typeLabel}\n"
                . "- Transaction : {$txLabel}\n"
                . "- Commune : {$commune}\n"
                . "- Budget : {$budget}\n"
                . "- Référence : {$reference}";

            $payload = [
                'event_key' => $eventKey,
                'category' => 'recherches',
                'notification_scope' => 'supervision',
                'entity_type' => 'demande',
                'entity_id' => $demande->id,
                'reference' => $reference,
                'requester_id' => $demande->client_id,
                'requester_name' => $requesterName,
                'property_type' => $demande->property_type,
                'transaction_type' => $demande->transaction_type,
                'commune' => $commune,
                'budget_formate' => $budget,
                'status' => $demande->status,
                'action_label' => 'Consulter la demande',
                'action_url' => "/super-admin/dashboard?section=visites&subTab=demandes&inspectType=demande&inspectId={$demande->id}",
            ];

            return $this->dispatchToSuperAdmins(
                $superAdmins,
                self::TYPE_RECHERCHE,
                $eventKey,
                'Nouvelle demande de recherche immobilière',
                $message,
                $payload
            );
        } catch (\Throwable $e) {
            Log::error('[SUPERVISION_NOTIF_RECHERCHE_ERROR] ' . $e->getMessage(), [
                'demande_id' => $demande->id,
            ]);

            return 0;
        }
    }

    /**
     * Crée la notification interne pour chaque Super Administrateur avec protection anti-doublon stricte.
     *
     * @param  Collection<int, User>  $superAdmins
     * @param  array<string, mixed>  $data
     */
    protected function dispatchToSuperAdmins(
        Collection $superAdmins,
        string $type,
        string $eventKey,
        string $titre,
        string $message,
        array $data
    ): int {
        $sent = 0;

        foreach ($superAdmins as $admin) {
            $alreadyExists = NotificationInterne::query()
                ->where('user_id', $admin->id)
                ->where('type', $type)
                ->latest('id')
                ->limit(100)
                ->get(['id', 'data'])
                ->contains(fn (NotificationInterne $n) => ($n->data['event_key'] ?? null) === $eventKey);

            if ($alreadyExists) {
                continue;
            }

            NotificationInterne::create([
                'user_id' => $admin->id,
                'type' => $type,
                'titre' => $titre,
                'message' => $message,
                'data' => $data,
                'lu' => false,
            ]);

            $sent++;
        }

        return $sent;
    }
}
