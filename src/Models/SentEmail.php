<?php

namespace Shakewell\EmailLog\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SentEmail extends Model
{
    use MassPrunable;

    protected $table = 'sent_emails';

    protected $guarded = ['id'];

    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    /** SES event type => status, worst outcome first: a bounce for one recipient outranks a delivery to another. */
    private const OUTCOMES = [
        'Complaint' => 'complained',
        'Bounce' => 'bounced',
        'Reject' => 'rejected',
        'Rendering Failure' => self::FAILED,
        'Delivery' => 'delivered',
    ];

    /**
     * Sets the email's status from the SES events stored for it. Safe to call in any order and any number of times.
     */
    public static function syncStatus(?string $messageId): void
    {
        if (! $messageId) {
            return;
        }

        $types = SentEmailEvent::where('message_id', $messageId)->distinct()->pluck('event_type')->all();

        foreach (self::OUTCOMES as $type => $status) {
            if (in_array($type, $types, true)) {
                static::where('message_id', $messageId)->update(['status' => $status]);

                return;
            }
        }
    }

    /** What SES reported for this email, when SES events are enabled. */
    public function events(): HasMany
    {
        return $this->hasMany(SentEmailEvent::class, 'message_id', 'message_id');
    }

    public function prunable(): Builder
    {
        $days = config('email-log.retention_days');

        return $days
            ? static::where('created_at', '<', now()->subDays((int) $days))
            : static::whereRaw('1 = 0');
    }
}
