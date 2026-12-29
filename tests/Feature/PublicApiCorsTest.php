<?php

use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Models\PublicLeadPage;
use App\Models\Subscriber;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Support\AgencySubdomain;
use App\Support\CorsOrigin;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function corsTenant(array $allowedOrigins = []): Tenant
{
    $tenant = Tenant::factory()->create(['name' => 'Hat', 'slug' => 'hat', 'currency' => 'NPR', 'allowed_origins' => $allowedOrigins]);
    app(TenantContext::class)->wrap($tenant, fn () => PublicLeadPage::query()->create(['is_active' => true]));

    return $tenant;
}

test('an allowed website passes the preflight and the submission', function () {
    corsTenant(['https://www.hat-trek.com']);

    $this->call('OPTIONS', '/api/v1/subscribers', ['tenant' => 'hat'], [], [], [
        'HTTP_ORIGIN' => 'https://www.hat-trek.com',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type',
    ])
        ->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', 'https://www.hat-trek.com')
        ->assertHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');

    $this->postJson('/api/v1/subscribers?tenant=hat', ['email' => 'a@example.com'], ['Origin' => 'https://www.hat-trek.com'])
        ->assertCreated()
        ->assertHeader('Access-Control-Allow-Origin', 'https://www.hat-trek.com');
});

test('a website that is not on the list is refused and nothing is saved', function () {
    corsTenant(['https://www.hat-trek.com']);

    $this->postJson('/api/v1/subscribers?tenant=hat', ['email' => 'a@example.com'], ['Origin' => 'https://evil.example'])
        ->assertForbidden()
        ->assertHeaderMissing('Access-Control-Allow-Origin');

    $this->call('OPTIONS', '/api/v1/inquiries', ['tenant' => 'hat'], [], [], [
        'HTTP_ORIGIN' => 'https://evil.example',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ])->assertForbidden()->assertHeaderMissing('Access-Control-Allow-Origin');

    expect(Subscriber::query()->withoutGlobalScopes()->count())->toBe(0);
});

test('one agency cannot be called from another agency allowed website', function () {
    corsTenant(['https://www.hat-trek.com']);
    Tenant::factory()->create(['name' => 'Other', 'slug' => 'other', 'currency' => 'NPR']);

    $this->postJson('/api/v1/subscribers?tenant=other', ['email' => 'a@example.com'], ['Origin' => 'https://www.hat-trek.com'])
        ->assertForbidden();
});

test('requests without an Origin header are not blocked by CORS', function () {
    corsTenant();

    $this->postJson('/api/v1/subscribers?tenant=hat', ['email' => 'a@example.com'])->assertCreated();
});

test('the agency own address is always allowed', function () {
    corsTenant();
    $origin = AgencySubdomain::rootFor(Tenant::query()->where('slug', 'hat')->sole());

    $this->getJson('/api/v1/site?tenant=hat', ['Origin' => $origin])->assertHeader('Access-Control-Allow-Origin', $origin);
});

test('origins are normalised and invalid ones rejected', function () {
    expect(CorsOrigin::normalise('HTTPS://Www.Hat-Trek.com/'))->toBe('https://www.hat-trek.com')
        ->and(CorsOrigin::normalise('http://localhost:3000'))->toBe('http://localhost:3000')
        ->and(CorsOrigin::normalise('http://hat-trek.com'))->toBeNull()
        ->and(CorsOrigin::normalise('*'))->toBeNull()
        ->and(CorsOrigin::normalise('https://*.hat-trek.com'))->toBeNull()
        ->and(CorsOrigin::normalise('https://hat-trek.com/path'))->toBeNull();
});

test('a platform admin saves the allowed websites on the tenant and the change applies immediately', function () {
    $this->seed();
    $admin = SuperAdmin::query()->where('email', 'admin@example.com')->firstOrFail();
    $tenant = Tenant::query()->firstOrFail();
    $url = "/api/v1/site?tenant={$tenant->slug}";

    $this->getJson($url, ['Origin' => 'https://shop.example.com'])->assertForbidden();

    Livewire::actingAs($admin, 'super_admin')->test(EditTenant::class, ['record' => $tenant->getKey()])
        ->set('data.allowed_origins', ['*'])
        ->call('save')
        ->assertHasFormErrors(['allowed_origins']);

    Livewire::actingAs($admin, 'super_admin')->test(EditTenant::class, ['record' => $tenant->getKey()])
        ->set('data.allowed_origins', ['https://Shop.Example.com/'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($tenant->fresh()->allowed_origins)->toBe(['https://shop.example.com']);

    $this->getJson($url, ['Origin' => 'https://shop.example.com'])
        ->assertHeader('Access-Control-Allow-Origin', 'https://shop.example.com');
});
