<?php

use App\Models\Customer;
use App\Models\CustomerSpecialDate;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Notifications\SpecialDateReminder;
use App\Services\SpecialDateReminders;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed();
    Notification::fake();

    $this->tenant = Tenant::query()->where('slug', 'demo-travel')->firstOrFail();
    app(TenantContext::class)->set($this->tenant);
    CustomerSpecialDate::query()->delete();

    $this->owner = TenantUser::factory()->create();
    $this->owner->assignRole(Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', $this->tenant->id)->firstOrFail());
    $this->outsider = TenantUser::factory()->create();

    $this->occasion = CustomerSpecialDate::query()->create([
        'customer_id' => Customer::factory()->create()->id,
        'type' => 'wedding_anniversary',
        'date' => '2015-06-20',
        'remind' => true,
        'remind_days_before' => 7,
    ]);
});

function sendSpecialDates(string $today): int
{
    return app(SpecialDateReminders::class)->sendDue(CarbonImmutable::parse($today));
}

test('staff are reminded once per year inside the lead time', function () {
    expect(sendSpecialDates('2027-06-12'))->toBe(0);
    Notification::assertNothingSent();

    expect(sendSpecialDates('2027-06-15'))->toBe(1)
        ->and(sendSpecialDates('2027-06-16'))->toBe(0)
        ->and($this->occasion->fresh()->reminded_for_date->toDateString())->toBe('2027-06-20')
        ->and(sendSpecialDates('2028-06-13'))->toBe(1);

    Notification::assertSentTo($this->owner, SpecialDateReminder::class);
    Notification::assertNotSentTo($this->outsider, SpecialDateReminder::class);
});

test('nothing is sent when the reminder is off', function () {
    $this->occasion->update(['remind' => false]);

    expect(sendSpecialDates('2027-06-19'))->toBe(0);
    Notification::assertNothingSent();
});

test('changing the date allows a new reminder', function () {
    sendSpecialDates('2027-06-15');

    $this->occasion->fresh()->update(['date' => '2015-06-21']);

    expect(sendSpecialDates('2027-06-16'))->toBe(1);
});

test('the next occurrence handles leap days, year ends and future dates', function (string $date, string $today, string $expected) {
    $next = app(SpecialDateReminders::class)->nextOccurrence(CarbonImmutable::parse($date), CarbonImmutable::parse($today));

    expect($next->toDateString())->toBe($expected);
})->with([
    'leap day in a common year' => ['2016-02-29', '2027-02-01', '2027-02-28'],
    'leap day in a leap year' => ['2016-02-29', '2028-02-01', '2028-02-29'],
    'already passed this year' => ['2015-01-05', '2027-12-30', '2028-01-05'],
    'today' => ['2015-06-20', '2027-06-20', '2027-06-20'],
    'not happened yet' => ['2029-03-10', '2027-03-01', '2029-03-10'],
]);
