---
paths:
  - 'app/**'
---

# App

## Route every outbound notification through App\Services\Mail\TenantMailer, never call ->notify() directly
All outgoing email now supports per-tenant SMTP (App\Filament\Tenant\Pages\MailSettings, `tenant_mail_settings`) with a separate platform-wide fallback (App\Filament\Pages\MailSettings, `platform_mail_settings`, Super Admin only, gated by `manage platform`). App\Services\Mail\TenantMailer::send(?int $tenantId, $notifiable, $notification) is the only place that resolves which SMTP account to use — it checks the tenant's own enabled settings first, then the platform's, then falls through untouched to the app's .env default mailer.

Any new notification call site must go through `app(TenantMailer::class)->send($record->tenant_id, $notifiable, new SomeNotification(...))` instead of `$notifiable->notify(new SomeNotification(...))` directly, passing the record's own tenant_id (never the ambient TenantContext — mirrors the existing ResolvesTenantCredentials/payment-gateway convention), or a tenant email will silently ignore that tenant's configured SMTP account and use the platform/.env default instead.

Trap already hit once: TenantMailer restores mail.default/mail.from in a finally block after send() — when building similar "swap config for one call" logic, config() requires fully-qualified dotted keys (`'mail.default'`, not `'default'`); passing short keys silently sets an unrelated top-level config key and the swap never gets undone. This is safe today only because no notification in this app implements ShouldQueue (all send synchronously) — if one ever is queued, re-check that a reused queue-worker process can't leak one tenant's swapped mailer config into another tenant's job.

## Staff panel and customer portal live on the agency's subdomain — build their links with AgencySubdomain
Decided 2026-09-26: each agency is served at {tenant slug}.{config('agency.domain')} — staff panel at /tenant, customer portal at /portal — branded with the agency's name/logo/favicon/colours (App\Filament\AgencyBranding, set by the Super Admin on the tenant), login pages included. agency.domain = APP_PUBLIC_DOMAIN, else APP_URL's host (locally demo-travel.localhost:8000). The Super Admin panel stays on the platform domain only (EnsurePlatformDomain 404s it on agency subdomains).

ResolveAgencySubdomain (persistent middleware on the tenant and portal panels, also on /portal/pay and /portal/email-change) sets App\Support\AgencySubdomain + TenantContext, and answers the bare domain/unknown slugs with the same 404 "use your agency's link" page (no agency enumeration). TenantScopedUserProvider scopes staff AND customer lookups (login, session restore, forgot/reset password) to that agency, and TenantUser/Customer::canAccessPanel reject the other agencies' users.

Any staff- or customer-facing URL built outside a request on that subdomain (emails, queued notifications, reminders, links sent from the admin panel) MUST use AgencySubdomain::url($tenant) or AgencySubdomain::within($tenant, fn () => route(...)) — plain route()/url() points at the platform host (the helpful 404), and signed URLs sign the host. Never set SESSION_DOMAIN to a parent domain: per-subdomain cookies are what isolate agency sessions. Branding uploads must never accept SVG (script in the public disk).

Tests: `$this->actingAsStaff($user)` (tests/TestCase.php) roots relative requests at the staff member's subdomain; use portalUrl()/portalRoute() (tests/Pest.php) for other agency-host requests, and an absolute config('app.url') URL for platform-domain requests made after one.

## Phone numbers are always dial code + number + verified, via the shared building blocks
Never add a single-string phone column. Use `$table->phone('prefix')` in the migration, `HasPhoneNumbers` on the model, `PhoneInput` in Filament, `PhoneRules::for()` in requests and `<x-public-site.phone-field>` on public pages. Dial code is stored as "+977", the number as digits only; `*_is_verified` is not fillable and resets when the number changes.

## Invoice payment amounts come only from InvoicePaymentOptions
InvoicePaymentOptions is the single source for what a customer may pay on an invoice (public link, portal, checkout, staff preview). Requests pass only a percent, never an amount: resolve it with amountFor() and refuse null. Agency defaults live in PublicLeadPage booking_settings and are frozen onto invoices.payment_options once the invoice leaves draft. Booking forms take no payment split.

## One promo code and one gift card per booking
A booking (with all its non-cancelled invoices) takes one promo code and one gift card, whether entered online, on the payment page, in the portal or by staff. Check Invoice::hasPromoCode() / hasGiftVoucher(); apply only through InvoicePromoRedemption / InvoiceGiftVoucherRedemption, which lock and enforce it. Never record gift_voucher payments by hand: the card balance would not go down.

## The platform bills companies, never tenants
Decided 2026-12-29: `Company` is every customer's main record and owns the platform's billing — `CompanySubscription` (plans), `CompanyInvoice`, `CompanyPayment`. None of them are tenant-owned, so they need no TenantContext. `Tenant` is optional (login and site only), at most one per company, and its features come from the company's latest plan of type `crm` (`Tenant::activeSubscription()`); hosting/domain/other plans are billing only.

- An invoice prints its own `billed_*` copy of the customer's details; never read them from the company.
- A payment without an invoice is an advance. Recurring invoices are created as drafts and go live through `CompanyInvoice::issue()`.
- `tenants.dashboard_enabled` closes the staff panel to everyone, Impersonate included; `tenants.public_site_enabled` closes the public pages and API. Any new way in must check the matching one.

## Each email address has one job
Decided 2026-12-29. Never reuse one for another purpose, and label it by its job, never just "Billing email" or "Email":

- `companies.email` ("Invoice email"): unique, printed on the platform's invoices to that customer.
- `tenants.contact_email` ("Public contact email"): shown to travellers on the agency's website, invoices and payment page.
- `tenants.notification_email` ("Notification email alerts"): private, gets every alert to the agency. Send them only through `App\Services\AgencyAlert`, never to individual staff; `Tenant::notificationEmail()` falls back to the contact email, then the owner's login.
- `tenant_users.email` ("Owner login email" for the first account): unique, for signing in and that person's own account emails (password links).

One of contact/notification email is required. Neither is unique: both may repeat the owner's email.

Every new way to create a booking must call `AgencyAlert::booking()`, and every gateway that completes a payment `AgencyAlert::payment()`. Booking emails to customers go only to the booking's own customer, never to each traveller.
