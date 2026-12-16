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
 * Writes a "pending" row before each send and settles it as "sent" or "failed". Bound as a singleton: a send is
 * synchronous, so the row in flight is simply the last one written.
 */
class LogSentEmail
{
    /** The row for the send in progress, until the transport accepts it or the send is given up on. */
    private ?int $pending = null;

    public function sending(MessageSending $event): void
    {
        if (! config('email-log.enabled')) {
            return;
        }

        // A send that never reached MessageSent (see failed()) must not be settled by this one.
        $this->failed();

        // A logging failure must never stop the email.
        try {
            $this->pending = SentEmail::create(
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
            $messageId = $message->getHeaders()->get('X-SES-Message-ID')?->getBodyAsString() ?? $event->sent->getMessageId();
            $id = $this->pending;
            $this->pending = null;

            // No pending row when writing it failed: record the email now instead.
            SentEmail::updateOrCreate(['id' => $id], $this->attributes($message, $event->data) + [
                'message_id' => $messageId,
                'status' => SentEmail::SENT,
            ]);

            // SES's Send and Delivery events can arrive before this row has its message id.
            SentEmail::syncStatus($messageId);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Settles the send in progress as failed. Laravel has no "mail failed" event, so the service provider calls this
     * when a queued job throws (with the error) and when the request or command ends (without one). A send that
     * another MessageSending listener cancelled also ends up here, with no error.
     */
    public function failed(?Throwable $e = null): void
    {
        if ($this->pending === null) {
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

        $this->pending = null;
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
