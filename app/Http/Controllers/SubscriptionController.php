<?php

namespace App\Http\Controllers;

use App\Models\Subscriber;
use App\Services\Subscriptions;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The pages behind the links in subscriber emails: unsubscribe (authorized by the subscriber's
 * secret token) and confirm resubscription (also signed and expiring). GET only shows a button,
 * since mail scanners open links; the POST acts.
 */
class SubscriptionController extends Controller
{
    public function __construct(private Subscriptions $subscriptions) {}

    public function show(Request $request, string $token): View
    {
        return $this->page($this->subscriber($token), 'unsubscribe', $request->fullUrl(), done: false);
    }

    public function unsubscribe(Request $request, string $token): View|Response
    {
        $subscriber = $this->subscriber($token);
        $this->subscriptions->unsubscribeEmail($subscriber->tenant_id, $subscriber->email, 'unsubscribe_link');

        if ($request->input('List-Unsubscribe') === 'One-Click') {
            return response()->noContent(200);
        }

        return $this->page($subscriber, 'unsubscribe', null, done: true);
    }

    public function showConfirmation(Request $request, string $token): View
    {
        return $this->page($this->subscriber($token), 'subscribe', $request->fullUrl(), done: false);
    }

    public function confirm(string $token): View
    {
        $subscriber = $this->subscriber($token);
        $this->subscriptions->resubscribe($subscriber);

        return $this->page($subscriber, 'subscribe', null, done: true);
    }

    private function subscriber(string $token): Subscriber
    {
        return $this->subscriptions->findByToken($token) ?? abort(404);
    }

    private function page(Subscriber $subscriber, string $intent, ?string $actionUrl, bool $done): View
    {
        return view('unsubscribe', [
            'senderName' => $subscriber->tenant->name,
            'email' => $subscriber->email,
            'intent' => $intent,
            'actionUrl' => $actionUrl,
            'unsubscribed' => $done,
        ]);
    }
}
