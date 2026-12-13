---
paths:
  - 'app/Filament/**,resources/views/filament/**'
---

# Views Filament

## Booking documents, conversation and help text conventions
Booking documents are per traveller: statuses are uploaded/verified/rejected ("pending" means no file), a traveller's status is computed, never stored. Booking messages are permanent (the model blocks edit/delete); send through App\Services\BookingConversation.
ⓘ tooltips are only for input fields: use ->info() (App\Filament\FieldInfo), which shows help over 10 words as a tooltip and shorter help under the field. Sections use ->description(), read-only entries and repeaters ->helperText(), live status messages ->helperText() — never a tooltip. Limit textareas/editors with ->limit(n).
Filament's prebuilt CSS does not include our Tailwind utilities: custom panel views use the bk-* classes in resources/views/filament/booking-styles.blade.php.
