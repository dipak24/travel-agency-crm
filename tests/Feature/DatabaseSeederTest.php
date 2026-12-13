<?php

use App\Models\SuperAdmin;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('restores a soft-deleted demo tenant when seeding again', function () {
    $this->seed();

    $tenant = Tenant::query()->where('slug', 'demo-travel')->sole();
    $tenant->delete();

    $this->seed();

    expect($tenant->refresh()->trashed())->toBeFalse()
        ->and(Tenant::query()->withTrashed()->where('slug', 'demo-travel')->count())->toBe(1);
});

it('seeds only the platform admin in production', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

    expect(SuperAdmin::query()->pluck('email')->all())->toBe(['taruka24@gmail.com'])
        ->and(Tenant::query()->withTrashed()->count())->toBe(0);
});
