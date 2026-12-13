{{-- Inline so the page needs no extra requests. Swap a drawing for the provider's official artwork here. --}}
<svg class="method-icon" data-method="{{ $method }}" viewBox="0 0 40 26" width="56" height="36" aria-hidden="true" focusable="false">
    <rect x="0.5" y="0.5" width="39" height="25" rx="4" fill="#fff" stroke="#d1d5db"/>
    @switch($method)
        @case('paypal')
            <text x="4" y="16.5" textLength="32" lengthAdjust="spacingAndGlyphs" font-family="Arial, Helvetica, sans-serif" font-size="10.5" font-weight="700" font-style="italic"><tspan fill="#003087">Pay</tspan><tspan fill="#0079c1">Pal</tspan></text>
            @break
        @case('hbl')
            {{-- Himalayan Bank's own emblem, as published on himalayanbank.com. --}}
            <image href="{{ asset('images/payments/himalayan-bank.png') }}" x="8" y="1" width="24" height="24"/>
            @break
        @case('pay_later')
            <circle cx="20" cy="13" r="8" fill="none" stroke="#4b5563" stroke-width="2"/>
            <path d="M20 8.5V13l3.5 2.5" fill="none" stroke="#4b5563" stroke-width="2" stroke-linecap="round"/>
            @break
        @default
            <rect x="8" y="6" width="24" height="14" rx="2" fill="none" stroke="#4b5563" stroke-width="2"/>
            <path d="M8 11h24" stroke="#4b5563" stroke-width="2"/>
    @endswitch
</svg>
