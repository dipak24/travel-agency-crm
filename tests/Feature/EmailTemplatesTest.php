<?php

use App\Filament\Tenant\Resources\EmailTemplateResource\Pages\CreateEmailTemplate;
use App\Filament\Tenant\Resources\EmailTemplateResource\Pages\EditEmailTemplate;
use App\Models\Booking;
use App\Models\Company;
use App\Models\Customer;
use App\Models\EmailCampaign;
use App\Models\EmailTemplate;
use App\Models\PlatformMailSetting;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantMailSetting;
use App\Models\TenantUser;
use App\Notifications\BookingStatusChanged;
use App\Notifications\CustomerAccountLink;
use App\Services\Mail\EmailTemplates;
use App\Services\TenantOnboarding;
use App\Support\EmailDesign;
use App\Support\TenantContext;
use App\Support\TransactionalEmailTypes;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function templatesTenant(string $slug): Tenant
{
    return Tenant::factory()->create(['name' => ucfirst($slug).' Travel', 'slug' => $slug]);
}

function templatesOwner(Tenant $tenant): TenantUser
{
    return app(TenantContext::class)->wrap($tenant, function () use ($tenant): TenantUser {
        $owner = TenantUser::factory()->create(['tenant_id' => $tenant->id]);
        $owner->assignRole(Role::firstOrCreate(['name' => 'Tenant Owner', 'guard_name' => 'tenant', 'team_id' => $tenant->id]));

        return $owner;
    });
}

function templatesTransactional(Tenant $tenant, string $key): EmailTemplate
{
    return EmailTemplate::query()->withoutGlobalScopes()
        ->where('tenant_id', $tenant->id)
        ->whereHas('type', fn ($query) => $query->where('key', $key))
        ->sole();
}

function templatesStatusMail(Tenant $tenant, string $customerName = 'Asha Gurung'): array
{
    return app(TenantContext::class)->wrap($tenant, function () use ($customerName): array {
        $customer = Customer::factory()->create(['full_name' => $customerName]);
        $booking = Booking::query()->create(['customer_id' => $customer->id, 'trip_name' => 'Everest Base Camp', 'status' => 'confirmed']);
        $mail = (new BookingStatusChanged($booking))->toMail($customer);

        return ['subject' => $mail->subject, 'html' => $mail->viewData['html']];
    });
}

test('onboarding a tenant seeds one active transactional template per type', function () {
    $plan = SubscriptionPlan::query()->create(['name' => 'Starter', 'price' => 0, 'billing_cycle' => 'monthly']);

    $tenant = app(TenantOnboarding::class)->create(
        Company::factory()->create(),
        ['name' => 'Northwind Travel', 'slug' => 'northwind'],
        ['name' => 'Owner', 'email' => 'owner@northwind.test', 'password' => 'password'],
        $plan,
    );

    $templates = EmailTemplate::query()->withoutGlobalScopes()->where('tenant_id', $tenant->id)->get();

    expect($templates)->toHaveCount(count(TransactionalEmailTypes::all()))
        ->and($templates->pluck('category')->unique()->all())->toBe([EmailTemplate::CATEGORY_TRANSACTIONAL])
        ->and($templates->pluck('status')->unique()->all())->toBe(['active']);

    app(EmailTemplates::class)->seedTenantTemplates($tenant);

    expect(EmailTemplate::query()->withoutGlobalScopes()->where('tenant_id', $tenant->id)->count())->toBe($templates->count());
});

test('a tenant\'s edited transactional template is used and merge values are escaped', function () {
    $tenant = templatesTenant('northwind');
    app(EmailTemplates::class)->seedTenantTemplates($tenant);
    templatesTransactional($tenant, TransactionalEmailTypes::BOOKING_STATUS_CHANGED)->update([
        'subject' => 'Update on {{ trip_name }}',
        'body_html' => '<p>Namaste {{ customer_name }}, your trip is {{ booking_status }}.</p>',
    ]);

    $mail = templatesStatusMail($tenant, '<script>alert(1)</script>');

    expect($mail['subject'])->toBe('Update on Everest Base Camp')
        ->and($mail['html'])->toBe('<p>Namaste &lt;script&gt;alert(1)&lt;/script&gt;, your trip is confirmed.</p>');
});

test('a transactional template can never be switched off, deleted, or forged', function () {
    $tenant = templatesTenant('northwind');
    app(EmailTemplates::class)->seedTenantTemplates($tenant);
    $template = templatesTransactional($tenant, TransactionalEmailTypes::BOOKING_STATUS_CHANGED);

    $template->update(['subject' => 'Custom subject', 'status' => 'draft']);

    expect($template->fresh()->status)->toBe('active')
        ->and(templatesStatusMail($tenant)['subject'])->toBe('Custom subject')
        ->and(fn () => $template->delete())->toThrow(LogicException::class)
        ->and(fn () => app(TenantContext::class)->wrap($tenant, fn () => EmailTemplate::query()->create([
            'category' => EmailTemplate::CATEGORY_TRANSACTIONAL, 'name' => 'Forged', 'subject' => 'x', 'body_html' => 'x',
        ])))->toThrow(LogicException::class);
});

