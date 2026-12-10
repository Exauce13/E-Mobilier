<?php

namespace App\Console\Commands;

use App\Jobs\SendVisitReminderJob;
use App\Models\VisitReminder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class DispatchVisitRemindersCommand extends Command
{
    protected $signature = 'visits:dispatch-reminders';

    protected $description = 'Récupère les rappels bloqués en file et dispatche les rappels de visites arrivés à échéance.';

    public function handle(): int
    {
        $recovered = $this->recoverStaleQueuedReminders();
        $dispatched = $this->dispatchDueReminders();

        $this->info("Rappels récupérés : {$recovered} | Rappels mis en file : {$dispatched}");

        return self::SUCCESS;
    }

    protected function recoverStaleQueuedReminders(): int
    {
        $staleMinutes = max(1, (int) config('emobilier.visit_reminders.stale_queued_minutes', 5));
        $maxAttempts = max(1, (int) config('emobilier.visit_reminders.max_attempts', 3));
        $threshold = now()->subMinutes($staleMinutes);

        $staleIds = VisitReminder::query()
            ->where('status', VisitReminder::STATUS_QUEUED)
            ->whereNotNull('queued_at')
            ->where('queued_at', '<=', $threshold)
            ->limit(200)
            ->pluck('id');

        $count = 0;

        foreach ($staleIds as $id) {
            DB::transaction(function () use ($id, $maxAttempts, &$count) {
                $reminder = VisitReminder::whereKey($id)->lockForUpdate()->first();
                if (! $reminder || $reminder->status !== VisitReminder::STATUS_QUEUED) {
                    return;
                }

                if ($reminder->sent_at !== null) {
                    $reminder->update([
                        'status' => VisitReminder::STATUS_SENT,
                        'queued_at' => null,
                    ]);

                    return;
                }

                if ((int) $reminder->attempts < $maxAttempts) {
                    $reminder->update([
                        'status' => VisitReminder::STATUS_PENDING,
                        'queued_at' => null,
                    ]);
                    Log::warning('[VISIT_REMINDER_RECOVERED] Rappel bloqué en queued remis en pending.', [
                        'reminder_id' => $reminder->id,
                        'visit_id' => $reminder->visit_id,
                    ]);
                    $count++;
                } else {
                    $reminder->update([
                        'status' => VisitReminder::STATUS_FAILED,
                        'queued_at' => null,
                        'error_message' => 'Timeout ou arrêt du Worker en statut queued après le nombre maximal de tentatives.',
                    ]);
                }
            });
        }

        return $count;
    }

    protected function dispatchDueReminders(): int
    {
        $dueIds = VisitReminder::query()
            ->where('status', VisitReminder::STATUS_PENDING)
            ->where('scheduled_at', '<=', now())
            ->orderBy('scheduled_at')
            ->limit(200)
            ->pluck('id');

        $dispatched = 0;

        foreach ($dueIds as $id) {
            try {
                $payload = DB::transaction(function () use ($id) {
                    $reminder = VisitReminder::whereKey($id)->lockForUpdate()->first();
                    if (! $reminder || $reminder->status !== VisitReminder::STATUS_PENDING || $reminder->scheduled_at->isFuture()) {
                        return null;
                    }

                    $reminder->update([
                        'status' => VisitReminder::STATUS_QUEUED,
                        'queued_at' => now(),
                    ]);

                    return [
                        $reminder->id,
                        (int) $reminder->schedule_version,
                        (int) $reminder->assignment_version,
                    ];
                });

                if ($payload !== null) {
                    SendVisitReminderJob::dispatch(...$payload)->onQueue('reminders');
                    $dispatched++;
                }
            } catch (Throwable $e) {
                VisitReminder::whereKey($id)
                    ->where('status', VisitReminder::STATUS_QUEUED)
                    ->update([
                        'status' => VisitReminder::STATUS_PENDING,
                        'queued_at' => null,
                        'error_message' => mb_substr($e->getMessage(), 0, 500),
                    ]);

                Log::error('[VISIT_REMINDER_DISPATCH_ERROR] Échec du dispatch du rappel.', [
                    'reminder_id' => $id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $dispatched;
    }
}
