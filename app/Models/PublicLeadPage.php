<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Services\PublicCatalogCache;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * An agency's public website configuration (tenant Settings → Website): theme, contact details,
 * whether the site is published, and an optional custom domain. The agency is always reachable on
 * its own subdomain ({slug}.{agency.domain}); a custom domain is only served once its DNS TXT
 * record has been verified (see App\Services\CustomDomainVerifier).
 */
class PublicLeadPage extends Model
{
    use BelongsToTenant;

    public const VERIFICATION_RECORD_PREFIX = '_travelcrm-verification';

    /**
     * @var array<string, string>
     */
    public const THEMES = [
        'classic' => 'Classic — full-width hero image, centred headline',
        'modern' => 'Modern — split hero, bold typography',
        'minimal' => 'Minimal — text-first, lots of white space',
    ];

    protected $fillable = [
        'custom_domain',
        'theme',
        'contact_settings',
        'booking_settings',
        'is_active',
    ];

    /**
     * Defaults for the agency's public booking pages (tenant Website settings → Online booking).
     *
     * @var array{trip_booking: bool, group_joining: bool, gift_vouchers: bool, deposit_percent: int, payment_options: list<int>}
     */
    public const BOOKING_DEFAULTS = [
        'trip_booking' => true,
        'group_joining' => true,
        'gift_vouchers' => true,
        'deposit_percent' => 25,
        'payment_options' => [10, 20, 100],
    ];

    /** Phone numbers inside `contact_settings`, each stored as {dial_code, number, is_verified}. */
    private const CONTACT_PHONES = ['phone', 'whatsapp'];

    protected static function booted(): void
    {
        static::saving(function (PublicLeadPage $page): void {
            if ($page->isDirty('contact_settings')) {
                $page->normaliseContactPhones();
            }
        });

        // A new or changed domain must prove ownership again before it is served.
        static::saving(function (PublicLeadPage $page): void {
            if ($page->isDirty('custom_domain')) {
                $page->custom_domain = filled($page->custom_domain) ? Str::lower(trim($page->custom_domain)) : null;
                $page->domain_verified_at = null;
                $page->domain_verification_token = $page->custom_domain === null ? null : Str::random(40);
            }
        });

        // The public API's /site response is cached per tenant.
        static::saved(fn (PublicLeadPage $page) => app(PublicCatalogCache::class)->flush($page->tenant_id));
        static::deleted(fn (PublicLeadPage $page) => app(PublicCatalogCache::class)->flush($page->tenant_id));
    }

    protected function casts(): array
    {
        return [
            'theme' => 'array',
            'contact_settings' => 'array',
            'booking_settings' => 'array',
            'is_active' => 'boolean',
            'domain_verified_at' => 'datetime',
        ];
    }

    public function contactPhone(string $key): ?PhoneNumber
    {
        $phone = $this->contact_settings[$key] ?? null;

        return is_array($phone) ? PhoneNumber::from($phone['dial_code'] ?? null, $phone['number'] ?? null) : null;
    }

    private function normaliseContactPhones(): void
    {
        $settings = $this->contact_settings ?? [];
        $original = $this->getOriginal('contact_settings') ?? [];

        foreach (self::CONTACT_PHONES as $key) {
            if (! array_key_exists($key, $settings)) {
                continue;
            }

            $phone = PhoneNumber::from($settings[$key]['dial_code'] ?? null, $settings[$key]['number'] ?? null);
            $previous = $original[$key] ?? [];

            $settings[$key] = $phone === null ? null : [
                'dial_code' => $phone->dialCode,
                'number' => $phone->number,
                'is_verified' => ($previous['dial_code'] ?? null) === $phone->dialCode
                    && ($previous['number'] ?? null) === $phone->number
                    && ($previous['is_verified'] ?? false),
            ];
        }

        $this->contact_settings = $settings;
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return array{trip_booking: bool, group_joining: bool, gift_vouchers: bool, deposit_percent: int, payment_options: list<int>}
     */
    public function bookingSettings(): array
    {
        $settings = array_merge(self::BOOKING_DEFAULTS, array_filter($this->booking_settings ?? [], fn ($value): bool => $value !== null));
        $settings['deposit_percent'] = max(1, min(100, (int) $settings['deposit_percent']));

        return $settings;
    }

    /**
     * The shares of the trip total a traveller may choose to pay when booking online: the minimum,
     * every offered option above it, and always the full price.
     *
     * @return list<int>
     */
    public function payPercentChoices(): array
    {
        $settings = $this->bookingSettings();
        $minimum = $settings['deposit_percent'];
        $offered = array_filter(
            array_map('intval', $settings['payment_options']),
            fn (int $percent): bool => $percent > $minimum && $percent < 100,
        );
        sort($offered);

        return array_values(array_unique([$minimum, ...$offered, 100]));
    }

    public function hasVerifiedDomain(): bool
    {
        return $this->custom_domain !== null && $this->domain_verified_at !== null;
    }

    /**
     * The DNS name the agency adds a TXT record to, e.g. _travelcrm-verification.trips.example.com.
     */
    public function verificationRecordName(): ?string
    {
        return $this->custom_domain === null ? null : self::VERIFICATION_RECORD_PREFIX.'.'.$this->custom_domain;
    }

    public function verificationRecordValue(): ?string
    {
        return $this->domain_verification_token === null ? null : 'travelcrm-site-verification='.$this->domain_verification_token;
    }
}
