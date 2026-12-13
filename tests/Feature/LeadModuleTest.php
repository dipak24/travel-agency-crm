<?php

use App\Filament\Tenant\Resources\LeadResource\Pages\CreateLead;
use App\Filament\Tenant\Resources\LeadResource\Pages\EditLead;
use App\Filament\Tenant\Resources\LeadResource\Pages\ListLeads;
use App\Models\Country;
use App\Models\Lead;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Support\StatusColor;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed();

    $tenant = Tenant::query()->where('slug', 'demo-travel')->firstOrFail();
    app(TenantContext::class)->set($tenant);
    Filament::setCurrentPanel('tenant');

    $this->owner = TenantUser::factory()->create();
    $this->owner->assignRole(Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', $tenant->id)->firstOrFail());

    Lead::query()->delete();
});

test('unopened leads come first, then open leads by follow-up date, then closed ones', function () {
    $opened = fn (array $attributes): Lead => tap(Lead::query()->create($attributes))->markAsOpened();

    $undated = $opened(['status' => 'contacted']);
    $won = $opened(['status' => 'won', 'follow_up_date' => today()->subDays(9)]);
    $later = $opened(['status' => 'new', 'follow_up_date' => today()->addDays(5)]);
    $overdue = $opened(['status' => 'negotiating', 'follow_up_date' => today()->subDay()]);
    $olderUnopened = Lead::query()->create(['follow_up_date' => today()]);
    $newestUnopened = Lead::query()->create([]);
    $newestUnopened->forceFill(['created_at' => now()->addMinute()])->save();

    Livewire::actingAs($this->owner, 'tenant')->test(ListLeads::class)
        ->assertCanSeeTableRecords([$newestUnopened, $olderUnopened, $overdue, $later, $undated, $won], inOrder: true);
});

test('opening a lead marks it as seen without changing when it was updated', function () {
    $lead = Lead::query()->create([]);
    $lead->forceFill(['updated_at' => now()->subWeek()])->save();
    $lead->forceFill(['opened_at' => null])->saveQuietly();
    $updatedAt = $lead->fresh()->updated_at;

    Livewire::actingAs($this->owner, 'tenant')->test(EditLead::class, ['record' => $lead->id])->assertOk();

    expect($lead->fresh()->opened_at)->not->toBeNull()
        ->and($lead->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
});

test('staff can add, edit and remove questions on a lead', function () {
    Livewire::actingAs($this->owner, 'tenant')->test(CreateLead::class)
        ->set('data.full_name', 'Asha Gurung')
        ->set('data.email', 'asha@example.com')
        ->set('data.customFields', ['a' => ['question' => 'Visa needed?', 'answer' => 'Yes']])
        ->call('create')
        ->assertHasNoFormErrors();

    $lead = Lead::query()->sole();
    $field = $lead->customFields()->sole();

    expect($field->only('question', 'answer', 'tenant_id'))->toBe([
        'question' => 'Visa needed?', 'answer' => 'Yes', 'tenant_id' => $lead->tenant_id,
    ]);

    $edit = Livewire::actingAs($this->owner, 'tenant')->test(EditLead::class, ['record' => $lead->id])
        ->set("data.customFields.record-{$field->id}.answer", 'No')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($field->fresh()->answer)->toBe('No');

    $edit->set('data.customFields', [])->call('save')->assertHasNoFormErrors();

    expect($lead->customFields()->count())->toBe(0);
});

test('a question row needs content within the length limits', function (array $row, string $error) {
    Livewire::actingAs($this->owner, 'tenant')->test(CreateLead::class)
        ->set('data.customFields', ['a' => $row])
        ->call('create')
        ->assertHasFormErrors([$error]);
})->with([
    'empty row' => [['question' => null, 'answer' => null], 'customFields.a.question'],
    'long question' => [['question' => str_repeat('q', 256), 'answer' => 'x'], 'customFields.a.question'],
    'long answer' => [['question' => 'q', 'answer' => str_repeat('a', 2001)], 'customFields.a.answer'],
]);

test('the other origin requires a source', function () {
    Livewire::actingAs($this->owner, 'tenant')->test(CreateLead::class)
        ->set('data.full_name', 'Asha Gurung')
        ->set('data.email', 'asha@example.com')
        ->set('data.origin', 'other')
        ->call('create')
        ->assertHasFormErrors(['source' => 'required'])
        ->set('data.source', 'Trade fair')
        ->call('create')
        ->assertHasNoFormErrors();
});

test('a lead needs a name and a way to reach the person', function () {
    Livewire::actingAs($this->owner, 'tenant')->test(CreateLead::class)
        ->call('create')
        ->assertHasFormErrors(['full_name' => 'required', 'email']);

    expect(Lead::query()->count())->toBe(0);
});

test('statuses share one color meaning', function () {
    expect(StatusColor::for('won'))->toBe('success')
        ->and(StatusColor::for('paid'))->toBe('success')
        ->and(StatusColor::for('cancelled'))->toBe('danger')
        ->and(StatusColor::for('contacted'))->toBe('primary')
        ->and(StatusColor::for(null))->toBe('gray');
});

test('the lead country preselects the dial code', function () {
    $nepal = Country::query()->where('iso2', 'NP')->value('id');

    Livewire::actingAs($this->owner, 'tenant')->test(CreateLead::class)
        ->set('data.country_id', $nepal)
        ->assertSet('data.mobile_dial_code', '+977');
});
