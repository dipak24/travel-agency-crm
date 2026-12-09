# ISSUE.md implementation plan

> **Status: awaiting review. No application code has been changed.**

## Context
`ISSUE.md` lists 7 tenant-portal requests, 3 admin-portal requests and 1 naming fix. This plan covers all of them except tenant types (deferred) and QR codes (on hold). It is based on reading the code; no tests were run.

## Decisions
**Confirmed by you**
- Still in development: edit the original create-table migrations, then `migrate:fresh --seed`. No legacy or backward-compatibility code, no data patches.
- The customer pays the card/bank charge (e.g. 4%) on top, and the booking page shows it.
- The bank charge is not refunded.
- Booking: package is simply optional; the existing name field is used.
- Mobile stays **required on the public booking form**; it becomes optional only on admin create/edit.
- QR codes: on hold.
- Tenant types: deferred until you give more context.

**Still assumed (change if wrong)**
- A trip is "completed" when staff set that status (the only way today); the review delay counts from then.

## Before starting
- The branch has uncommitted inquiry/lead work. Commit it first, then branch for this work.
- Your dev database is behind that edit (log: `column "custom_fields" of relation "leads" does not exist`). `migrate:fresh --seed` fixes it and **erases dev data**.
- Tests, Pint and artisan run inside `travel-agency-crm-app-1` (no source mount: `docker cp` or rebuild).

## Delivery order
Each phase is tested and reviewable on its own.
1. Naming, optional DOB/phone, audit log
2. Currency display
3. Optional package
4. Bank charge and payment percentage
5. Manual payment page
6. Review requests

---

## Phase 1

### Naming: "staff account" becomes "tenant account"
- `app/Filament/Resources/TenantResource.php`: label `Staff account` → `Account`; helper texts (slug, branding, owner, reset link, impersonate) reworded to "business"/"tenant account".
- `app/Support/SystemEmailTypes.php`: `staff_password_reset` and `staff_account_setup` names, subjects and bodies → "account" wording. Neutral, because these also go to employees a tenant invites.
- Keep unchanged: template keys, permission names, columns, and the tenant panel's **Staff** module (real employees).
- The reseed picks up the new wording.
- Update `SystemEmailsTest`.

### Item 5: DOB and mobile optional (admin only)
- `Tenant/Resources/CustomerResource.php`: drop `required()` on `date_of_birth` and mobile (create and edit).
- Public booking form is **unchanged** (mobile stays required). The portal profile is already optional.
- A cleared mobile must save as `NULL`, not `''` (unique `tenant_id, phone`).
- No migration (both columns already nullable). Update the "requires mobile, date of birth" case in `CustomerAccountTest`.

### Admin audit log
**Root cause (confirmed in the database):** the admin page shows only rows with `tenant_id IS NULL`, but only tenant-owned models log activity. There are zero platform rows, so the page is always empty. Existing tests insert platform rows by hand, so they pass.

Fix:
1. Add `LogsActivity` to Tenant, SubscriptionPlan, TenantSubscription, TenantInvoice, TenantInvoiceItem, TenantPayment, SuperAdmin, PlatformSetting, PlatformMailSetting, PlatformEmailTemplate, platform EmailCampaign and SaasLead. Log changed fields only; **exclude passwords, tokens and mail secrets**.
2. In `app/Models/Activity.php`, decide platform ownership before the current fallbacks:
```php
// billing records: always platform. Other platform models: platform unless a tenant user did it.
if ($subject instanceof PlatformBilling
    || ($subject instanceof PlatformAudited && ! $causer instanceof TenantUser)) {
    $activity->tenant_id = null;
    return;
}
```
   Without this, `TenantInvoice` etc. copy their `tenant_id` and leak into the tenant's audit log.
3. Also log super-admin login, suspend/reactivate, password-link sends and impersonation (platform entry in addition to the tenant one).
4. Add the new record types to the filters in `PresentsActivityLog`.
- Past actions cannot be recovered.
- Tests: a real admin action appears in the admin log; a billing record does not appear in the tenant log.

---

