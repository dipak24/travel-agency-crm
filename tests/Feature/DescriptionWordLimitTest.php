<?php

use App\Filament\Tenant\Resources\IncludeExcludeResource\Pages\CreateIncludeExclude;
use App\Filament\Tenant\Resources\PackageResource\Pages\CreatePackage;
use App\Filament\Tenant\Resources\ServiceResource\Pages\CreateService;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('descriptions accept 500 words and reject 501', function (string $page) {
    $tenant = Tenant::query()->create(['name' => 'Himalayan Trails', 'slug' => 'himalayan-trails']);
    $this->seed();
    app(TenantContext::class)->set($tenant);
    $owner = TenantUser::factory()->create(['tenant_id' => $tenant->id]);
    $owner->assignRole(Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', $tenant->id)->firstOrFail());
    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($owner, 'tenant')->test($page)
        ->set('data.description', trim(str_repeat('word ', 501)))
        ->call('create')
        ->assertHasFormErrors(['description'])
        ->assertSee('may not be longer than 500 words (currently 501)')
        ->set('data.description', trim(str_repeat('word ', 500)))
        ->call('create')
        ->assertHasNoFormErrors(['description']);
})->with([CreatePackage::class, CreateIncludeExclude::class, CreateService::class]);
