<?php

use App\Filament\Tenant\Resources\CommunicationLogResource\Pages\ListCommunicationLogs;
use App\Models\CommunicationLog;
use App\Models\Customer;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Notifications\CustomerAccountLink;
use App\Notifications\SubscriptionConfirmation;
use App\Services\Mail\TenantMailer;
use App\Services\Subscriptions;
use App\Support\TenantContext;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->mailServerDown = false;

    Event::listen(MessageSending::class, function (): void {
        throw_if($this->mailServerDown, RuntimeException::class, 'SMTP server unreachable');
    });

    $this->tenant = Tenant::factory()->create(['name' => 'Himalaya', 'slug' => 'himalaya']);
    app(TenantContext::class)->set($this->tenant);
});

function loggedEmail(Tenant $tenant, Subscriber $subscriber): bool
{
    return app(TenantMailer::class)->send(
        $tenant->id,
        Notification::route('mail', $subscriber->email),
        new SubscriptionConfirmation($subscriber, 'https://example.com/unsubscribe'),
        $subscriber,
    );
}

test('a sent email is logged with its content and what it was about', function () {
    $subscriber = Subscriber::factory()->create(['email' => 'asha@example.com']);

    expect(loggedEmail($this->tenant, $subscriber))->toBeTrue();

    $log = CommunicationLog::query()->sole();

    expect($log->tenant_id)->toBe($this->tenant->id)
        ->and($log->recipient_email)->toBe('asha@example.com')
        ->and($log->status)->toBe(CommunicationLog::STATUS_SENT)
        ->and($log->subject)->not->toBeEmpty()
        ->and($log->body_html)->not->toBeEmpty()
        ->and($log->related->is($subscriber))->toBeTrue();
});

test('the body of an email carrying a secret link is never stored', function () {
    $customer = Customer::factory()->create();

    app(TenantMailer::class)->send($this->tenant->id, $customer, new CustomerAccountLink('https://example.com/set-password/secret-token', true));

    $log = CommunicationLog::query()->sole();

    expect($log->body_html)->toBeNull()
        ->and($log->isResendable())->toBeFalse();
});

test('a failed email is listed with its error and can be resent once', function () {
    $owner = TenantUser::factory()->create(['tenant_id' => $this->tenant->id, 'status' => 'active']);
    $owner->assignRole(Role::firstOrCreate(['name' => 'Tenant Owner', 'guard_name' => 'tenant', 'team_id' => $this->tenant->id]));
    Filament::setCurrentPanel('tenant');
    $this->mailServerDown = true;

    expect(loggedEmail($this->tenant, Subscriber::factory()->create()))->toBeFalse();

    $log = CommunicationLog::query()->sole();
    $foreign = CommunicationLog::query()->create([...$log->only('recipient_email', 'type', 'body_html', 'status'), 'tenant_id' => Tenant::factory()->create(['name' => 'Other', 'slug' => 'other'])->id]);

    expect($log->status)->toBe(CommunicationLog::STATUS_FAILED)
        ->and($log->error)->toContain('SMTP server unreachable');

    $this->mailServerDown = false;

    Livewire::actingAs($owner, 'tenant')->test(ListCommunicationLogs::class)
        ->assertCanSeeTableRecords([$log])
        ->assertCanNotSeeTableRecords([$foreign])
        ->callAction(TestAction::make('resend')->table($log));

    expect($log->fresh()->only('status', 'error', 'attempts'))->toBe(['status' => 'sent', 'error' => null, 'attempts' => 2])
        ->and(app(TenantMailer::class)->resend($log->fresh()))->toBeFalse()
        ->and(Mail::getSymfonyTransport()->messages())->toHaveCount(1)
        ->and(CommunicationLog::query()->forTenant($this->tenant->id)->count())->toBe(1);
});

test('a failed campaign email is not resent to someone who unsubscribed since', function () {
    $log = CommunicationLog::query()->create([
        'tenant_id' => $this->tenant->id, 'recipient_email' => 'asha@example.com', 'type' => CommunicationLog::TYPE_CAMPAIGN,
        'subject' => 'Offers', 'body_html' => '<p>Offers</p>', 'status' => CommunicationLog::STATUS_FAILED,
    ]);
    app(Subscriptions::class)->unsubscribeEmail($this->tenant->id, 'asha@example.com', 'test');

    expect(app(TenantMailer::class)->resend($log))->toBeFalse()
        ->and(Mail::getSymfonyTransport()->messages())->toBeEmpty();
});