## Phase 2: currency code everywhere (item 6)
1. `MoneyInput::make()` gets a `->prefix()` code, resolved as: sibling `currency` field → record's `currency` → owner invoice → tenant currency → platform default. Percent-or-amount fields (promo, group tier) show the code only in amount mode.
2. Tables/infolists: `->money()` prints symbols (`$`, `A$`). Add one macro, e.g. `->amount($currency)`, using `Money::format()` ("AUD 100.00"), and replace the `->money()` calls in tenant, portal and admin.
3. Other output: `filament/invoices/detail.blade.php` (`Number::currency` → `Money::format`); `Intl.NumberFormat` in booking form and gift voucher page (`currencyDisplay: 'code'`); pass currency to the bare `Money::format()` calls in `BookingPricing` and `BookingReminders`.
4. Free-text currency inputs defaulting to `USD` (payment, service, payment relation managers) → select from `App\Support\Currencies`, default tenant currency.
5. Staff-created invoices appear to default to USD whatever the tenant currency. Reproduce with a test, then default it from the tenant.
6. Subscription plan prices stay USD (they are priced in USD), just labelled.
7. Update `.ai/rules/app-filament.md` guidance via `record-rule`.

Also verify: both payment relation managers pass raw cents to `->default()` on `amount`, which may prefill 100× too large. Fix if a test confirms.

---

## Phase 3: package optional (item 7)
Individual bookings already allow no package; private group does not.
- `app/Enums/BookingType.php`: `requiresPackage()` → `$this === self::FixedGroup`; update the type descriptions and the `BookingSchedule` docblock.
- `Tenant/Resources/BookingResource.php` (create and edit): package select optional for private group and individual. The existing required `trip_name` field takes the free-text name. When the package is cleared, remove the copied inclusion rows. Duration and price are typed by hand.
- `BookingPricing`: base line reads "Trip price" when there is no package (it appears on customer invoices).
- Fixed departure bookings still require a departure and package.
- Existing views, PDFs and emails already handle a missing package.
- Tests: private group without package creates, prices and invoices correctly (`BookingTypeWorkflowTest`).

---

## Phase 4

### Item 1: bank charge per provider
**Schema**
- `tenant_payment_gateways`: `bank_charge_percent decimal(5,2) default 0`, `customer_message text null`
- `payments`: `bank_charge_amount bigint default 0`

**Rule:** `payments.amount` stays the amount credited to the invoice; the charge is stored separately. Adding it into `amount` would make invoices show overpaid.

