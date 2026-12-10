<?php

namespace App\Services;

use App\Models\DemandeDemasquage;
use App\Models\User;
use App\Models\Visite_client;
use App\Models\VisitReminder;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class VisitReminderService
{
    public function __construct(
        protected SuperAdminSupervisionNotificationService $supervisionService
    ) {}

    /**
     * Détermine si une visite est éligible à la génération et à l'envoi de rappels.
     */
    public function isVisitEligible(Visite_client $visite): bool
    {
        if ($visite->status !== 'confirmed' || $visite->scheduled_date === null) {
            return false;
        }

        if (config('emobilier.visit_reminders.require_paid_fee', false) && ! $visite->is_fee_paid) {
            return false;
        }

        return true;
    }

    /**
     * Synchronise les rappels après une planification, replanification ou confirmation de visite.
     */
    public function syncForScheduledVisit(Visite_client $visite, bool $incrementScheduleVersion = true): void
    {
        DB::transaction(function () use ($visite, $incrementScheduleVersion) {
            $lockedVisite = Visite_client::whereKey($visite->id)->lockForUpdate()->first();
            if (! $lockedVisite) {
                return;
            }

            if ($incrementScheduleVersion) {
                $lockedVisite->schedule_version = ((int) ($lockedVisite->schedule_version ?: 0)) + 1;
                $lockedVisite->save();
            }

            // Invalider les anciens rappels non encore envoyés
            $this->cancelPendingReminders($lockedVisite, 'rescheduled');

            if (! $this->isVisitEligible($lockedVisite)) {
                return;
            }

            $scheduleVersion = (int) ($lockedVisite->schedule_version ?: 1);
            $assignmentVersion = (int) ($lockedVisite->assignment_version ?: 1);

            if ($lockedVisite->chef_zone_id) {
                $this->createRemindersForRecipient(
                    $lockedVisite,
                    (int) $lockedVisite->chef_zone_id,
                    VisitReminder::ROLE_CHEF_ZONE,
                    $scheduleVersion,
                    $assignmentVersion
                );
            }

            foreach ($this->supervisionService->resolveSuperAdmins() as $superAdmin) {
                $this->createRemindersForRecipient(
                    $lockedVisite,
                    (int) $superAdmin->id,
                    VisitReminder::ROLE_SUPER_ADMIN,
                    $scheduleVersion,
                    0
                );
            }
        });
    }

    /**
     * Réaffecte les rappels futurs du Chef de zone lors d'un changement d'affectation.
     */
    public function syncForAssignmentChange(Visite_client $visite): void
    {
        DB::transaction(function () use ($visite) {
            $lockedVisite = Visite_client::whereKey($visite->id)->lockForUpdate()->first();
            if (! $lockedVisite) {
                return;
            }

            $lockedVisite->assignment_version = ((int) ($lockedVisite->assignment_version ?: 0)) + 1;
            $lockedVisite->save();

            // Annuler uniquement les rappels en attente de l'ancien Chef de zone
            VisitReminder::query()
                ->where('visit_id', $lockedVisite->id)
                ->where('recipient_role', VisitReminder::ROLE_CHEF_ZONE)
                ->whereIn('status', [VisitReminder::STATUS_PENDING, VisitReminder::STATUS_QUEUED])
                ->update([
                    'status' => VisitReminder::STATUS_CANCELLED,
                    'cancelled_reason' => 'chef_changed',
                    'queued_at' => null,
                ]);

            if (! $this->isVisitEligible($lockedVisite)) {
                return;
            }

            $scheduleVersion = (int) ($lockedVisite->schedule_version ?: 1);
            $assignmentVersion = (int) $lockedVisite->assignment_version;

            if ($lockedVisite->chef_zone_id) {
                $this->createRemindersForRecipient(
                    $lockedVisite,
                    (int) $lockedVisite->chef_zone_id,
                    VisitReminder::ROLE_CHEF_ZONE,
                    $scheduleVersion,
                    $assignmentVersion
                );
            }

            // S'assurer que les Super Admins ont bien leurs rappels si la visite était déjà confirmée
            foreach ($this->supervisionService->resolveSuperAdmins() as $superAdmin) {
                $this->createRemindersForRecipient(
                    $lockedVisite,
                    (int) $superAdmin->id,
                    VisitReminder::ROLE_SUPER_ADMIN,
                    $scheduleVersion,
                    0
                );
            }
        });
    }

    /**
     * Annule tous les rappels futurs d'une visite (annulation, clôture, report, etc.).
     */
    public function cancelPendingReminders(Visite_client $visite, string $reason = 'visit_cancelled'): int
    {
        return VisitReminder::query()
            ->where('visit_id', $visite->id)
            ->whereIn('status', [VisitReminder::STATUS_PENDING, VisitReminder::STATUS_QUEUED])
            ->update([
                'status' => VisitReminder::STATUS_CANCELLED,
                'cancelled_reason' => $reason,
                'queued_at' => null,
            ]);
    }

    /**
     * Construit le titre, le message et les métadonnées de notification adaptés au rôle du destinataire.
     *
     * @return array{type: string, titre: string, message: string, data: array<string, mixed>}
     */
    public function buildNotificationPayload(VisitReminder $reminder, Visite_client $visite, User $recipient): array
    {
        $visite->loadMissing(['client', 'propriete.zone', 'chefDeZone', 'zone']);

        $businessTz = (string) config('emobilier.business_timezone', 'Africa/Porto-Novo');
        $visitDateLocal = $visite->scheduled_date?->copy()->timezone($businessTz);
        $dateFormatee = $visitDateLocal ? $visitDateLocal->format('d/m/Y à H:i') : 'Non précisée';

        $reference = 'VIS-' . str_pad((string) $visite->id, 5, '0', STR_PAD_LEFT);
        $prop = $visite->propriete;
        $typeLabel = match ($prop?->type) {
            'parcelle' => 'Parcelle',
            'chambre' => 'Chambre',
            default => 'Maison',
        };
        $txLabel = ($prop?->transaction_type === 'vente') ? 'en vente' : 'en location';
        $bienConcerne = $prop ? "Bien #{$prop->id} — {$typeLabel} {$txLabel}" : "Bien #{$visite->property_id}";

        $zoneNom = $visite->zone?->nom ?? $prop?->zone?->nom ?? $prop?->commune ?? 'Zone non précisée';
        $localisation = implode(', ', array_filter([$prop?->quartier, $prop?->commune])) ?: $zoneNom;

        // Respect strict du masquage client selon le rôle et le démasquage temporaire
        $canViewClientClear = false;
        if ($recipient->isSuperAdminPrincipal()) {
            $canViewClientClear = true;
        } elseif ($reminder->recipient_role === VisitReminder::ROLE_CHEF_ZONE) {
            $canViewClientClear = DemandeDemasquage::hasActiveAccess($recipient->id, 'visite', $visite->id);
        }

        $clientLabel = ($canViewClientClear && $visite->client)
            ? ($visite->client->full_name ?: $visite->client->email)
            : "Visiteur #{$visite->id} (Masqué)";

        $delayLabel = match ($reminder->reminder_type) {
            VisitReminder::TYPE_24H => 'dans 24 heures',
            VisitReminder::TYPE_1H => 'dans 1 heure',
            default => 'maintenant (heure du rendez-vous)',
        };

        $titre = match ($reminder->reminder_type) {
            VisitReminder::TYPE_24H => "Rappel J-1 : Visite {$reference} demain à {$visitDateLocal?->format('H:i')}",
            VisitReminder::TYPE_1H => "Rappel H-1 : Visite {$reference} dans 1 heure",
            default => "Rappel RDV : Visite {$reference} prévue maintenant",
        };

        $chefNom = $visite->chefDeZone
            ? ($visite->chefDeZone->full_name ?: $visite->chefDeZone->email)
            : 'Non assigné';

        $lines = [
            "Rappel automatique : la visite physique {$reference} est prévue {$delayLabel}.",
            "- Référence : {$reference}",
            "- Bien concerné : {$bienConcerne} ({$localisation})",
            "- Date et heure ({$businessTz}) : {$dateFormatee}",
            "- Zone : {$zoneNom}",
            "- Client : {$clientLabel}",
        ];

        if ($reminder->recipient_role === VisitReminder::ROLE_SUPER_ADMIN) {
            $lines[] = "- Chef de zone responsable : {$chefNom}";
        }

        return [
            'type' => 'rappel_visite_' . $reminder->reminder_type,
            'titre' => $titre,
            'message' => implode("\n", $lines),
            'data' => [
                'visit_reminder_id' => $reminder->id,
                'visite_id' => $visite->id,
                'reference_visite' => $reference,
                'reminder_type' => $reminder->reminder_type,
                'schedule_version' => $reminder->schedule_version,
                'assignment_version' => $reminder->assignment_version,
                'scheduled_date' => $visite->scheduled_date?->toIso8601String(),
                'scheduled_date_local' => $dateFormatee,
                'timezone' => $businessTz,
                'bien_concerne' => $bienConcerne,
                'zone_nom' => $zoneNom,
                'client_label' => $clientLabel,
                'chef_de_zone_nom' => $chefNom,
                'action_label' => 'Voir la visite',
                'action_url' => "/admin?tab=visites&visiteId={$visite->id}",
            ],
        ];
    }

    protected function createRemindersForRecipient(
        Visite_client $visite,
        int $userId,
        string $recipientRole,
        int $scheduleVersion,
        int $assignmentVersion
    ): void {
        $visitAtUtc = $visite->scheduled_date instanceof Carbon
            ? $visite->scheduled_date->copy()->utc()
            : Carbon::parse($visite->scheduled_date)->utc();

        $nowUtc = now()->utc();

        $offsets = [
            VisitReminder::TYPE_24H => $visitAtUtc->copy()->subHours(24),
            VisitReminder::TYPE_1H => $visitAtUtc->copy()->subHour(),
            VisitReminder::TYPE_AT_TIME => $visitAtUtc->copy(),
        ];

        foreach ($offsets as $type => $triggerAtUtc) {
            if ($triggerAtUtc->lessThanOrEqualTo($nowUtc)) {
                continue;
            }

            VisitReminder::firstOrCreate(
                [
                    'visit_id' => $visite->id,
                    'user_id' => $userId,
                    'reminder_type' => $type,
                    'schedule_version' => $scheduleVersion,
                    'assignment_version' => $assignmentVersion,
                ],
                [
                    'recipient_role' => $recipientRole,
                    'scheduled_for_visit_at' => $visitAtUtc,
                    'scheduled_at' => $triggerAtUtc,
                    'status' => VisitReminder::STATUS_PENDING,
                    'attempts' => 0,
                ]
            );
        }
    }
}
