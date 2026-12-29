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

test('a description accepts its character limit and rejects one more', function (string $page, int $limit) {
    $tenant = Tenant::factory()->create(['name' => 'Himalayan Trails', 'slug' => 'himalayan-trails']);
    $this->seed();
    app(TenantContext::class)->set($tenant);
    $owner = TenantUser::factory()->create(['tenant_id' => $tenant->id]);
    $owner->assignRole(Role::query()->where('name', 'Tenant Owner')->where('guard_name', 'tenant')->where('team_id', $tenant->id)->firstOrFail());
    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($owner, 'tenant')->test($page)
        ->set('data.description', str_repeat('a', $limit + 1))
        ->call('create')
        ->assertHasFormErrors(['description' => 'max'])
        ->set('data.description', str_repeat('a', $limit))
        ->call('create')
        ->assertHasNoFormErrors(['description']);
})->with([
    'package' => [CreatePackage::class, 3000],
    'include / exclude item' => [CreateIncludeExclude::class, 2000],
    'service' => [CreateService::class, 2000],
]);
