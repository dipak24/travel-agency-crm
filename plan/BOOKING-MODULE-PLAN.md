# Booking module implementation plan (ISSUE.md)

> **Status: implemented.** The findings below describe the code as it was before the change.

"Admin Panel" in ISSUE.md is taken to mean the agency staff panel (`/tenant`). The Super Admin panel only gets text limits.

## Decisions (confirmed)

| Topic | Decision |
| --- | --- |
| Database | Not live, old data not needed. Edit the existing migration files (no new files), then `migrate:fresh --seed`. Chat messages get one new table inside `create_travel_business_tables`. |
| Invoices after a price change | Draft invoices are rebuilt. Issued and paid ones stay; the difference shows as "not yet invoiced" with a supplementary invoice button. |
| Recalculate price | Reprices the current form, including unsaved edits, at the rates saved on the booking. A separate confirmed "Update to current package price" action pulls new rates. |
| Tabs | Six: Booking Information, Includes / Excludes, Add-ons, Documents, Conversation, Payment Summary. |
| Documents | Per traveller. The booking customer becomes traveller 1. All customers manage travellers up to the pax count. "Other" files stay booking-wide. |
| Dates | Enforced on create or when a date is changed. Same-day end allowed for 1-day trips. Arrival strictly before start. |
| Text limits | Characters, with a counter. Replaces the 500-word rule. |
| Booking ID | Per agency, restarting each year: `BK-2026-000001`. |
| Tooltips | Staff panel, customer portal, public booking pages. |
| Alerts | Email the booking's creator, else agency owner/admins. Unread badge shared by staff. Customer is emailed when staff reply. |
| Removals | Payments and Travelers tables under the booking, the customer note field, the two old upload sections. The CRM > Travelers menu **stays**. |
| Discounts | Separate promo, staff discount and surcharge. Group discount stays group-only. Package price is read-only for staff. |

## Current state and bugs found

| Area | Today |
| --- | --- |
| Package dropdown | Excludes only archived, so **drafts are selectable**. Departures aren't filtered by package status. No server check. |
| Group discount | Read live from the tier table, so **editing a tier changes existing bookings**, and the portal breakdown can differ from the stored total. |
| Recalculate price | Reprices saved rows only, never reads package rates, then overwrites unsaved price and adjustment edits with saved values. |
| Dates | Only start date on create is checked. No arrival date column; the public form writes it into the customer note. |
| Pax | No maximum in the staff form. |
| Promo codes | Online ones reduce the booking; ones applied on an invoice reduce only the invoice. |
| Booking ID | None. The payment page shows the database id. |
| Notifications, chat | None. |
| Already working | Price and inclusions copied onto the booking, add-ons with totals, private document storage, public pages limited to published packages. |

## Phases

Each phase ends with its tests passing.

### 1. Package, date and pax rules
- Booking package and departure dropdowns: published only, plus the booking's current one. Same on the fixed departure form and lead conversion.
- `BookingSchedule::normalize()` enforces published, dates and pax 1–50 on the server, so every entry point is covered.
- New `bookings.arrival_date`. Staff, portal and public forms use it.
- "Today" is judged in the agency's timezone (`tenants.timezone`).
- New departures also need a future start date.
- Private groups keep their minimum of 2; departures stay capped by seats left.

### 2. Booking ID
- `bookings.booking_number`, unique with `tenant_id`.
- `tenants.booking_sequences` holds the last number per year, incremented under a row lock. Not `count()+1`.
- Assigned on model creation, so staff, public and lead conversion all get it.
- Shown and searchable in the staff list, booking heading, portal, invoice screen and PDF, payment page and booking emails (`{{ booking_number }}`).