test('editing a transactional template in the panel only ever changes its wording', function () {
    $tenant = templatesTenant('northwind');
    $owner = templatesOwner($tenant);
    app(EmailTemplates::class)->seedTenantTemplates($tenant);
    $template = templatesTransactional($tenant, TransactionalEmailTypes::BOOKING_STATUS_CHANGED);
    app(TenantContext::class)->set($tenant);
    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($owner, 'tenant')->test(EditEmailTemplate::class, ['record' => $template->getRouteKey()])
        ->assertFormFieldHidden('status')
        ->set('data.subject', 'New wording')
        ->set('data.status', 'archived')
        ->set('data.name', 'Renamed')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($template->fresh()->only(['subject', 'status', 'name']))
        ->toBe(['subject' => 'New wording', 'status' => 'active', 'name' => 'Booking status changed']);
});

test('a marketing template is locked while a campaign using it is scheduled or sending', function () {
    $tenant = templatesTenant('northwind');
    $owner = templatesOwner($tenant);
    $template = app(TenantContext::class)->wrap($tenant, fn (): EmailTemplate => EmailTemplate::query()->create([
        'category' => EmailTemplate::CATEGORY_MARKETING, 'name' => 'Newsletter', 'subject' => 'News', 'body_html' => '<p>Hi</p>', 'status' => 'active',
    ]));
    $campaign = EmailCampaign::query()->create([
        'owner_type' => EmailCampaign::OWNER_TENANT, 'tenant_id' => $tenant->id, 'template_id' => $template->id,
        'name' => 'Spring', 'audience_type' => 'customers', 'status' => 'scheduled',
    ]);

    expect(Gate::forUser($owner)->allows('update', $template))->toBeFalse()
        ->and(Gate::forUser($owner)->allows('delete', $template))->toBeFalse()
        ->and(fn () => $template->update(['status' => 'archived']))->toThrow(LogicException::class)
        ->and(fn () => $template->update(['body_html' => '<p>Changed mid-run</p>']))->toThrow(LogicException::class);

    $campaign->update(['status' => 'sent']);
    $template->update(['status' => 'archived']);

    expect($template->fresh()->status)->toBe('archived')
        ->and(Gate::forUser($owner)->allows('update', $template))->toBeTrue()
        ->and(Gate::forUser($owner)->allows('delete', $template))->toBeFalse()
        ->and(fn () => $template->delete())->toThrow(LogicException::class);
});

test('another tenant\'s template never affects this tenant\'s emails', function () {
    $other = templatesTenant('other');
    app(EmailTemplates::class)->seedTenantTemplates($other);
    templatesTransactional($other, TransactionalEmailTypes::BOOKING_STATUS_CHANGED)->update(['subject' => 'Other tenant subject']);

    expect(templatesStatusMail(templatesTenant('northwind'))['subject'])->toBe('Your booking "Everest Base Camp" is now confirmed');
});

test('a merge tag the rich text editor URL-encoded inside a link is still substituted', function () {
    $tenant = templatesTenant('northwind');
    app(EmailTemplates::class)->seedTenantTemplates($tenant);
    templatesTransactional($tenant, TransactionalEmailTypes::PORTAL_INVITE)
        ->update(['body_html' => '<p><a href="%7B%7B%20action_url%20%7D%7D">Set password</a></p>']);

    $customer = app(TenantContext::class)->wrap($tenant, fn (): Customer => Customer::factory()->create());
    $mail = (new CustomerAccountLink('https://portal.test/reset?token=abc&email=x', isInvite: true))->toMail($customer);

    expect($mail->viewData['html'])->toBe('<p><a href="https://portal.test/reset?token=abc&amp;email=x">Set password</a></p>');
});

test('a transactional template can be reset to its default wording', function () {
    $tenant = templatesTenant('northwind');
    app(EmailTemplates::class)->seedTenantTemplates($tenant);
    $template = templatesTransactional($tenant, TransactionalEmailTypes::BOOKING_STATUS_CHANGED);
    $template->update(['subject' => 'Changed', 'body_html' => '<p>Changed</p>']);

    app(EmailTemplates::class)->resetToDefault($template);

    $default = TransactionalEmailTypes::all()[TransactionalEmailTypes::BOOKING_STATUS_CHANGED];
    expect($template->fresh()->only(['subject', 'body_html']))->toBe(['subject' => $default['subject'], 'body_html' => $default['body']]);
});

