# Package costing, package code, word limits, editor layout (ISSUE.md)

## Step 0: save this plan for later review
Copy this document to `plan/PACKAGE-COSTING-PLAN.md` before any code change. The existing `plan/ISSUE-PLAN.md` is not touched.

## Context
`ISSUE.md` asks for a per-person cost calculator on the package form, automatic package codes, a 500-word description limit and a consistent rich text editor. The project is pre-launch: original migrations are edited, no new migration files, no legacy code, database rebuilt fresh.

## What exists today
- Package form: `app/Filament/Tenant/Resources/PackageResource.php`, tabs Details, Inclusions & exclusions, Add-on services.
- Cost price is a hand-typed `packages.base_price` ("Cost price per person"). Nothing calculates it, and only the form, factory, seeder and tests use it.
- Components: `include_excludes` (catalog price + `PricingUnit`) and `package_include_exclude` (per-package price override, included/excluded). Reused as is.
- `PricingUnit::units($pax, $days)` in `app/Enums/PricingUnit.php` already does the unit maths.
- Group discount (`GroupDiscountTier`, `BookingPricing`) applies to bookings only. **Not touched.**
- Package code is typed by hand; unique per agency (`tenant_id, package_code`).

## Decisions (confirmed)
- Shared costs are borne by **1 person**. No group size field, so total trip cost = base cost per person.
- Keep the 4 existing costing units. A vehicle is entered as "per trip", a room as "per person per day".
- The selling price field moves to Tab 4.
- 500-word limit on Package, Include/Exclude and Service descriptions. Itinerary is not limited.

---

## 1. Price Calculation tab (Tab 4)

| Action | File | Change |
|---|---|---|
| new | `app/Services/PackageCosting.php` | Takes the ticked "included" rows and trip days; returns lines (name, unit price, unit, quantity, line total) and the total, using `PricingUnit::units(1, $days)`. |
| new | `resources/views/filament/package-price-calculation.blade.php` | Breakdown table, total estimated trip cost, base cost per person. |
| edit | `app/Filament/Tenant/Resources/PackageResource.php` | Remove `base_price` from Details; move `sales_price` into a new "Price calculation" tab after "Add-on services", under the breakdown. Make placement, price and duration `live` so the figures update. |
| edit | `app/Filament/Tenant/Resources/PackageResource/PackageFormState.php` | Inclusion rows keep the unit's value (not its label) so it can be calculated. |
| edit | `database/migrations/2026_09_02_150107_create_packages_table.php` | Drop `base_price` (cost is calculated, never stored). |
| edit | `app/Models/Package.php`, `database/factories/PackageFactory.php`, `database/seeders/DemoCatalogSeeder.php` | Remove `base_price`. |
| edit | `app/Http/Resources/V1/PackageResource.php` | Docblock only. |

Rules: only ticked rows marked "Included in the price" count. Excluded rows and add-on services do not. No markup, discount or overhead. The package's own price is used, not the catalog price. `sales_price` is never set automatically.

## 2. Automatic package code
Format: initials of the name + `-` + number, e.g. `EBC-1`, `ABC-2`.

**Number: a counter per agency, not the database ID.** The ID is shared by all agencies, so it would expose platform-wide record counts. The counter is locked while it is read and raised, so two packages created at once cannot get the same number; deleted numbers are not reused; the existing unique index is the final guard.

| Action | File | Change |
|---|---|---|
| edit | `database/migrations/2026_09_02_145429_create_tenants_table.php` | Add `last_package_number` unsigned int default 0. |
| new | `app/Services/PackageCodeGenerator.php` | In a transaction: `lockForUpdate` the tenant row, take the next number (skipping any code already taken), save it. Initials: first letter of each word, uppercase, ASCII, max 3 (matches the ISSUE.md examples); words starting with a digit or symbol are skipped; fallback `PKG`. |
| edit | `app/Models/Package.php` | `creating` hook generates the code when none is set. Renaming never changes it. |
| edit | `app/Filament/Tenant/Resources/PackageResource.php` | Code field: hidden on create, read-only and not saved on edit. Remove its regex/unique rules. |
| edit | `database/seeders/DemoCatalogSeeder.php`, `database/seeders/DemoOperationsSeeder.php` | Match packages by `slug`, so demo data gets generated codes. |

