<?php

namespace App\Jobs;

use App\Models\NotificationInterne;
use App\Models\VisitReminder;
use App\Services\VisitReminderService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendVisitReminderJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900];

    public int $timeout = 90;

    public function __construct(
        public int $reminderId,
        public int $scheduleVersion,
        public int $assignmentVersion
    ) {}

    public function handle(VisitReminderService $reminderService): void
    {
        $lock = Cache::lock("visit_reminder:{$this->reminderId}", 30);

        if (! $lock->get()) {
            $this->release(10);

            return;
        }

        try {
            DB::transaction(function () use ($reminderService) {
                $reminder = VisitReminder::whereKey($this->reminderId)->lockForUpdate()->first();

                if (! $reminder) {
                    return;
                }

                // Idempotence : déjà envoyé ou annulé
                if ($reminder->sent_at !== null || ! in_array($reminder->status, [VisitReminder::STATUS_PENDING, VisitReminder::STATUS_QUEUED], true)) {
                    return;
                }

                $reminder->increment('attempts');
                $reminder->last_attempted_at = now();
                $reminder->save();

                $visite = $reminder->visite()->with(['client', 'propriete.zone', 'chefDeZone', 'zone'])->first();
                $recipient = $reminder->recipient()->with('roles')->first();

                // 5 vérifications strictes avant envoi
                if (! $this->passesEligibilityChecks($reminder, $visite, $recipient, $reminderService)) {
                    $reminder->update([
                        'status' => VisitReminder::STATUS_CANCELLED,
                        'cancelled_reason' => 'stale_or_ineligible',
                        'queued_at' => null,
                    ]);

                    return;
                }

                $payload = $reminderService->buildNotificationPayload($reminder, $visite, $recipient);
                $idempotencyKey = $reminder->idempotencyKey();

                try {
                    NotificationInterne::firstOrCreate(
                        ['idempotency_key' => $idempotencyKey],
                        [
                            'user_id' => $recipient->id,
                            'type' => $payload['type'],
                            'titre' => $payload['titre'],
                            'message' => $payload['message'],
                            'data' => $payload['data'],
                            'lu' => false,
                        ]
                    );
                } catch (UniqueConstraintViolationException) {
                    // Une notification avec cette clé d'idempotence existe déjà : ne pas dupliquer
                }

                $reminder->update([
                    'status' => VisitReminder::STATUS_SENT,
                    'sent_at' => now(),
                    'queued_at' => null,
                    'error_message' => null,
                ]);
            });
        } finally {
            $lock->release();
        }
    }

    public function failed(Throwable $exception): void
    {
        VisitReminder::whereKey($this->reminderId)
            ->where('status', '!=', VisitReminder::STATUS_SENT)
            ->update([
                'status' => VisitReminder::STATUS_FAILED,
                'queued_at' => null,
                'error_message' => mb_substr($exception->getMessage(), 0, 2000),
            ]);

        Log::error('[VISIT_REMINDER_FAILED] Échec définitif du rappel', [
            'reminder_id' => $this->reminderId,
            'error' => $exception->getMessage(),
        ]);
    }

    protected function passesEligibilityChecks(
        VisitReminder $reminder,
        mixed $visite,
        mixed $recipient,
        VisitReminderService $reminderService
    ): bool {
        // 1. Visite existante & éligible (confirmed + scheduled_date)
        if (! $visite || ! $reminderService->isVisitEligible($visite)) {
            return false;
        }

        // 2. Version de programmation & date exacte correspondantes
        if ((int) $visite->schedule_version !== $this->scheduleVersion) {
            return false;
        }

        if ($reminder->scheduled_for_visit_at && ! $visite->scheduled_date->equalTo($reminder->scheduled_for_visit_at)) {
            return false;
        }

        // 3. Destinataire actif
        if (! $recipient || ! $recipient->isActif()) {
            return false;
        }

        // 4. Cohérence du rôle et de l'affectation
        if ($reminder->recipient_role === VisitReminder::ROLE_CHEF_ZONE) {
            return (int) $visite->chef_zone_id === (int) $recipient->id
                && (int) $visite->assignment_version === $this->assignmentVersion;
        }

        if ($reminder->recipient_role === VisitReminder::ROLE_SUPER_ADMIN) {
            return $recipient->isSuperAdminPrincipal() || $recipient->isSuperAdminTechnique();
        }

        return false;
    }
}
