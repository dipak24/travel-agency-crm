<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Payment details — {{ $tenant->name }}</title>
    <style>
        :root { color-scheme: light; --accent: {{ $accentColor }}; }
        * { box-sizing: border-box; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f4f5f7; color: #1f2430; margin: 0; padding: 32px 16px; line-height: 1.45; }
        .card { max-width: 640px; margin: 0 auto; background: #fff; border-radius: 14px; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08); overflow: hidden; }
        .header { padding: 24px 28px; border-bottom: 4px solid var(--accent); display: flex; align-items: center; gap: 16px; }
        .header img { max-height: 56px; max-width: 180px; }
        .agency { font-weight: 700; font-size: 18px; }
        .muted { color: #6b7280; font-size: 13px; }
        .section { padding: 22px 28px; border-bottom: 1px solid #edeef1; }
        .section:last-child { border-bottom: none; }
        .balance { font-size: 30px; font-weight: 700; margin: 2px 0 6px; }
        h2 { font-size: 16px; margin: 0 0 4px; }
        dl { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 3fr); gap: 6px 16px; margin: 12px 0 0; font-size: 14px; }
        dt { color: #6b7280; }
        dd { margin: 0; font-weight: 600; overflow-wrap: anywhere; }
        .instructions { white-space: pre-line; font-size: 14px; margin: 12px 0 0; }
        @media (max-width: 520px) { .section, .header { padding-left: 18px; padding-right: 18px; } dl { grid-template-columns: 1fr; gap: 0; } dd { margin-bottom: 8px; } }
    </style>
</head>
<body>
    <div class="card">
        <div class="header">
            @if ($logoUrl)
                <img src="{{ $logoUrl }}" alt="{{ $tenant->name }}">
            @endif
            <div>
                <div class="agency">{{ $tenant->name }}</div>
                <div class="muted">Payment details</div>
            </div>
        </div>

        @if ($invoice)
            <div class="section">
                @if ($balanceDue > 0)
                    <div class="muted">Amount due</div>
                    <div class="balance">{{ \App\Support\Money::format($balanceDue, $invoice->currency) }}</div>
                    <div>Please quote <strong>{{ $invoice->invoice_no }}</strong> as your payment reference.</div>
                @else
                    <div>Invoice <strong>{{ $invoice->invoice_no }}</strong> is fully paid. Nothing is due.</div>
                @endif
            </div>
        @endif

        @if (! $invoice || $balanceDue > 0)
            @forelse ($methods as $method)
                <div class="section">
                    <h2>{{ $method->title }}</h2>
                    <div class="muted">{{ $method->type->getLabel() }}@if ($method->currency) · {{ $method->currency }}@endif</div>

                    @if (filled($method->details))
                        <dl>
                            @foreach ($method->details as $row)
                                @if (filled($row['value'] ?? null))
                                    <dt>{{ $row['label'] ?? '' }}</dt>
                                    <dd>{{ $row['value'] }}</dd>
                                @endif
                            @endforeach
                        </dl>
                    @endif

                    @if ($method->instructions)
                        <p class="instructions">{{ $method->instructions }}</p>
                    @endif
                </div>
            @empty
                <div class="section">No payment details are available here. Please contact {{ $tenant->name }}.</div>
            @endforelse

            <div class="section muted">
                After paying, send your receipt to {{ $tenant->name }} so the payment can be confirmed.
                @if ($tenant->phoneNumber('phone') || $tenant->phoneNumber('mobile'))
                    Phone: {{ collect([$tenant->formattedPhone('phone'), $tenant->formattedPhone('mobile')])->filter()->unique()->implode(' · ') }}.
                @endif
            </div>
        @endif
    </div>
</body>
</html>