**Logic**
```
base   = invoice->balanceDue()
charge = round(base × percent / 100)
gateway is charged base + charge
Payment(amount: base, bank_charge_amount: charge)
```
- `Tenant/Pages/PaymentGateways.php`: "Bank charge %" (0–20, default 0) and "Message shown to customers" on PayPal and HBL; message only on Pay Later. `saveGateway()` must pull both **out of** the encrypted `credentials` blob.
- `HandlesGatewayCheckout` computes the charge and passes it to `PaymentGateway::startCheckout()` (contract and 3 implementations).
- `HblGateway`: send total; store pending `amount = base`; `syncOrder` sets `amount = PACO amount − bank_charge_amount` (today it overwrites with PACO's total).
- `PayPalGateway`: carry the charge in the order's `custom_id`; subtract on capture/webhook.

**Booking page** (summary box, updated live as travellers or pay percentage change), one block per enabled provider that has a charge:
```
Pay now                      NPR 10,000.00
HBL card charge (4%)         NPR    400.00
Payable if you pay by HBL    NPR 10,400.00
<tenant's message>
```
The charge is calculated on the amount paid now, after any gift voucher credit. The customer picks the provider on the next page.

**Also shown on:** pay page buttons ("Pay NPR 10,400.00 via HBL, includes 4% bank charge NPR 400.00"), portal pay actions, and the invoice payment history.
- Needs a tenant-based "enabled gateways" lookup in `PaymentGatewayResolver` (today it needs an invoice).
- Refunds return the base amount only; the bank charge is never refunded (the refund form's maximum is `amount`).
- Surcharge rules differ by country and card scheme; check before going live.

### Item 2: customer chooses how much to pay
- Today: one fixed `deposit_percent` per tenant (default 25).
- `Tenant/Pages/WebsiteSettings.php`: keep it as **Minimum %**; add **Offered options** (default 10, 20, 100) in `booking_settings`.
- Choices shown = `unique([min, …options ≥ min, 100])`. Example: min 25 shows 25 and 100; min 10 shows 10, 20, 100.
- Booking form: radio group; JS estimate follows the choice.
- `travellerRules()`: `pay_percent` validated against the allowed list (server side).
- `PublicBooking::book()`: `createDeposit($booking, $data['pay_percent'] ?? $minimum)`. Applies to package booking and departure joining.
- Balance invoicing already subtracts the deposit.

Tests: charge stored separately and invoice becomes paid (HBL and PayPal); 0% changes nothing; below-minimum percent rejected.

---

## Phase 5: manual payment options (item 3)
New table `tenant_payment_methods`: `tenant_id, type, title, currency null, details jsonb (label/value rows), instructions, is_active, sort_order`.

Types offered (from general knowledge; tell me which to drop):
| Type | Typical fields |
|---|---|
| Bank transfer (local) | bank, branch, account name and number, BSB |
| International wire | SWIFT/BIC, IBAN, bank address, intermediary bank |
| PayID | PayID, registered name |
| Mobile wallet (Fonepay, eSewa, Khalti) | wallet ID, registered name |
| Cheque deposit | payee name, deposit or postal address |
| Cash deposit / pay at office | location, hours |
| Remittance (Wise, Western Union, other) | recipient details |

- Tenant resource "Manual payment methods" (many per type), gated by `manage settings`; new model, policy, factory. Selecting a type pre-fills its field labels.
- Public page, **separate from the booking page**: signed link on the agency subdomain, built like `InvoicePaymentLinks` (`AgencySubdomain::within`), throttled, `noindex`.
  - With an invoice: amount due, invoice number as reference, methods matching its currency.
  - Without: general agency payment details.
- "Copy link" / "Email to customer" on invoice, booking, and the methods list. Email via a new `TransactionalEmailTypes` entry and `TenantMailer`. Works with no online gateway enabled.
- Staff still record the payment manually; add `cheque` and `mobile_wallet` to payment method options. Customer proof-of-payment upload is **not** included.
- Tests: link works, tampered/expired link rejected, other tenant's methods never shown, inactive hidden.

---

## Phase 6: post-trip review requests (item 4)
**Schema**
- `tenant_review_channels`: `tenant_id, platform (google|tripadvisor|trustpilot|facebook|other), label, url, is_active, sort_order`
- `tenants.review_settings jsonb`: `{enabled: false, delay_hours: 24}`
- `bookings`: `completed_at`, `review_requested_at`

**Logic**
- New tenant page "Reviews" (Communication group, `manage communications`): channels, auto-send toggle, delay 2 / 5 / 24 / 48 / 72 hours.
- Links only. QR codes are on hold (ISSUE.md item 4 mentions them: a printed or on-screen code customers can scan to open the review page).
- `Booking` sets `completed_at` when status becomes completed (including on create) and clears it if it leaves.
- Signed customer page `reviews/{booking}` with a button per active channel. Nothing is stored about the review.
- Booking actions: "Send review request", "Copy review link".
- Command `app:send-review-requests`, every 15 minutes, modelled on `BookingReminders`:
```
for each active tenant with enabled settings and ≥1 channel:
  bookings where status = completed
    and completed_at <= now − delay_hours
    and completed_at >= now − 14 days      // never blast old trips
    and review_requested_at is null
    and customer has an email
  send via TenantMailer; set review_requested_at on success
```
- Email only (no SMS gateway exists; staff can paste the link into WhatsApp).
- Completion already sends a status email, so a short delay means two emails close together.
- Every customer sees every channel: filtering out unhappy customers breaks Google and Trustpilot policies.
- Needs the `scheduler` container rebuilt.
- Tests: not before the delay, sent once, disabled tenant sends nothing.

---

## Deferred (not in this work)
- **Tenant types** and the type-based logo, favicon and domain fields (both Admin Portal bullets).
- **QR codes.**
- Noticed while reading, belonging to the tenant area: a favicon uploaded on tenant create is dropped, and "New invoice" from a tenant doesn't preselect it. Say if you want these fixed now.

---

## Verification (every phase)
1. Add or update Pest tests (`set('data.x')`, not `fillForm()`; see `.ai/rules/feature.md`).
2. In the container: `php artisan test --compact <files>`, then `vendor/bin/pint --dirty --format agent`.
3. After schema changes: `php artisan migrate:fresh --seed`; `docker compose up -d --build` for `queue` and `scheduler`.
4. Manual checks: admin audit log shows an edit; booking page shows percent choices and the card charge; HBL UAT payment with 4% marks the invoice paid; manual payment and review links open on the agency subdomain.
5. After all phases, run the full suite.
