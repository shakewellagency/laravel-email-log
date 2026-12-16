<?php

namespace Shakewell\EmailLog\Listeners;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Str;
use Shakewell\EmailLog\Models\SentEmail;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Writes a "pending" row before each send and settles it as "sent" or "failed". Bound as a singleton.
 *
 * Rows in flight are kept on a stack, not keyed by message: the transport clones the message, so MessageSent never
 * carries the instance MessageSending saw. A send is synchronous, so the one that finishes is always the last one
 * started, including a send made from inside another send's listener.
 */
class LogSentEmail
{
    /** @var int[] Rows for sends that have started and not yet been accepted, oldest first. */
    private array $pending = [];

    public function sending(MessageSending $event): void
    {
        if (! config('email-log.enabled')) {
            return;
        }

        // A logging failure must never stop the email.
        try {
            $this->pending[] = SentEmail::create(
                $this->attributes($event->message, $event->data) + ['status' => SentEmail::PENDING]
            )->id;
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function handle(MessageSent $event): void
    {
        if (! config('email-log.enabled')) {
            return;
        }

        // The email has already been sent: a logging failure must not surface as a failed send.
        try {
            $message = $event->message;
            $sent = [
                'message_id' => $message->getHeaders()->get('X-SES-Message-ID')?->getBodyAsString() ?? $event->sent->getMessageId(),
                'status' => SentEmail::SENT,
            ];
            $id = array_pop($this->pending);

            // No pending row when writing it failed: record the email now instead.
            if ($id === null || ! SentEmail::whereKey($id)->update($sent)) {
                SentEmail::create($this->attributes($message, $event->data) + $sent);
            }

            // SES's Send and Delivery events can arrive before this row has its message id.
            SentEmail::syncStatus($sent['message_id']);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Settles every send still in flight as failed. Laravel has no "mail failed" event, so the service provider calls
     * this at each boundary where no send can still be running: when a queued job throws (with the error), when one
     * finishes, and when the request or command ends. A send that another MessageSending listener cancelled also
     * ends up here, with no error.
     */
    public function failed(?Throwable $e = null): void
    {
        if ($this->pending === []) {
            return;
        }

        try {
            SentEmail::whereKey($this->pending)->update([
                'status' => SentEmail::FAILED,
                'error' => $e ? Str::limit($e->getMessage(), 1000) : null,
            ]);
        } catch (Throwable $e) {
            report($e);
        }

        $this->pending = [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(Email $message, array $data): array
    {
        return [
            'date' => now(),
            'from' => $this->addresses($message->getFrom()),
            'to' => $this->addresses($message->getTo()),
            'cc' => $this->addresses($message->getCc()),
            'bcc' => $this->addresses($message->getBcc()),
            'subject' => Str::limit((string) $message->getSubject(), 252),
            'body' => (string) ($message->getHtmlBody() ?? $message->getTextBody() ?? ''),
            'mailable' => $data['__laravel_notification'] ?? $data['__laravel_mailable'] ?? null,
        ];
    }

    /**
     * @param  Address[]  $addresses
     */
    private function addresses(array $addresses): ?string
    {
        // Same "Name <address>" format dcblogdev/laravel-sent-emails wrote, so existing lookups keep matching.
        return $addresses === [] ? null : implode(', ', array_map(
            fn (Address $address) => $address->getName() === '' ? $address->getAddress() : "{$address->getName()} <{$address->getAddress()}>",
            $addresses,
        ));
    }
}
