<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visit_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('visit_id')->constrained('visite_clients')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('recipient_role', 32); // chef_zone | super_admin
            $table->string('reminder_type', 24);  // 24h | 1h | at_time
            $table->unsignedInteger('schedule_version')->default(1);
            $table->unsignedInteger('assignment_version')->default(0);
            $table->timestamp('scheduled_for_visit_at')->nullable();
            $table->timestamp('scheduled_at')->useCurrent();
            $table->string('status', 20)->default('pending'); // pending | queued | sent | cancelled | failed
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('last_attempted_at')->nullable();
            $table->text('error_message')->nullable();
            $table->string('cancelled_reason', 100)->nullable();
            $table->timestamps();

            $table->unique(
                ['visit_id', 'user_id', 'reminder_type', 'schedule_version', 'assignment_version'],
                'visit_reminders_unique_versioned_recipient'
            );
            $table->index(['status', 'scheduled_at'], 'visit_reminders_dispatch_idx');
            $table->index(['status', 'queued_at'], 'visit_reminders_stale_queued_idx');
            $table->index(['visit_id', 'status'], 'visit_reminders_visit_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visit_reminders');
    }
};
