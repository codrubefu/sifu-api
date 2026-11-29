<?php

namespace App\Notifications\Models;

use App\Users\Models\Organization;
use App\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Log of every e-mail that reached the mail transport (any mailer, any flow).
 * Written by EmailRateLimiter; not tenant-scoped by a global scope because it is
 * written from workers without an authenticated organization — filter explicitly.
 */
class EmailLog extends Model
{
    public const STATUS_RESERVED = 'reserved';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_UNCERTAIN = 'uncertain';

    public const STATUS_DUPLICATE = 'duplicate';

    protected $fillable = [
        'organization_id', 'user_id', 'mailer', 'type', 'subject', 'recipients', 'idempotency_key',
        'status', 'counted', 'window_start', 'message_id', 'error', 'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'counted' => 'boolean',
            'window_start' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
