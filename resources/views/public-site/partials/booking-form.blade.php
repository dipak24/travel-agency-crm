{{--
    The whole booking page body, shared by "book on your own dates" and the group-joining page:
    trip details and personal information on the left, a sticky booking summary on the right with
    the live price, promo code, gift voucher and the Book Now button.
    Expects: $action, $package, $departure (nullable), $payPercentChoices (the first is the minimum), $paymentNotes, $maxPax, $minPax, $currency,
    $prefill (array{start_date: ?string, pax: ?int} from the booking link's query string).
--}}
@php
    use App\Enums\PricingUnit;
    use App\Models\Country;
    use App\Services\BookingSchedule;
    use App\Services\PublicBooking;
    use App\Support\Money;
    use App\Support\PublicSite;
    use App\Support\TenantContext;

    $tenant = app(TenantContext::class)->get();
    $estimator = app(PublicBooking::class)->estimatorData($package, $departure);
    $extras = $package->includeExcludeItems->filter(fn ($item) => ! $item->is_included && $item->includeExclude);
    $unitLabel = fn (?string $unit): string => PricingUnit::tryFrom((string) $unit)?->getLabel() ?? '';
    $defaultPax = max($minPax, $prefill['pax'] ?? $minPax);
    $days = $departure ? $departure->start_date->diffInDays($departure->end_date) + 1 : max(1, (int) $package->duration_days);
    $countries = Country::options();
    $termsUrl = PublicSite::termsUrl($tenant);
    $hasCustomisation = $extras->isNotEmpty() || $package->services->isNotEmpty();
@endphp

<form method="POST" action="{{ $action }}" id="booking-form" novalidate>
    @csrf
    <div aria-hidden="true" style="position: absolute; left: -10000px; width: 1px; height: 1px; overflow: hidden;">
        <label for="website">Leave this empty</label>
        <input type="text" id="website" name="website" value="" tabindex="-1" autocomplete="off">
    </div>

    @if ($errors->any())
        <div class="alert">Please check the highlighted fields below.</div>
    @endif

    <div class="two-col">
        <div class="stack">
            <section class="card">
                <h2 class="step"><span>1</span> Trip details</h2>

                <div class="field">
                    <label for="trip">Selected trip</label>
                    <input type="text" id="trip" value="{{ $package->name }} ({{ $days }} days)" readonly>
                </div>

                <div class="row2">
                    @if ($departure)
                        <div class="field">
                            <label>Trip dates</label>
                            <input type="text" value="{{ $departure->start_date->format('D, j M Y') }} – {{ $departure->end_date->format('D, j M Y') }}" readonly>
                            <div class="muted">Group departure</div>
                        </div>
                    @else
                        <div class="field">
                            <label for="start_date">Trip start date <span class="req">*</span></label>
                            <input type="date" id="start_date" name="start_date" value="{{ old('start_date', $prefill['start_date'] ?? null) }}" min="{{ BookingSchedule::tomorrow() }}" required>
                            <div class="muted" id="end-date" data-days="{{ $days }}"></div>
                            @error('start_date') <div class="error">{{ $message }}</div> @enderror
                        </div>
                    @endif
                    <div class="field">
                        <label for="arrival_date">Arrival date <span class="muted">(optional)</span></label>
                        <input type="date" id="arrival_date" name="arrival_date" value="{{ old('arrival_date') }}" min="{{ BookingSchedule::today() }}" @if ($departure) max="{{ $departure->start_date->copy()->subDay()->toDateString() }}" @endif>
                        @error('arrival_date') <div class="error">{{ $message }}</div> @enderror
                    </div>
                </div>

                <div class="field" style="max-width: 50%;">
                    <label for="pax_count">Number of pax <span class="req">*</span></label>
                    <input type="number" id="pax_count" name="pax_count" value="{{ old('pax_count', $defaultPax) }}" min="1" max="{{ $maxPax }}" required>
                    <div class="muted">{{ $departure ? "Up to {$maxPax} seats left." : ($minPax > 1 ? "Minimum {$minPax}." : 'Up to '.$maxPax.'.') }}</div>
                    @error('pax_count') <div class="error">{{ $message }}</div> @enderror
                </div>
            </section>

            <section class="card">
                <h2 class="step"><span>2</span> Personal information</h2>

                <div class="row2">
                    <div class="field">
                        <label for="full_name">Full name <span class="req">*</span></label>
                        <input type="text" id="full_name" name="full_name" value="{{ old('full_name') }}" required autocomplete="name">
                        @error('full_name') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="field">
                        <label for="email">Email address <span class="req">*</span></label>
                        <input type="email" id="email" name="email" value="{{ old('email') }}" required autocomplete="email">
                        @error('email') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <x-public-site.phone-field label="Mobile / WhatsApp number" follows="country_id" required />
                    <div class="field">
                        <label for="country_id">Country <span class="req">*</span></label>
                        <select id="country_id" name="country_id" required autocomplete="country-name">
                            <option value="">Select your country</option>
                            @foreach ($countries as $id => $country)
                                <option value="{{ $id }}" @selected((string) old('country_id') === (string) $id)>{{ $country }}</option>
                            @endforeach
                        </select>
                        @error('country_id') <div class="error">Please choose your country.</div> @enderror
                    </div>
                    <div class="field">
                        <label for="city">City <span class="muted">(optional)</span></label>
                        <input type="text" id="city" name="city" value="{{ old('city') }}" autocomplete="address-level2">
                    </div>
                    <div class="field">
                        <label for="address">Full address <span class="muted">(optional)</span></label>
                        <input type="text" id="address" name="address" value="{{ old('address') }}" autocomplete="street-address">
                    </div>
                    <div class="field">
                        <label for="emergency_contact_full_name">Emergency contact full name <span class="muted">(optional)</span></label>
                        <input type="text" id="emergency_contact_full_name" name="emergency_contact_full_name" value="{{ old('emergency_contact_full_name') }}">
                        @error('emergency_contact_full_name') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <x-public-site.phone-field label="Emergency contact mobile" prefix="emergency_contact_mobile" follows="country_id" optional />
                </div>
                <div class="field">
                    <label for="notes">Special message / requirements <span class="muted">(optional)</span></label>
                    <textarea id="notes" name="notes" maxlength="2000" placeholder="Dietary needs, flight times, questions…" oninput="this.nextElementSibling.textContent = this.value.length + ' / 2000'">{{ old('notes') }}</textarea>
                    <div class="muted">{{ mb_strlen(old('notes', '')) }} / 2000</div>
                </div>
            </section>

            @if ($hasCustomisation)
                <section class="card">
                    <h2 class="step"><span>3</span> Customise your trip <span class="muted">(optional)</span></h2>

                    @if ($extras->isNotEmpty())
                        <div class="field">
                            <label>Optional extras</label>
                            @foreach ($extras as $item)
                                <label class="check">
                                    <input type="checkbox" name="extras[]" value="{{ $item->include_exclude_id }}" @checked(in_array($item->include_exclude_id, old('extras', [])))>
                                    <span class="grow">{{ $item->includeExclude->title }}</span>
                                    <span class="muted">{{ Money::format($item->unit_price, $currency) }} {{ strtolower($unitLabel($item->includeExclude->pricing_unit?->value)) }}</span>
                                </label>
                            @endforeach
                        </div>
                    @endif

                    @if ($package->services->isNotEmpty())
                        <div class="field">
                            <label>Add-on activities &amp; services</label>
                            @foreach ($package->services as $service)
                                <label class="check">
                                    <input type="checkbox" name="addons[]" value="{{ $service->id }}" @checked(in_array($service->id, old('addons', [])))>
                                    <span class="grow">{{ $service->name }}@if ($service->description)<br><span class="muted">{{ $service->description }}</span>@endif</span>
                                    <span class="muted">{{ Money::format($service->pivot->price, $currency) }} {{ strtolower($unitLabel($service->pricing_unit?->value)) }}</span>
                                </label>
                            @endforeach
                        </div>
                    @endif
                </section>
            @endif
        </div>

        <aside class="sticky">
            <div class="card summary-card">
                <h2>Booking summary</h2>
                @php($selectedPercent = (int) old('pay_percent', $payPercentChoices[0]))

                @if (count($payPercentChoices) > 1)
                    <fieldset style="border: 0; margin: 0 0 10px; padding: 0;">
                        <legend style="font-weight: 600; padding: 0;">How much would you like to pay now?</legend>
                        @foreach ($payPercentChoices as $choice)
                            <label class="check">
                                <input type="radio" name="pay_percent" value="{{ $choice }}" @checked($selectedPercent === $choice)>
                                <span class="grow">{{ $choice === 100 ? 'Full amount (100%)' : "{$choice}% deposit" }}</span>
                            </label>
                        @endforeach
                    </fieldset>
                    @error('pay_percent') <div class="error">Choose one of the payment options.</div> @enderror
                @else
                    <input type="hidden" name="pay_percent" value="{{ $payPercentChoices[0] }}">
                @endif

                <table class="summary">
                    <tr><td>Price per person</td><td class="num">{{ Money::format($estimator['price'], $currency) }}</td></tr>
                    <tr><td>Travellers</td><td class="num" id="summary-pax"></td></tr>
                    <tbody id="estimate-lines"></tbody>
                    <tr class="total"><td>Total price</td><td class="num" id="estimate-total"></td></tr>
                    <tr class="deposit"><td id="deposit-label">Pay now</td><td class="num" id="estimate-deposit"></td></tr>
                    <tr id="voucher-line" hidden><td>Gift voucher credit</td><td class="num saved" id="estimate-voucher"></td></tr>
                    <tr id="due-line" class="total" hidden><td>Due now</td><td class="num" id="estimate-due"></td></tr>
                </table>

                @foreach ($paymentNotes as $note)
                    <div class="payment-note" data-percent="{{ $note['percent'] }}" style="margin: 8px 0;">
                        @if ($note['percent'] > 0)
                            <table class="summary">
                                <tr><td>{{ $note['label'] }} bank charge ({{ $note['percentLabel'] }}%)</td><td class="num note-charge"></td></tr>
                                <tr class="total"><td>Payable if you pay by {{ $note['label'] }}</td><td class="num note-total"></td></tr>
                            </table>
                        @endif
                        @if ($note['message'])
                            <div class="muted">@if ($note['percent'] <= 0)<strong>{{ $note['label'] }}:</strong> @endif{{ $note['message'] }}</div>
                        @endif
                    </div>
                @endforeach

                <div class="code-box">
                    <label for="promo_code">Promo code</label>
                    <div class="code-row">
                        <input type="text" id="promo_code" name="promo_code" value="{{ old('promo_code') }}" placeholder="Enter code" autocomplete="off">
                        <button type="button" class="btn ghost" data-apply="promo">Apply</button>
                    </div>
                    <div class="code-msg" id="promo-msg">@error('promo_code'){{ $message }}@enderror</div>
                </div>

                <div class="code-box">
                    <label for="gift_voucher">Gift voucher</label>
                    <div class="code-row">
                        <input type="text" id="gift_voucher" name="gift_voucher" value="{{ old('gift_voucher') }}" placeholder="Voucher code" autocomplete="off">
                        <button type="button" class="btn ghost" data-apply="voucher">Apply</button>
                    </div>
                    <div class="code-msg" id="voucher-msg">@error('gift_voucher'){{ $message }}@enderror</div>
                </div>

                <label class="check" style="border: 0;">
                    <input type="checkbox" name="terms" value="1" @checked(old('terms')) required>
                    <span class="grow">I agree to the @if ($termsUrl)<a href="{{ $termsUrl }}" target="_blank" rel="noopener">terms and conditions</a>@else booking terms @endif and that {{ $tenant->name }} may contact me about this trip.</span>
                </label>
                @error('terms') <div class="error">Please accept the booking terms.</div> @enderror

                <button type="submit" class="btn block" id="booking-submit" style="margin-top: 12px;" disabled>Book now</button>
                <div class="muted" id="booking-hint" style="margin-top: 6px;">Fill in the required fields (<span class="req">*</span>) and accept the terms to book.</div>
                <p class="muted" style="margin-bottom: 0;">
                    <span id="deposit-note" hidden></span>
                    The final price is confirmed on the payment page.
                </p>
            </div>
        </aside>
    </div>
</form>

<script>
    (() => {
        const data = @json($estimator);
        const checkUrl = @json(route('public.book.check-code', $package->package_code));
        const form = document.getElementById('booking-form');
        const fmt = new Intl.NumberFormat(undefined, { style: 'currency', currency: @json($currency), currencyDisplay: 'code' });
        const money = (cents) => fmt.format(cents / 100);
        const units = (unit, pax, days) => ({ per_trip: 1, per_day: days, per_person: pax, per_person_per_day: pax * days })[unit] ?? pax;
        const applied = { promo: null, voucher: null };

        const bestTier = (pax) => {
            const matching = data.tiers.filter((tier) => tier.min <= pax && (tier.max === null || tier.max >= pax));
            matching.sort((a, b) => (b.packageId !== null) - (a.packageId !== null) || b.min - a.min);
            return matching[0] ?? null;
        };

        const setText = (id, text) => { document.getElementById(id).textContent = text; };

        const render = () => {
            const pax = Math.max(1, parseInt(form.pax_count.value || '1', 10));
            const lines = [];
            const base = data.price * pax;
            lines.push(['Subtotal', base]);

            let total = base;
            const tier = (data.fixedGroup || pax > 1) ? bestTier(pax) : null;
            if (tier) {
                const off = Math.min(base, tier.type === 'percentage' ? Math.round(base * tier.value / 100) : tier.value * pax);
                if (off > 0) { lines.push(['Group discount saved', -off, true]); total -= off; }
            }

            const picked = (name) => [...form.querySelectorAll(`input[name="${name}[]"]:checked`)].map((input) => parseInt(input.value, 10));
            for (const [name, list] of [['extras', data.extras], ['addons', data.addons]]) {
                for (const id of picked(name)) {
                    const item = list.find((entry) => entry.id === id);
                    if (!item) continue;
                    const amount = item.price * units(item.unit, pax, data.days);
                    const label = form.querySelector(`input[name="${name}[]"][value="${id}"]`).closest('label').querySelector('.grow').firstChild.textContent.trim();
                    lines.push([label, amount]);
                    total += amount;
                }
            }

            total = Math.max(0, total);
            if (applied.promo) {
                const off = Math.min(total, applied.promo.type === 'percent' ? Math.round(total * applied.promo.value / 100) : applied.promo.value);
                if (off > 0) { lines.push([`Promo code ${applied.promo.code}`, -off, true]); total -= off; }
            }

            document.getElementById('estimate-lines').innerHTML = lines
                .map(([label, amount, saved]) => `<tr><td>${label.replace(/</g, '&lt;')}</td><td class="num${saved ? ' saved' : ''}">${amount < 0 ? '− ' : ''}${money(Math.abs(amount))}</td></tr>`)
                .join('');
            setText('summary-pax', pax);
            setText('estimate-total', money(total));

            const deposit = parseInt(form.pay_percent.value, 10);
            const payNow = deposit >= 100 ? total : Math.round(total * deposit / 100);
            setText('estimate-deposit', money(payNow));
            setText('deposit-label', deposit >= 100 ? 'Pay now' : `Deposit to confirm (${deposit}%)`);
            const depositNote = document.getElementById('deposit-note');
            depositNote.hidden = deposit >= 100;
            depositNote.textContent = `You pay a ${deposit}% deposit now; we'll send a secure link for the balance before your trip.`;

            const credit = applied.voucher ? Math.min(applied.voucher.balance, payNow) : 0;
            document.getElementById('voucher-line').hidden = credit <= 0;
            document.getElementById('due-line').hidden = credit <= 0;
            setText('estimate-voucher', `− ${money(credit)}`);
            setText('estimate-due', money(payNow - credit));

            // The bank charge is worked out on what is actually paid now.
            for (const note of document.querySelectorAll('.payment-note')) {
                const percent = parseFloat(note.dataset.percent);
                if (percent <= 0) continue;
                const charge = Math.round((payNow - credit) * percent / 100);
                note.querySelector('.note-charge').textContent = money(charge);
                note.querySelector('.note-total').textContent = money(payNow - credit + charge);
            }
        };

        const showMessage = (kind, text, ok) => {
            const box = document.getElementById(`${kind}-msg`);
            box.textContent = text;
            box.className = `code-msg ${ok ? 'ok' : 'bad'}`;
        };

        const applyCode = async (kind) => {
            const input = form[kind === 'promo' ? 'promo_code' : 'gift_voucher'];
            const code = input.value.trim();
            applied[kind] = null;
            render();
            if (code === '') { showMessage(kind, '', true); return; }

            try {
                const response = await fetch(checkUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': form._token.value },
                    body: JSON.stringify({ kind, code, email: form.email.value || null }),
                });
                if (response.status === 429) { showMessage(kind, 'Too many attempts. Please wait a minute and try again.', false); return; }
                const result = await response.json();
                if (!response.ok || !result.valid) { showMessage(kind, result.message ?? 'That code could not be applied.', false); return; }
                applied[kind] = kind === 'promo'
                    ? { code: code.toUpperCase(), type: result.type, value: result.value }
                    : { balance: result.balance };
                showMessage(kind, kind === 'voucher' ? `${result.message} Balance ${money(result.balance)}.` : result.message, true);
                render();
            } catch (error) {
                showMessage(kind, 'Could not check the code. It will be checked again when you book.', false);
            }
        };

        form.querySelectorAll('[data-apply]').forEach((button) => button.addEventListener('click', () => applyCode(button.dataset.apply)));
        for (const [name, kind] of [['promo_code', 'promo'], ['gift_voucher', 'voucher']]) {
            form[name].addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); applyCode(kind); } });
            form[name].addEventListener('input', () => { if (applied[kind]) { applied[kind] = null; showMessage(kind, '', true); render(); } });
        }

        // The arrival date has to fall before the chosen start date.
        form.start_date?.addEventListener('change', () => {
            if (!form.start_date.value) return;
            const day = new Date(`${form.start_date.value}T00:00:00Z`);
            day.setUTCDate(day.getUTCDate() - 1);
            form.arrival_date.max = day.toISOString().slice(0, 10);
        });
        form.start_date?.dispatchEvent(new Event('change'));

        const endDate = document.getElementById('end-date');
        const renderEndDate = () => {
            if (!endDate) return;
            const start = form.start_date.value ? new Date(`${form.start_date.value}T00:00:00`) : null;
            if (!start || Number.isNaN(start.getTime())) { endDate.textContent = ''; return; }
            start.setDate(start.getDate() + parseInt(endDate.dataset.days, 10) - 1);
            endDate.textContent = `Ends ${start.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })}`;
        };

        // Book now stays disabled until every required field is filled in and valid.
        const submit = document.getElementById('booking-submit');
        const required = [...form.querySelectorAll('[required], #arrival_date')];
        const refreshSubmit = () => {
            const ready = required.every((field) => field.type === 'checkbox' ? field.checked : (!field.required || field.value.trim() !== '') && field.checkValidity());
            submit.disabled = !ready;
            document.getElementById('booking-hint').hidden = ready;
        };

        form.addEventListener('input', () => { render(); renderEndDate(); refreshSubmit(); });
        form.addEventListener('change', () => { render(); renderEndDate(); refreshSubmit(); });
        form.addEventListener('submit', () => {
            const button = document.getElementById('booking-submit');
            button.disabled = true;
            button.textContent = 'Please wait…';
        });
        // Coming back from the payment page restores this page from the back/forward cache.
        window.addEventListener('pageshow', () => {
            submit.textContent = 'Book now';
            refreshSubmit();
        });

        render();
        renderEndDate();
        refreshSubmit();
        if (form.promo_code.value.trim() !== '' && !document.getElementById('promo-msg').textContent.trim()) applyCode('promo');
        if (form.gift_voucher.value.trim() !== '' && !document.getElementById('voucher-msg').textContent.trim()) applyCode('voucher');
        for (const kind of ['promo', 'voucher']) {
            const box = document.getElementById(`${kind}-msg`);
            if (box.textContent.trim()) box.className = 'code-msg bad';
        }
    })();
</script>
