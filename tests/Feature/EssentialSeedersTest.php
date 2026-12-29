<?php

use App\Models\Country;
use App\Models\PlatformEmailTemplate;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\EssentialSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function seedAsProduction(?string $email = 'owner@agency.test', ?string $password = 'first-password'): void
{
    app()->detectEnvironment(fn () => 'production');
    config(['platform.super_admin.email' => $email, 'platform.super_admin.password' => $password]);

    test()->artisan('db:seed', ['--force' => true])->assertSuccessful();
}

function tenantRole(Tenant $tenant, string $name): ?Role
{
    return Role::query()->where(['name' => $name, 'guard_name' => 'tenant', 'team_id' => $tenant->id])->first();
}

it('seeds only the essential records in production', function () {
    seedAsProduction();

    $admin = SuperAdmin::query()->sole();
    app(PermissionRegistrar::class)->setPermissionsTeamId(0);

    expect($admin->email)->toBe('owner@agency.test')
        ->and($admin->hasRole('Super Admin'))->toBeTrue()
        ->and(Country::query()->exists())->toBeTrue()
        ->and(Tenant::query()->withTrashed()->count())->toBe(0);
});

it('seeds the essential records without the demo agency when the container starts', function () {
    config(['platform.super_admin.email' => null, 'platform.super_admin.password' => null]);

    $this->artisan('db:seed', ['--class' => EssentialSeeder::class, '--force' => true])->assertSuccessful();

    expect(SuperAdmin::query()->sole()->email)->toBe('admin@example.com')
        ->and(Permission::query()->where('guard_name', 'super_admin')->exists())->toBeTrue()
        ->and(PlatformEmailTemplate::query()->exists())->toBeTrue()
        ->and(Country::query()->exists())->toBeTrue()
        ->and(Tenant::query()->withTrashed()->count())->toBe(0);
});

it('never changes or duplicates an existing Super Admin, and adds nothing when run again', function () {
    seedAsProduction();
    SuperAdmin::query()->sole()->update(['password' => 'changed-later']);
    $counts = fn (): array => [Permission::query()->count(), Role::query()->count()];
    $before = $counts();

    seedAsProduction(email: 'someone-else@agency.test', password: 'another-password');

    expect(SuperAdmin::query()->count())->toBe(1)
        ->and(Hash::check('changed-later', SuperAdmin::query()->sole()->password))->toBeTrue()
        ->and($counts())->toBe($before);
});

it('stops the deployment when there is no Super Admin and no credentials', function () {
    app()->detectEnvironment(fn () => 'production');
    config(['platform.super_admin.email' => null, 'platform.super_admin.password' => null]);

    expect(fn () => app(DatabaseSeeder::class)->setContainer(app())->__invoke())
        ->toThrow(RuntimeException::class, 'SUPER_ADMIN_EMAIL');
});

it('keeps a tenant\'s role changes when seeding again, while delivering new permissions', function () {
    $this->seed();
    $tenant = Tenant::query()->where('slug', 'demo-travel')->sole();
    app(PermissionRegistrar::class)->setPermissionsTeamId($tenant->id);
    tenantRole($tenant, 'Sales Agent')->revokePermissionTo('create bookings');
    tenantRole($tenant, 'Accountant')->delete();
    // As if this permission had not existed until the current release.
    Permission::query()->where(['name' => 'update invoices', 'guard_name' => 'tenant'])->sole()->delete();
    Permission::query()->where(['name' => 'view invoices', 'guard_name' => 'tenant'])->sole()->delete();

    $this->seed();

    app(PermissionRegistrar::class)->setPermissionsTeamId($tenant->id);
    expect(tenantRole($tenant, 'Sales Agent')->permissions->pluck('name'))
        ->toContain('view invoices')
        ->not->toContain('create bookings')
        ->and(tenantRole($tenant, 'Accountant'))->toBeNull()
        ->and(tenantRole($tenant, 'Tenant Owner')->permissions->pluck('name'))->toContain('update invoices', 'view invoices');
});
