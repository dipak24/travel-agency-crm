<?php

namespace App\Jobs;

use App\Models\Subscriber;
use App\Notifications\SubscriptionConfirmation;
use App\Notifications\SubscriptionReconfirm;
use App\Services\Mail\TenantMailer;
use App\Services\Subscriptions;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;

/**
 * Sends a subscriber their thank-you or confirm-resubscription email outside the web request, so a
 * slow mail server never delays the public form. TenantMailer swaps mail config only within this
 * one handle() call (see SendEmailCampaign).
 */
class SendSubscriberEmail implements ShouldQueue
{
    use Queueable;

    public const WELCOME = 'welcome';

    public const CONFIRM = 'confirm';

    public function __construct(public int $subscriberId, public string $kind) {}

    public function handle(Subscriptions $subscriptions, TenantMailer $mailer): void
    {
        $subscriber = Subscriber::query()->withoutGlobalScopes()->with('tenant')->find($this->subscriberId);

        if ($subscriber === null || $subscriber->tenant === null || $subscriber->tenant->status === 'suspended') {
            return;
        }

        app(TenantContext::class)->wrap($subscriber->tenant, function () use ($subscriber, $subscriptions, $mailer): void {
            $mailer->send(
                $subscriber->tenant_id,
                Notification::route('mail', $subscriber->email),
                $this->kind === self::CONFIRM
                    ? new SubscriptionReconfirm($subscriber, $subscriptions->confirmUrl($subscriber))
                    : new SubscriptionConfirmation($subscriber, $subscriptions->unsubscribeUrl($subscriber)),
                $subscriber,
            );
        });
    }
}