### 3. Pricing, recalculation and invoices
- Total = price × pax − group discount ± inclusion changes + add-ons + surcharge − staff discount − promo.
- Snapshot on the booking: applicable discount tiers and promo terms. `BookingPricing` reads only the booking.
- Replace `manual_adjustment` with `staff_discount_*`, `surcharge_*` and `promo_*`. Discounts need a reason and can't exceed the subtotal.
- Breakdown names the group discount, its eligibility ("5+ travellers"), amount and the price after it.
- Recalculate button moves next to the breakdown; values update at once and persist on save.
- `invoice_items.source` marks booking lines, so rebuilding a draft keeps lines staff typed. One open draft per booking.
- Invoices store the breakdown when issued, so an issued PDF never changes. Gap calculation ignores invoice tax.
- A promo applied on a booking invoice is also recorded on the booking.
- If a price drops below what is already invoiced, show the excess. No credit notes.

### 4. Tabbed booking form
- Reuse `FormTabs` and `HasTabbedSaveActions`. Split the 800-line `BookingResource` into one schema class per tab.
- **Booking Information:** ID, type, customer, package/departure, dates, arrival, pax, travellers, status, description, itinerary.
- **Includes / Excludes** and **Add-ons:** existing tables moved. Add-ons show unit price, line total and tab total.
- **Payment Summary:** breakdown, discounts, invoices, payments, paid (including gift voucher credit), balance, payment status.
- Delete `TravelersRelationManager` and `PaymentsRelationManager`. Models and the Payments menu stay.
- Travellers can't exceed pax, and pax can't drop below travellers entered (also in CRM > Travelers and the portal).

### 5. Documents
- Checklist per traveller and required type: **Pending** (nothing uploaded), **Uploaded**, **Verified**, **Rejected**, plus optional types.
- Staff verify or reject with a note (required on reject). Customers re-upload rejected ones.
- Traveller document status becomes calculated, not hand-picked.
- Update reminders, review email, seeders and portal to the new statuses.
- Portal: any customer adds travellers and uploads per traveller.
- Uploads happen after the booking is first saved.
- Test that another customer or agency can't reach a file.

### 6. Conversation, requests and notifications
- New `booking_messages`: sender, body, type, request status, linked add-on, read times. Messages are never edited or deleted.
- Chat thread in the staff tab and the portal booking page. The public form's note becomes the first message.
- Customer requests (general, change, cancellation, add-on) carry **Pending / Reviewed / Approved / Rejected**. Approving an add-on request approves the add-on and reprices.
- Nav badge, list marker and filter for unread bookings. Opening the thread marks it read.
- Emails go through `TenantMailer`, one per unread batch in each direction.

### 7. Text limits and tooltips
- One shared counter field, enforced on the server. Proposed limits:

| Field | Characters |
| --- | --- |
| Short notes, reasons (discount, review) | 255–500 |
| Messages, booking description, lead and admin notes, service and include/exclude descriptions | 2,000 |
| Package description | 3,000 |
| Address, customer dietary/special needs/notes | 500 |
| Itinerary (visible text) | 20,000 |
| Email template body | 50,000 |

- One `->info()` field helper for Filament and one Blade component for public pages; hover on desktop, tap on mobile. Short format rules (file size) stay visible.

### 8. Finish
- Update seeders and factories, `migrate:fresh --seed`, full test run.
- Walk ISSUE.md's 20-point checklist on desktop and mobile widths.
- Record the new pricing and document rules in `.ai/rules`.
- Deliver the summary ISSUE.md asks for (files, migrations, rules, bugs, tests, remaining issues).

## Defaults I chose (change if wrong)
- Arrival date is optional.
- Add-on quantities stay as typed when pax changes; a warning shows where a per-person quantity no longer matches.
- Document uploads and new online bookings don't trigger the request alert.
- Portal customers can add and edit travellers, not delete them.

## Running it
- No source mount: copy files into `travel-agency-crm-app-1` or rebuild before tests; rebuild `queue` and `scheduler` at the end.
- Existing booking, portal and public-page tests will need updating. None will be deleted without asking.

## Noticed, not in scope
- Invoice numbers use `count()+1`, so two invoices created at once can collide (the unique index rejects one). It's a small fix if you want it included.
