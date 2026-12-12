<?php

namespace App\Services\Mail;

use App\Contracts\UnstoredEmail;
use App\Models\CommunicationLog;
use Filament\Models\Contracts\HasName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Writes the communication log. The rendered subject and body are picked up from the mailer's
 * MessageSending event, so callers only say who was emailed and how it went. Registered as a
 * singleton (AppServiceProvider) so the event and the caller see the same captured message.
 */
class CommunicationLogger
{
    private ?Email $message = null;

    public function begin(): void
    {
        $this->message = null;
    }

    public function capture(MessageSending $event): void
    {
        $this->message = $event->message;
    }

    public function record(?int $tenantId, object $notifiable, Notification $notification, ?Throwable $error, ?Model $related = null): void
    {
        $message = $this->message;
        $this->message = null;

        // A failure to write the log must never break the action the email belongs to.
        rescue(function () use ($tenantId, $notifiable, $notification, $error, $related, $message): void {
            [$email, $name] = $this->recipient($notifiable);

            CommunicationLog::query()->create([
                'tenant_id' => $tenantId,
                'recipient_email' => $email,
                'recipient_name' => $name ?? $related?->getAttribute('full_name'),
                'type' => Str::snake(class_basename($notification)),
                'subject' => $message === null ? null : Str::limit((string) $message->getSubject(), 250),
                'body_html' => $notification instanceof UnstoredEmail || $message === null ? null : (string) $message->getHtmlBody(),
                'related_type' => $related?->getMorphClass(),
                'related_id' => $related?->getKey(),
                ...$this->outcome($error),
            ]);
        });
    }

    /**
     * @return array{status: string, error: ?string, sent_at: ?Carbon}
     */
    public function outcome(?Throwable $error): array
    {
        return [
            'status' => $error === null ? CommunicationLog::STATUS_SENT : CommunicationLog::STATUS_FAILED,
            'error' => $error === null ? null : Str::limit($error->getMessage(), 1000),
            'sent_at' => $error === null ? now() : null,
        ];
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function recipient(object $notifiable): array
    {
        $route = method_exists($notifiable, 'routeNotificationFor')
            ? $notifiable->routeNotificationFor('mail')
            : ($notifiable->email ?? null);

        $email = is_array($route)
            ? (string) (is_string(array_key_first($route)) ? array_key_first($route) : reset($route))
            : (string) $route;

        $name = $notifiable instanceof HasName ? $notifiable->getFilamentName() : ($notifiable->name ?? null);

        return [$email, $name];
    }
}
