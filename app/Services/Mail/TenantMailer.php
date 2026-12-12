<?php

namespace App\Services\Mail;

use App\Models\CommunicationLog;
use App\Models\EmailCampaignRecipient;
use App\Models\PlatformMailSetting;
use App\Models\TenantMailSetting;
use App\Notifications\ResentEmail;
use App\Services\Subscriptions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Throwable;

/**
 * Routes an outbound notification through the right SMTP account: the notifiable's own tenant
 * settings when that tenant has enabled its own (App\Filament\Tenant\Pages\MailSettings), falling
 * back to the platform-wide settings a Super Admin configures (App\Filament\Pages\MailSettings),
 * and finally to whatever this app's own .env-configured default mailer is if neither exists.
 * The two settings tables are entirely separate storage — this is only a sensible default while a
 * tenant hasn't set up their own, not a merge of the two.
 *
 * Every notification in this app sends synchronously (none implement ShouldQueue), so swapping
 * mail.default/mail.from for the duration of one notify() call and restoring it in a finally block
 * is safe — it never leaks into another tenant's request or a reused queue-worker process.
 *
 * A delivery failure (bad tenant-configured SMTP host/credentials, connection timeout, etc.) is
 * caught and logged here rather than left to propagate — a broken mail account must never abort
 * the business action a notification rides along with (saving a booking/invoice, purchasing a gift
 * voucher). send() returns false on failure so a caller whose whole point is sending mail (send a
 * test email, email an invoice, send a payment link) can still tell the user it didn't go out.
 */
class TenantMailer
{
    /**
     * Sends and records the email in the communication log. `$related` is what the email was about.
     */
    public function send(?int $tenantId, object $notifiable, Notification $notification, ?Model $related = null): bool
    {
        $logger = app(CommunicationLogger::class);
        $logger->begin();

        $error = $this->deliver($tenantId, $notifiable, $notification);
        $logger->record($tenantId, $notifiable, $notification, $error, $related);

        return $error === null;
    }

    /**
     * Sends a failed email from the log again, updating that entry. Returns false when it can't be
     * resent (no stored content, the recipient unsubscribed since) or fails again.
     */
    public function resend(CommunicationLog $log): bool
    {
        if (! $log->isResendable()) {
            return false;
        }

        if ($log->type === CommunicationLog::TYPE_CAMPAIGN && app(Subscriptions::class)->isSuppressed($log->tenant_id, $log->recipient_email)) {
            return false;
        }

        // Claimed first, so two clicks can't send it twice.
        $claimed = CommunicationLog::query()
            ->whereKey($log->getKey())
            ->where('status', CommunicationLog::STATUS_FAILED)
            ->update(['status' => CommunicationLog::STATUS_SENDING]);

        if ($claimed === 0) {
            return false;
        }

        $error = $this->deliver($log->tenant_id, NotificationFacade::route('mail', $log->recipient_email), new ResentEmail((string) $log->subject, (string) $log->body_html));

        DB::transaction(function () use ($log, $error): void {
            $log->forceFill([...app(CommunicationLogger::class)->outcome($error), 'attempts' => $log->attempts + 1])->save();

            if ($error === null) {
                $this->markRelatedSent($log->related);
            }
        });

        return $error === null;
    }

    private function markRelatedSent(?Model $related): void
    {
        if ($related instanceof EmailCampaignRecipient && $related->status === 'failed') {
            $related->update(['status' => 'sent', 'sent_at' => now()]);
            $related->campaign()->increment('sent_count');
            $related->campaign()->decrement('failed_count');
        }

        if ($related !== null && $related->getAttribute('review_token') !== null && $related->getAttribute('review_requested_at') === null) {
            $related->forceFill(['review_requested_at' => now()])->saveQuietly();
        }
    }

    private function deliver(?int $tenantId, object $notifiable, Notification $notification): ?Throwable
    {
        $original = ['mail.default' => config('mail.default'), 'mail.from' => config('mail.from')];
        $configured = $this->configureMailerFor($tenantId);

        try {
            $notifiable->notify($notification);

            return null;
        } catch (Throwable $e) {
            Log::error('Outbound mail failed to send.', [
                'tenant_id' => $tenantId,
                'notifiable' => $notifiable::class,
                'notification' => $notification::class,
                'message' => $e->getMessage(),
            ]);

            return $e;
        } finally {
            if ($configured) {
                config($original);
            }
        }
    }

    /**
     * Registers the SMTP mailer the tenant (or, failing that, the platform) has enabled, WITHOUT
     * switching the app's default mailer, and returns its name and from-address — or null when
     * neither has SMTP enabled (the .env default applies). For a MailMessage that picks its own
     * mailer via ->mailer()/->from(), such as a queued notification that vendor code sends with
     * ->notify() and so can't be routed through send() (see PasswordResetRequested). Nothing global
     * is left switched, so this is safe inside a reused queue worker.
     *
     * @return array{mailer: string, from_address: ?string, from_name: ?string}|null
     */
    public function registerMailerFor(?int $tenantId): ?array
    {
        $settings = $tenantId ? $this->tenantSettings($tenantId) : null;
        $settings ??= $this->platformSettings();

        if (! $settings) {
            return null;
        }

        $mailerName = $settings instanceof TenantMailSetting
            ? "tenant_dynamic_{$settings->tenant_id}"
            : 'platform_dynamic';

        $credentials = $settings->credentials ?? [];

        config([
            "mail.mailers.{$mailerName}" => [
                'transport' => 'smtp',
                'host' => $credentials['host'] ?? null,
                'port' => $credentials['port'] ?? null,
                'username' => $credentials['username'] ?? null,
                'password' => $credentials['password'] ?? null,
                'encryption' => $credentials['encryption'] ?: null,
            ],
        ]);

        // The mail manager caches resolved mailers by name — drop it so edited credentials apply.
        app('mail.manager')->purge($mailerName);

        return ['mailer' => $mailerName, 'from_address' => $settings->from_address, 'from_name' => $settings->from_name];
    }

    private function configureMailerFor(?int $tenantId): bool
    {
        $mailer = $this->registerMailerFor($tenantId);

        if ($mailer === null) {
            return false;
        }

        config([
            'mail.default' => $mailer['mailer'],
            'mail.from' => ['address' => $mailer['from_address'], 'name' => $mailer['from_name']],
        ]);

        return true;
    }

    private function tenantSettings(int $tenantId): ?TenantMailSetting
    {
        return TenantMailSetting::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('enabled', true)
            ->first();
    }

    private function platformSettings(): ?PlatformMailSetting
    {
        return PlatformMailSetting::query()->where('enabled', true)->first();
    }
}
