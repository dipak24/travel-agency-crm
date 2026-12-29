<?php

use App\Enums\SubscriberStatus;
use App\Filament\Tenant\Resources\SubscriberResource\Pages\CreateSubscriber;
use App\Filament\Tenant\Resources\SubscriberResource\Pages\ListSubscribers;
use App\Models\Country;
use App\Models\EmailUnsubscribe;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Services\SubscriberSpreadsheet;
use App\Services\Subscriptions;
use App\Support\TenantContext;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\Mailer\SentMessage;

uses(RefreshDatabase::class);

function subscriberTenant(string $slug = 'himalaya'): Tenant
{
    $tenant = Tenant::factory()->create(['name' => ucfirst($slug), 'slug' => $slug]);
    app(TenantContext::class)->set($tenant);

    return $tenant;
}

function subscriberOwner(Tenant $tenant): TenantUser
{
    $owner = TenantUser::factory()->create(['tenant_id' => $tenant->id, 'status' => 'active']);
    $owner->assignRole(Role::firstOrCreate(['name' => 'Tenant Owner', 'guard_name' => 'tenant', 'team_id' => $tenant->id]));
    Filament::setCurrentPanel('tenant');

    return $owner;
}

/**
 * @return list<string>
 */
function subscriberMailSubjects(): array
{
    return Mail::getSymfonyTransport()->messages()
        ->map(fn (SentMessage $message): string => (string) $message->getOriginalMessage()->getSubject())
        ->values()->all();
}

function subscriberCsv(array $lines): string
{
    $path = tempnam(sys_get_temp_dir(), 'import');
    file_put_contents($path, implode("\n", $lines));

    return $path;
}

test('subscribing stores the person for that agency only and emails them once', function () {
    $tenant = subscriberTenant();
    $country = Country::factory()->create(['name' => 'Australia', 'iso2' => 'AU']);
    subscriberTenant('other-agency');
    app(TenantContext::class)->clear();
    $payload = ['full_name' => 'Asha Gurung', 'email' => ' ASHA@Example.com ', 'country' => 'au'];

    $first = $this->postJson('/api/v1/subscribers?tenant=himalaya', $payload)->assertCreated();
    $second = $this->postJson('/api/v1/subscribers?tenant=himalaya', $payload)->assertCreated();

    $subscriber = Subscriber::withoutGlobalScopes()->sole();

    expect($second->json())->toBe($first->json())
        ->and($subscriber->tenant_id)->toBe($tenant->id)
        ->and($subscriber->email)->toBe('asha@example.com')
        ->and($subscriber->country_id)->toBe($country->id)
        ->and($subscriber->status)->toBe(SubscriberStatus::Active)
        ->and(subscriberMailSubjects())->toHaveCount(1);
});

test('a subscription is validated', function () {
    subscriberTenant();
    app(TenantContext::class)->clear();

    $this->postJson('/api/v1/subscribers?tenant=himalaya', ['email' => 'not-an-email', 'country' => 'ZZ'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email', 'country']);

    expect(Subscriber::withoutGlobalScopes()->count())->toBe(0);
});

test('the unsubscribe token opts out, and the public form cannot opt the address back in', function () {
    $tenant = subscriberTenant();
    $subscriber = Subscriber::factory()->create(['email' => 'asha@example.com']);
    $unsubscribeUrl = app(Subscriptions::class)->unsubscribeUrl($subscriber);
    app(TenantContext::class)->clear();

    $this->post($unsubscribeUrl)->assertOk();
    $this->postJson('/api/v1/subscribers?tenant=himalaya', ['email' => 'asha@example.com'])->assertCreated();

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Unsubscribed)
        ->and(app(Subscriptions::class)->isSuppressed($tenant->id, 'asha@example.com'))->toBeTrue()
        ->and(subscriberMailSubjects())->toHaveCount(1);

    $this->post('/subscribers/unsubscribe/unknowntoken')->assertNotFound();
});

test('email links only act on a button press, and confirming resubscribes', function () {
    $tenant = subscriberTenant();
    $subscriber = Subscriber::factory()->create();
    $unsubscribeUrl = app(Subscriptions::class)->unsubscribeUrl($subscriber);
    $confirmUrl = app(Subscriptions::class)->confirmUrl($subscriber);
    app(TenantContext::class)->clear();

    $this->get($unsubscribeUrl)->assertOk();
    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Active);

    $this->post($unsubscribeUrl)->assertOk();
    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Unsubscribed);

    $this->get($confirmUrl)->assertOk();
    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Unsubscribed);

    $this->post(strtok($confirmUrl, '?'))->assertForbidden();
    $this->post($confirmUrl)->assertOk();

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Active)
        ->and(EmailUnsubscribe::query()->where('tenant_id', $tenant->id)->exists())->toBeFalse();
});

