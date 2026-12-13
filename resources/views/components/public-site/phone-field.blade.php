{{--
    Dial code + number for the public forms, submitting `{prefix}_dial_code` and `{prefix}_number`
    (nested under `group`, e.g. "purchaser" or "recipients.0"). With `follows` set to the id of a
    country <select>, choosing a country preselects the dial code while the number is still empty.
--}}
@props(['label', 'prefix' => 'mobile', 'group' => null, 'required' => false, 'optional' => false, 'value' => [], 'follows' => null])
@php
    use App\Models\Country;

    $segments = $group === null ? [] : explode('.', $group);
    $key = fn (string $part): string => implode('.', [...$segments, "{$prefix}_{$part}"]);
    $name = function (string $part) use ($segments, $prefix): string {
        $path = [...$segments, "{$prefix}_{$part}"];

        return array_shift($path).implode('', array_map(fn (string $segment): string => "[{$segment}]", $path));
    };
    $id = str_replace('.', '_', $key('number'));
    $dialCode = old($key('dial_code'), $value["{$prefix}_dial_code"] ?? ($follows ? Country::dialCodeFor(old($follows)) : null));
    $number = old($key('number'), $value["{$prefix}_number"] ?? null);
@endphp
<div class="field phone-field" @if ($follows) data-follows="{{ $follows }}" @endif>
    <label for="{{ $id }}">{{ $label }} @if ($required)<span class="req">*</span>@elseif ($optional)<span class="muted">(optional)</span>@endif</label>
    <div style="display: flex; gap: 8px;">
        <select name="{{ $name('dial_code') }}" aria-label="{{ $label }} dial code" autocomplete="tel-country-code" style="width: 38%; flex: none;" @required($required)>
            <option value="">Code</option>
            @foreach (Country::dialCodeOptions() as $code => $option)
                <option value="{{ $code }}" @selected((string) $dialCode === (string) $code)>{{ $option }}</option>
            @endforeach
        </select>
        <input type="tel" id="{{ $id }}" name="{{ $name('number') }}" value="{{ $number }}" autocomplete="tel-national" placeholder="Number without dial code" style="flex: 1; min-width: 0;" @required($required)>
    </div>
    @error($key('dial_code')) <div class="error">{{ $message }}</div> @enderror
    @error($key('number')) <div class="error">{{ $message }}</div> @enderror
</div>

@if ($follows)
    @once
        <script>
            document.addEventListener('change', (event) => {
                const dialCodes = @json(Country::dialCodesByCountry());
                document.querySelectorAll(`.phone-field[data-follows="${event.target.id}"]`).forEach((field) => {
                    const code = dialCodes[event.target.value];
                    if (code && !field.querySelector('input').value.trim()) {
                        field.querySelector('select').value = code;
                    }
                });
            });
        </script>
    @endonce
@endif
