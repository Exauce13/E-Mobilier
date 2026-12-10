<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VisitReminder extends Model
{
    use HasFactory;

    public const TYPE_24H = '24h';
    public const TYPE_1H = '1h';
    public const TYPE_AT_TIME = 'at_time';

    public const ROLE_CHEF_ZONE = 'chef_zone';
    public const ROLE_SUPER_ADMIN = 'super_admin';

    public const STATUS_PENDING = 'pending';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_SENT = 'sent';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_FAILED = 'failed';

    protected $table = 'visit_reminders';

    protected $fillable = [
        'visit_id',
        'user_id',
        'recipient_role',
        'reminder_type',
        'schedule_version',
        'assignment_version',
        'scheduled_for_visit_at',
        'scheduled_at',
        'status',
        'queued_at',
        'sent_at',
        'attempts',
        'last_attempted_at',
        'error_message',
        'cancelled_reason',
    ];

    protected function casts(): array
    {
        return [
            'schedule_version' => 'integer',
            'assignment_version' => 'integer',
            'scheduled_for_visit_at' => 'datetime',
            'scheduled_at' => 'datetime',
            'queued_at' => 'datetime',
            'sent_at' => 'datetime',
            'last_attempted_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function visite(): BelongsTo
    {
        return $this->belongsTo(Visite_client::class, 'visit_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function idempotencyKey(): string
    {
        return sprintf(
            'visit_reminder:%d:%d:%s:sv%d:av%d',
            $this->visit_id,
            $this->user_id,
            $this->reminder_type,
            $this->schedule_version,
            $this->assignment_version
        );
    }
}
