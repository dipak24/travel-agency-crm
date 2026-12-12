<?php

namespace App\Services;

use App\Enums\SubscriberStatus;
use App\Jobs\SendSubscriberEmail;
use App\Models\EmailUnsubscribe;
use App\Models\Subscriber;
use App\Support\AgencySubdomain;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * The subscription policy, and the only place a subscriber's status changes.
 *
 * `email_unsubscribes` is the agency's one opt-out list for all marketing mail (customers, staff,
 * leads and subscribers). Unsubscribing adds to it; only the owner of the address confirming from
 * their inbox removes it, so nobody can opt somebody else back in through the public form. A
 * subscriber staff deactivated stays inactive whatever the public form says.
 */
class Subscriptions
{
    private const CONFIRM_LINK_DAYS = 7;

    public function isSuppressed(?int $tenantId, ?string $email): bool
    {
        if (blank($email)) {
            return false;
        }

        return EmailUnsubscribe::query()
            ->where('tenant_id', $tenantId)
            ->where('email', Str::lower(trim($email)))
            ->exists();
    }

    /**
     * A submission from the public website, within the agency's tenant context. It deliberately
     * returns nothing: the caller answers the same way whether or not the address was known.
     *
     * @param  array{full_name?: ?string, email: string, country_id?: ?int, mobile_dial_code?: ?string, mobile_number?: ?string}  $data
     */
    public function subscribe(array $data): void
    {
        $email = Subscriber::normaliseEmail($data['email']);

        $subscriber = Subscriber::query()->createOrFirst(['email' => $email], [...$data, 'email' => $email]);

        if ($subscriber->status === SubscriberStatus::Unsubscribed) {
            $this->requestConfirmation($subscriber);

            return;
        }

        if ($subscriber->wasRecentlyCreated) {
            $this->sendWelcome($subscriber);
        }
    }

    public function sendWelcome(Subscriber $subscriber): void
    {
        SendSubscriberEmail::dispatch($subscriber->getKey(), SendSubscriberEmail::WELCOME)->afterCommit();
    }

    /**
     * Emails the link that resubscribes. At most one an hour per subscriber, so the public form
     * can't be used to flood someone's inbox.
     */
    public function requestConfirmation(Subscriber $subscriber): bool
    {
        if (! Cache::add("subscriber-confirmation:{$subscriber->getKey()}", true, now()->addHour())) {
            return false;
        }

        SendSubscriberEmail::dispatch($subscriber->getKey(), SendSubscriberEmail::CONFIRM)->afterCommit();

        return true;
    }

    /**
     * The owner of the address confirmed they want to subscribe again.
     */
    public function resubscribe(Subscriber $subscriber): void
    {
        if ($subscriber->status !== SubscriberStatus::Unsubscribed) {
            return;
        }

        DB::transaction(function () use ($subscriber): void {
            EmailUnsubscribe::query()
                ->where('tenant_id', $subscriber->tenant_id)
                ->where('email', $subscriber->email)
                ->delete();

            $subscriber->forceFill([
                'status' => SubscriberStatus::Active,
                'subscribed_at' => now(),
                'unsubscribed_at' => null,
            ])->save();
        });

        $this->sendWelcome($subscriber);
    }

    /**
     * Opts an address out of one agency's marketing mail, whether or not it is a subscriber.
     */
    public function unsubscribeEmail(?int $tenantId, string $email, string $source): void
    {
        $email = Str::lower(trim($email));

        DB::transaction(function () use ($tenantId, $email, $source): void {
            EmailUnsubscribe::query()->firstOrCreate(
                ['tenant_id' => $tenantId, 'email' => $email],
                ['unsubscribed_at' => now(), 'source' => $source],
            );

            if ($tenantId === null) {
                return;
            }

            Subscriber::query()
                ->withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('email', $email)
                ->where('status', '!=', SubscriberStatus::Unsubscribed)
                ->get()
                ->each(fn (Subscriber $subscriber) => $subscriber->forceFill([
                    'status' => SubscriberStatus::Unsubscribed,
                    'unsubscribed_at' => now(),
                ])->save());
        });
    }

    public function deactivate(Subscriber $subscriber): void
    {
        if ($subscriber->status === SubscriberStatus::Active) {
            $subscriber->forceFill(['status' => SubscriberStatus::Inactive])->save();
        }
    }

    /**
     * Staff reactivating. Someone who opted out themselves has to confirm from their inbox.
     */
    public function activate(Subscriber $subscriber): void
    {
        if ($subscriber->status === SubscriberStatus::Unsubscribed) {
            $this->requestConfirmation($subscriber);

            return;
        }

        $subscriber->forceFill([
            'status' => SubscriberStatus::Active,
            'subscribed_at' => $subscriber->subscribed_at ?? now(),
        ])->save();
    }

    public function findByToken(string $token): ?Subscriber
    {
        return Subscriber::query()->withoutGlobalScopes()->where('unsubscribe_token', $token)->first();
    }

    public function unsubscribeUrl(Subscriber $subscriber): string
    {
        return AgencySubdomain::url($subscriber->tenant, route('subscribers.unsubscribe', ['token' => $subscriber->unsubscribe_token], false));
    }

    public function confirmUrl(Subscriber $subscriber): string
    {
        return AgencySubdomain::within($subscriber->tenant, fn (): string => URL::temporarySignedRoute(
            'subscribers.confirm',
            now()->addDays(self::CONFIRM_LINK_DAYS),
            ['token' => $subscriber->unsubscribe_token],
        ));
    }
}
