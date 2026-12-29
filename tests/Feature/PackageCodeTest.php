<?php

use App\Models\Package;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    app(TenantContext::class)->set(Tenant::factory()->create(['name' => 'Himalayan Trails', 'slug' => 'himalayan-trails']));
});

function codedPackage(string $name): Package
{
    return Package::query()->create(['name' => $name, 'slug' => 'package-'.uniqid(), 'duration_days' => 5]);
}

test('a code is the name initials plus the agency\'s next number', function (string $name, string $code) {
    expect(codedPackage($name)->package_code)->toBe($code);
})->with([
    'first three words' => ['Everest base camp Trek', 'EBC-1'],
    'numbers and symbols are skipped' => ['Annapurna & Poon Hill - 7 Days', 'APH-1'],
    'no usable letters' => ['123', 'PKG-1'],
]);

test('numbers run per agency, are not reused after a delete and survive a rename', function () {
    $first = codedPackage('Everest Base Camp');
    codedPackage('Everest Base Camp')->delete();
    $first->update(['name' => 'Langtang Valley']);

    expect($first->refresh()->package_code)->toBe('EBC-1')
        ->and(codedPackage('Everest Base Camp')->package_code)->toBe('EBC-3');

    $other = Tenant::factory()->create(['name' => 'Other Agency', 'slug' => 'other-agency']);

    expect(app(TenantContext::class)->wrap($other, fn (): string => codedPackage('Everest Base Camp')->package_code))->toBe('EBC-1');
});

test('a number whose code is already taken is skipped', function () {
    Package::factory()->create(['package_code' => 'MCT-1']);

    expect(codedPackage('Manaslu Circuit Trek')->package_code)->toBe('MCT-2');
});