test('transactional templates can be edited but not deleted, marketing templates can be deleted', function () {
    $tenant = templatesTenant('northwind');
    $owner = templatesOwner($tenant);
    app(EmailTemplates::class)->seedTenantTemplates($tenant);
    $transactional = templatesTransactional($tenant, TransactionalEmailTypes::BOOKING_STATUS_CHANGED);
    $marketing = app(TenantContext::class)->wrap($tenant, fn (): EmailTemplate => EmailTemplate::query()->create([
        'category' => EmailTemplate::CATEGORY_MARKETING, 'name' => 'Newsletter', 'subject' => 'News', 'body_html' => '<p>Hi</p>',
    ]));

    expect(Gate::forUser($owner)->allows('update', $transactional))->toBeTrue()
        ->and(Gate::forUser($owner)->allows('delete', $transactional))->toBeFalse()
        ->and(Gate::forUser($owner)->allows('delete', $marketing))->toBeTrue()
        ->and(Gate::forUser(templatesOwner(templatesTenant('other')))->allows('update', $marketing))->toBeFalse();
});

test('staff without the communications permission cannot open email templates', function () {
    $tenant = templatesTenant('northwind');
    $staff = app(TenantContext::class)->wrap($tenant, fn (): TenantUser => TenantUser::factory()->create(['tenant_id' => $tenant->id]));

    $this->actingAsStaff($staff)->get('/tenant/email-templates')->assertForbidden();
});

test('the template list seeds any missing transactional templates for the tenant', function () {
    $this->seed();
    $owner = TenantUser::query()->withoutGlobalScopes()->where('email', 'staff@example.com')->firstOrFail();
    $tenant = $owner->tenant;
    EmailTemplate::query()->withoutGlobalScopes()->where('tenant_id', $tenant->id)->delete();

    $this->actingAsStaff($owner)->get('/tenant/email-templates')->assertOk()->assertSee('Booking status changed');

    expect(EmailTemplate::query()->withoutGlobalScopes()->where('tenant_id', $tenant->id)->count())
        ->toBe(count(TransactionalEmailTypes::all()));
});

test('a template created in the panel is always a marketing template', function () {
    $tenant = templatesTenant('northwind');
    $owner = templatesOwner($tenant);
    app(TenantContext::class)->set($tenant);
    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($owner, 'tenant')->test(CreateEmailTemplate::class)
        ->set('data.name', 'Spring offers')
        ->set('data.subject', 'Spring offers for {{ recipient_name }}')
        ->set('data.body_html', '<p>Hello {{ recipient_name }}</p>')
        ->set('data.status', 'active')
        ->call('create')
        ->assertHasNoFormErrors();

    $template = EmailTemplate::query()->withoutGlobalScopes()->where('name', 'Spring offers')->sole();

    expect($template->category)->toBe(EmailTemplate::CATEGORY_MARKETING)
        ->and($template->tenant_id)->toBe($tenant->id)
        ->and($template->email_template_type_id)->toBeNull()
        ->and($template->updated_by)->toBe($owner->id);
});

function templatesMailSetting(Tenant $tenant, array $attributes): TenantMailSetting
{
    return app(TenantContext::class)->wrap($tenant, fn (): TenantMailSetting => TenantMailSetting::query()->create($attributes));
}

function templatesStatusEmailHtml(Tenant $tenant): string
{
    return app(TenantContext::class)->wrap($tenant, function (): string {
        $customer = Customer::factory()->create();
        $booking = Booking::query()->create(['customer_id' => $customer->id, 'trip_name' => 'Everest Base Camp', 'status' => 'confirmed']);
        $mail = (new BookingStatusChanged($booking))->toMail($customer);

        return view($mail->view, $mail->viewData)->render();
    });
}

test('a tenant\'s email header and footer replace the default sender lines in its emails', function () {
    $tenant = templatesTenant('northwind');
    templatesMailSetting($tenant, ['email_header' => '<p>Welcome from {{ tenant_name }}</p>', 'email_footer' => '<p>Thamel, Kathmandu</p>']);

    expect(templatesStatusEmailHtml($tenant))
        ->toContain('<p>Welcome from Northwind Travel</p>')
        ->toContain('<p>Thamel, Kathmandu</p>')
        ->not->toContain('mailto:');
});

