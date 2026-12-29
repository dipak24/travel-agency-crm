<?php

namespace App\Support;

/**
 * The design choices a sender (a tenant, or the platform) makes for its emails on the Email
 * Settings page, drawn by the shared layout (resources/views/emails/templated.blade.php): which
 * header design to use and which social profiles to link in the footer. Everything is coloured
 * with the sender's own brand colour, so no design needs hand-written HTML.
 */
class EmailDesign
{
    public const HEADER_SIMPLE = 'simple';

    public const HEADER_BANNER = 'banner';

    public const HEADER_LOGO = 'logo';

    /**
     * @var array<string, string>
     */
    public const HEADER_STYLES = [
        self::HEADER_SIMPLE => 'Simple — name above the message',
        self::HEADER_BANNER => 'Banner — logo or name on a brand colour bar',
        self::HEADER_LOGO => 'Centred — logo or name in the middle',
    ];

    /**
     * Networks with an icon in public/images/email/social/{key}.png (white, drawn on a brand
     * colour circle). Shown in this order.
     *
     * @var array<string, string>
     */
    public const SOCIAL_NETWORKS = [
        'facebook' => 'Facebook',
        'instagram' => 'Instagram',
        'linkedin' => 'LinkedIn',
        'youtube' => 'YouTube',
        'x' => 'X (Twitter)',
        'tiktok' => 'TikTok',
        'whatsapp' => 'WhatsApp',
    ];

    /**
     * Merge tags about the sender itself. Usable in the header and footer text and in the subject
     * and body of every email template of a tenant; filled in by EmailTemplates::senderTags().
     *
     * @var list<string>
     */
    public const TENANT_TAGS = ['tenant_name', 'tenant_email', 'tenant_phone', 'tenant_address', 'tenant_website', 'current_year'];

    /**
     * The same for the platform's own emails.
     *
     * @var list<string>
     */
    public const PLATFORM_TAGS = ['app_name', 'app_url', 'current_year'];

    /**
     * Starting wording for the header and footer editors, offered by "Insert sample wording".
     *
     * @return array{email_header: string, email_footer: string}
     */
    public static function sample(bool $forTenant): array
    {
        return $forTenant
            ? [
                'email_header' => '<p>Your journey, our passion</p>',
                'email_footer' => '<p>{{ tenant_address }}</p>'
                    .'<p>{{ tenant_phone }} · {{ tenant_email }} · {{ tenant_website }}</p>'
                    .'<p>Thank you for travelling with {{ tenant_name }}.</p>',
            ]
            : [
                'email_header' => '<p>Software for travel agencies</p>',
                'email_footer' => '<p>{{ app_url }}</p><p>Thank you for using {{ app_name }}.</p>',
            ];
    }

    /**
     * Keeps only known networks with a web address, in display order.
     *
     * @param  array<string, mixed>|null  $links
     * @return array<string, string>
     */
    public static function socialLinks(?array $links): array
    {
        return collect(self::SOCIAL_NETWORKS)
            ->map(fn (string $label, string $key): string => trim((string) ($links[$key] ?? '')))
            ->filter(fn (string $url): bool => preg_match('#^https?://#i', $url) === 1)
            ->all();
    }
}
