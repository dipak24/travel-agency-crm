@php
    // Header designs are chosen on the Email Settings page (App\Support\EmailDesign).
    $isBanner = $headerStyle === \App\Support\EmailDesign::HEADER_BANNER;
    $isCentred = $headerStyle === \App\Support\EmailDesign::HEADER_LOGO;
    $font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>{{ $subject }}</title>
    {{-- Spacing and colours for the staff-written HTML, which carries no inline styles of its own. --}}
    <style>
        .email-body p { margin: 0 0 16px; }
        .email-body h2 { margin: 28px 0 12px; font-size: 20px; line-height: 1.3; color: #111827; }
        .email-body h3 { margin: 24px 0 10px; font-size: 17px; line-height: 1.35; color: #111827; }
        .email-body ul, .email-body ol { margin: 0 0 16px; padding-left: 22px; }
        .email-body li { margin: 0 0 6px; }
        .email-body blockquote { margin: 0 0 16px; padding: 4px 0 4px 16px; border-left: 3px solid {{ $brandColor }}; color: #4b5563; }
        .email-body a { color: {{ $brandColor }}; font-weight: 600; }
        .email-body > :first-child { margin-top: 0; }
        .email-body > :last-child { margin-bottom: 0; }
        .email-header p, .email-footer p { margin: 0 0 4px; }
        .email-header a { color: {{ $brandColor }}; }
        .email-banner a { color: #ffffff; }
        .email-footer a { color: #6b7280; }
        @media only screen and (max-width: 620px) {
            .email-pad { padding-left: 20px !important; padding-right: 20px !important; }
        }
    </style>
</head>
<body style="margin:0;padding:0;background:#f3f4f6;font-family:{!! $font !!};color:#1f2937;-webkit-text-size-adjust:100%;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f6;">
        <tr>
            <td align="center" style="padding:32px 12px;">
                <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;">
                    @if ($isCentred)
                        <tr>
                            <td align="center" class="email-header" style="padding:0 16px 20px;font-family:{!! $font !!};font-size:14px;line-height:1.5;color:#4b5563;text-align:center;">
                                @if ($logoUrl)
                                    <img src="{{ $logoUrl }}" alt="{{ $senderName }}" height="56" style="display:inline-block;height:56px;width:auto;max-width:100%;border:0;">
                                @else
                                    <div style="font-size:22px;font-weight:700;color:{{ $brandColor }};">{{ $senderName }}</div>
                                @endif
                                @if ($header)
                                    <div style="padding-top:8px;">{!! $header !!}</div>
                                @endif
                            </td>
                        </tr>
                    @endif

                    {{-- The card --}}
                    <tr>
                        <td style="background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;{{ $isBanner ? '' : "border-top:4px solid {$brandColor};" }}">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                                @if ($isBanner)
                                    <tr>
                                        <td bgcolor="{{ $brandColor }}" class="email-pad email-banner" style="background:{{ $brandColor }};border-radius:11px 11px 0 0;padding:24px 32px;font-family:{!! $font !!};font-size:14px;line-height:1.5;color:#ffffff;">
                                            @if ($logoUrl)
                                                <img src="{{ $logoUrl }}" alt="{{ $senderName }}" height="40" style="display:block;height:40px;width:auto;max-width:100%;border:0;">
                                            @else
                                                <div style="font-size:20px;font-weight:700;letter-spacing:0.01em;color:#ffffff;">{{ $senderName }}</div>
                                            @endif
                                            @if ($header)
                                                <div style="padding-top:6px;color:#ffffff;">{!! $header !!}</div>
                                            @endif
                                        </td>
                                    </tr>
                                @elseif (! $isCentred)
                                    <tr>
                                        <td class="email-pad email-header" style="padding:24px 32px 0;font-family:{!! $font !!};font-size:14px;line-height:1.5;color:#4b5563;">
                                            @if ($header)
                                                {!! $header !!}
                                            @else
                                                <div style="font-size:13px;font-weight:700;color:{{ $brandColor }};text-transform:uppercase;letter-spacing:0.06em;">{{ $senderName }}</div>
                                            @endif
                                        </td>
                                    </tr>
                                @endif
                                <tr>
                                    <td class="email-pad email-body" style="padding:{{ $isBanner || $isCentred ? '32px' : '20px 32px 32px' }};font-family:{!! $font !!};font-size:15px;line-height:1.65;color:#1f2937;">
                                        {!! $html !!}
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- The footer: social icons, who sent it, how to reach them, the legal line. --}}
                    <tr>
                        <td align="center" class="email-footer" style="padding:28px 16px 0;font-family:{!! $font !!};font-size:12px;line-height:1.6;color:#6b7280;text-align:center;">
                            @if ($socialLinks)
                                {{-- White icons on a brand colour circle, so one icon set fits every sender's colour. --}}
                                <table role="presentation" align="center" cellpadding="0" cellspacing="0" style="margin:0 auto 18px;">
                                    <tr>
                                        @foreach ($socialLinks as $link)
                                            <td style="padding:0 5px;">
                                                <a href="{{ $link['url'] }}" title="{{ $link['label'] }}" style="display:block;width:34px;height:34px;line-height:34px;border-radius:17px;background:{{ $brandColor }};text-align:center;text-decoration:none;">
                                                    <img src="{{ $link['icon'] }}" alt="{{ $link['label'] }}" width="16" height="16" style="display:inline-block;width:16px;height:16px;border:0;vertical-align:middle;color:#ffffff;font-size:9px;">
                                                </a>
                                            </td>
                                        @endforeach
                                    </tr>
                                </table>
                            @endif

                            <div style="font-size:14px;font-weight:700;color:#374151;padding-bottom:6px;">{{ $senderName }}</div>

                            @if ($footer)
                                {!! $footer !!}
                            @else
                                @isset($contact['address'])
                                    <p style="margin:0 0 4px;">{{ $contact['address'] }}</p>
                                @endisset
                                @if (isset($contact['phone']) || isset($contact['email']) || isset($contact['website']))
                                    <p style="margin:0 0 4px;">
                                        @isset($contact['phone'])
                                            <span style="white-space:nowrap;">{{ $contact['phone'] }}</span>
                                        @endisset
                                        @isset($contact['email'])
                                            @isset($contact['phone'])&nbsp;·&nbsp;@endisset
                                            <a href="mailto:{{ $contact['email'] }}" style="color:#6b7280;">{{ $contact['email'] }}</a>
                                        @endisset
                                        @isset($contact['website'])
                                            @if (isset($contact['phone']) || isset($contact['email']))&nbsp;·&nbsp;@endif
                                            <a href="{{ $contact['website'] }}" style="color:#6b7280;">{{ preg_replace('#^https?://(www\.)?|/$#i', '', $contact['website']) }}</a>
                                        @endisset
                                    </p>
                                @endif
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <td align="center" class="email-footer" style="padding:16px 16px 0;font-family:{!! $font !!};font-size:11px;line-height:1.6;color:#9ca3af;text-align:center;">
                            <div style="border-top:1px solid #e5e7eb;padding-top:16px;">
                                @if ($unsubscribeUrl)
                                    You are receiving this because you are on our mailing list.
                                    <a href="{{ $unsubscribeUrl }}" style="color:#6b7280;">Unsubscribe</a>.<br>
                                @endif
                                &copy; {{ $year }} {{ $senderName }}. All rights reserved.
                            </div>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