Seeders, factories and tests may still pass an explicit code; the UI cannot.

## 3. Description 500-word limit

| Action | File | Change |
|---|---|---|
| new | `app/Rules/MaxWords.php` | Server-side rule with a clear message, e.g. "The description may not be longer than 500 words (currently 523)." |
| new | `app/Filament/Forms/Components/DescriptionTextarea.php` | Textarea with the rule and a live "123 / 500 words" counter (in the browser, no server calls). |
| edit | `PackageResource.php`, `IncludeExcludeResource.php`, `ServiceResource.php` (in `app/Filament/Tenant/Resources/`) | Use the component. |

Existing text is never cut; a longer one only has to be shortened the next time it is saved.

## 4. Rich text editors

| Action | File | Change |
|---|---|---|
| new | `resources/views/filament/rich-editor-styles.blade.php` | `.fi-fo-rich-editor-content { height: 300px; overflow-y: auto }`; the toolbar sits outside the scroll area, so it stays on top. |
| edit | `app/Providers/AppServiceProvider.php` | Load those styles on every panel with a `HEAD_END` render hook (no asset build). |
| new | `app/Filament/Forms/Components/ContentEditor.php` | One shared toolbar setup (links optional for emails). |
| edit | `Tenant/Resources/PackageResource.php`, `BookingResource.php`, `EmailTemplateResource.php`, `Resources/PlatformEmailTemplateResource.php` (under `app/Filament/`) | Replace the four repeated `RichEditor` configurations. |

## 5. Tests
- New `tests/Feature/PackageCostingTest.php`: each unit's maths; excluded and unticked rows ignored; selling price saved as typed.
- New `tests/Feature/PackageCodeTest.php`: format, numbering per agency, no reuse after delete, unchanged on rename.
- Word limit: 500 words accepted, 501 rejected, on all three forms.
- Update `PackageAndDepartureActionsTest.php` (manual-code validation removed), `PackageBookingExtrasTest.php`, `PublicApiTest.php`, `DemoSeedersTest.php` (all in `tests/Feature/`).

## Verification
1. The app container has no source mount: `docker compose up -d --build` (or `docker cp` changed files).
2. In the container: `php artisan test --compact <files>`, then `vendor/bin/pint --dirty --format agent`.
3. `php artisan migrate:fresh --seed` (**erases dev data**).
4. In the browser: create a package (code appears on edit), tick components and check Tab 4 totals, paste a long itinerary and confirm only the editor scrolls, exceed 500 words and see the message.
5. Run the full suite.

---

## 6. Save & continue / Save & exit (added after the plan was approved)

| File | Change |
|---|---|
| `app/Filament/Tenant/Resources/PackageResource/Concerns/HasPackageSaveActions.php` | New: both buttons, shared by create and edit. |
| `app/Filament/Tenant/Resources/PackageResource/Pages/CreatePackage.php`, `EditPackage.php` | Use it; save inside a database transaction. |
| `app/Filament/Tenant/Resources/PackageResource.php` | Fixed tab ids; selling price required only when published; unique slug message; publish blocked without a price. |
| `tests/Feature/PackageSaveButtonsTest.php` | New. |

Tab order changed later: Details, Inclusions & exclusions, **Price calculation (3)**, Add-on services (4).

---

## 7. Tab fixes (2026-12-12)

| File | Change |
|---|---|
| `app/Filament/Forms/Components/FormTabs.php` | New: tabs for any create/edit form. |
| `app/Filament/Concerns/HasTabbedSaveActions.php` | New: shared buttons (replaces `HasPackageSaveActions`). Last tab: Save & exit, Save & create another. |
| `app/Filament/Forms/Components/WholeNumberInput.php` | New: duration fields take whole numbers from 1 to 365. |
| `PackageResource.php`, `CustomerResource.php`, their create/edit pages, `BookingResource.php` | Use the above. Package Status moved to the Price calculation tab, which fixes Save & continue jumping there. |