test('a tenant without its own header and footer gets its contact details by default and never another sender\'s', function () {
    $other = templatesTenant('other');
    templatesMailSetting($other, ['email_header' => '<p>Other header</p>', 'email_footer' => '<p>Other footer</p>']);
    PlatformMailSetting::query()->create(['email_header' => '<p>Platform header</p>', 'email_footer' => '<p>Platform footer</p>']);

    $tenant = templatesTenant('northwind');
    $tenant->update(['address' => 'Thamel, Kathmandu']);

    expect(templatesStatusEmailHtml($tenant))
        ->toContain('Thamel, Kathmandu')
        ->toContain("mailto:{$tenant->contact_email}")
        ->toContain('&copy; '.now()->format('Y').' Northwind Travel. All rights reserved.')
        ->not->toContain('Other header')
        ->not->toContain('Other footer')
        ->not->toContain('Platform header')
        ->not->toContain('Platform footer');
});

test('previewing a template shows the unsaved wording with sample values inside the header and footer', function () {
    $tenant = templatesTenant('northwind');
    $owner = templatesOwner($tenant);
    app(EmailTemplates::class)->seedTenantTemplates($tenant);
    $template = templatesTransactional($tenant, TransactionalEmailTypes::BOOKING_STATUS_CHANGED);
    templatesMailSetting($tenant, ['email_header' => '<p>Northwind header</p>', 'email_footer' => '<p>Northwind footer</p>']);
    app(TenantContext::class)->set($tenant);
    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($owner, 'tenant')->test(EditEmailTemplate::class, ['record' => $template->getRouteKey()])
        ->set('data.subject', 'Unsaved subject for {{ trip_name }}')
        ->set('data.body_html', '<p>Unsaved wording for {{ customer_name }}</p>')
        ->mountAction('preview')
        ->assertMountedActionModalSee('Unsaved subject for Trip Name')
        ->assertMountedActionModalSee('Unsaved wording for Customer Name')
        ->assertMountedActionModalSee('Northwind header')
        ->assertMountedActionModalSee('Northwind footer');

    expect($template->fresh()->subject)->not->toBe('Unsaved subject for {{ trip_name }}');
});

test('a new template can be previewed before any required field is filled in', function () {
    $tenant = templatesTenant('northwind');
    $owner = templatesOwner($tenant);
    app(TenantContext::class)->set($tenant);
    Filament::setCurrentPanel('tenant');

    Livewire::actingAs($owner, 'tenant')->test(CreateEmailTemplate::class)
        ->set('data.body_html', '<p>Hello {{ recipient_name }}</p>')
        ->mountAction('preview')
        ->assertMountedActionModalSee('Hello Recipient Name')
        ->assertMountedActionModalSee('Unsubscribe');
});

test('the banner design shows the agency name on its brand colour, with brand coloured social icons in the footer', function () {
    $tenant = templatesTenant('northwind');
    $tenant->update(['primary_color' => '#0f766e']);
    templatesMailSetting($tenant, [
        'header_style' => EmailDesign::HEADER_BANNER,
        'email_header' => '<p>Treks since 1998</p>',
        'social_links' => ['instagram' => 'https://www.instagram.com/northwind', 'myspace' => 'https://myspace.com/northwind', 'facebook' => 'not a link'],
    ]);

    expect(templatesStatusEmailHtml($tenant))
        ->toContain('bgcolor="#0f766e"')
        ->toContain('Northwind Travel</div>')
        ->toContain('<p>Treks since 1998</p>')
        ->toContain('href="https://www.instagram.com/northwind"')
        ->toContain('images/email/social/instagram.png')
        ->not->toContain('myspace')
        ->not->toContain('facebook.png');
});

test('every social network offered in the settings has an icon file', function () {
    foreach (array_keys(EmailDesign::SOCIAL_NETWORKS) as $network) {
        expect(public_path("images/email/social/{$network}.png"))->toBeFile();
    }
});

test('the agency\'s own details can be used as merge tags in a template, the header and the footer', function () {
    $tenant = templatesTenant('northwind');
    $tenant->update(['address' => 'Thamel <Kathmandu>', 'contact_email' => 'hello@northwind.test']);
    app(EmailTemplates::class)->seedTenantTemplates($tenant);
    templatesTransactional($tenant, TransactionalEmailTypes::BOOKING_STATUS_CHANGED)
        ->update(['body_html' => '<p>Visit us at {{ tenant_address }} or write to {{ tenant_email }}.</p>']);
    templatesMailSetting($tenant, ['email_header' => '<p>{{ tenant_name }} travel desk</p>', 'email_footer' => '<p>{{ tenant_address }} | {{ current_year }}</p>']);

    expect(templatesStatusEmailHtml($tenant))
        ->toContain('<p>Visit us at Thamel &lt;Kathmandu&gt; or write to hello@northwind.test.</p>')
        ->toContain('<p>Northwind Travel travel desk</p>')
        ->toContain('<p>Thamel &lt;Kathmandu&gt; | '.now()->format('Y').'</p>');
});
