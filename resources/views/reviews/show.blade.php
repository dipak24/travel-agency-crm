<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Review your trip — {{ $tenant->name }}</title>
    <style>
        :root { color-scheme: light; --accent: {{ $accentColor }}; }
        * { box-sizing: border-box; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f4f5f7; color: #1f2430; margin: 0; padding: 32px 16px; line-height: 1.45; }
        .card { max-width: 480px; margin: 0 auto; background: #fff; border-radius: 14px; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08); padding: 28px; text-align: center; }
        .card img { max-height: 56px; max-width: 180px; margin-bottom: 12px; }
        h1 { font-size: 20px; margin: 0 0 8px; }
        p { color: #4b5563; margin: 0 0 20px; }
        .channel { display: block; padding: 13px 16px; margin-top: 10px; border-radius: 8px; background: var(--accent); color: #fff; text-decoration: none; font-weight: 600; }
        .channel:hover { filter: brightness(0.92); }
    </style>
</head>
<body>
    <div class="card">
        @if ($logoUrl)
            <img src="{{ $logoUrl }}" alt="{{ $tenant->name }}">
        @endif
        <h1>How was {{ $booking->trip_name }}?</h1>

        @if ($channels->isNotEmpty())
            <p>Thank you for travelling with {{ $tenant->name }}. Please share your experience on any of these sites.</p>
            @foreach ($channels as $channel)
                <a class="channel" href="{{ $channel->url }}" target="_blank" rel="noopener noreferrer">Review us on {{ $channel->displayName() }}</a>
            @endforeach
        @else
            <p>Thank you for travelling with {{ $tenant->name }}.</p>
        @endif
    </div>
</body>
</html>