test('staff see only their own subscribers and cannot add the same address twice', function () {
    $other = subscriberTenant('other-agency');
    $foreign = Subscriber::factory()->create(['email' => 'asha@example.com']);
    $owner = subscriberOwner($tenant = subscriberTenant());

    Livewire::actingAs($owner, 'tenant')->test(CreateSubscriber::class)
        ->set('data.email', 'ASHA@example.com')
        ->call('create')
        ->assertHasNoFormErrors();

    $mine = Subscriber::query()->sole();

    Livewire::actingAs($owner, 'tenant')->test(CreateSubscriber::class)
        ->set('data.email', 'asha@example.com')
        ->call('create')
        ->assertHasFormErrors(['email']);

    Livewire::actingAs($owner, 'tenant')->test(ListSubscribers::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$foreign]);

    expect($mine->tenant_id)->toBe($tenant->id)->and($foreign->tenant_id)->toBe($other->id);
});

test('staff can deactivate, but someone who unsubscribed must confirm from their inbox', function () {
    $owner = subscriberOwner($tenant = subscriberTenant());
    $active = Subscriber::factory()->create();
    $optedOut = Subscriber::factory()->create(['email' => 'gone@example.com']);
    app(Subscriptions::class)->unsubscribeEmail($tenant->id, 'gone@example.com', 'test');

    Livewire::actingAs($owner, 'tenant')->test(ListSubscribers::class)
        ->callAction(TestAction::make('deactivate')->table($active))
        ->callAction(TestAction::make('activate')->table($optedOut->fresh()));

    expect($active->fresh()->status)->toBe(SubscriberStatus::Inactive)
        ->and($optedOut->fresh()->status)->toBe(SubscriberStatus::Unsubscribed)
        ->and(subscriberMailSubjects())->toHaveCount(1);
});

test('an import adds new addresses and reports the rest without reactivating anyone', function () {
    $tenant = subscriberTenant();
    Country::factory()->create(['name' => 'Australia', 'iso2' => 'AU']);
    Subscriber::factory()->create(['email' => 'existing@example.com', 'full_name' => 'Original']);
    app(Subscriptions::class)->unsubscribeEmail($tenant->id, 'optout@example.com', 'test');

    $result = app(SubscriberSpreadsheet::class)->import(subscriberCsv([
        'full_name,email,country,status',
        'Asha,asha@example.com,AU,active',
        'Changed,existing@example.com,,active',
        'Opted,optout@example.com,,active',
        'Again,ASHA@example.com,,active',
        'Bad,not-an-email,Atlantis,active',
    ]), 'csv');

    expect($result['imported'])->toBe(1)
        ->and($result['skipped'])->toBe(3)
        ->and($result['failed'])->toBe(1)
        ->and(Subscriber::query()->pluck('email')->sort()->values()->all())->toBe(['asha@example.com', 'existing@example.com'])
        ->and(Subscriber::query()->where('email', 'existing@example.com')->value('full_name'))->toBe('Original');
});

test('an export holds no token and cannot inject a spreadsheet formula, and imports back', function (string $format) {
    subscriberTenant();
    $subscriber = Subscriber::factory()->create(['full_name' => '=HYPERLINK("http://evil.test")', 'email' => 'asha@example.com']);
    $spreadsheet = app(SubscriberSpreadsheet::class);

    $path = $spreadsheet->export(Subscriber::query()->get(), $format);

    if ($format === 'csv') {
        expect(file_get_contents($path))->toContain("'=HYPERLINK")->not->toContain($subscriber->unsubscribe_token);
    }

    Subscriber::query()->delete();

    expect($spreadsheet->import($path, $format)['imported'])->toBe(1)
        ->and(Subscriber::query()->sole()->full_name)->toBe('=HYPERLINK("http://evil.test")');
})->with(['csv', 'xlsx']);

test('the subscriber country preselects the dial code', function () {
    $owner = subscriberOwner(subscriberTenant());
    $country = Country::factory()->create(['phone_code' => '+977']);

    Livewire::actingAs($owner, 'tenant')->test(CreateSubscriber::class)
        ->set('data.country_id', $country->id)
        ->assertSet('data.mobile_dial_code', '+977');
});
