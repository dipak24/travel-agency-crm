<?php

namespace App\Models;

use Database\Factories\CountryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Platform-wide country master data (ISO 3166-1), seeded from database/data/countries.php by
 * CountrySeeder. Every module that needs a country or nationality stores a `*_id` pointing here
 * instead of free text; dropdowns use Country::options() / App\Filament\Forms\Components\CountrySelect.
 */
class Country extends Model
{
    /** @use HasFactory<CountryFactory> */
    use HasFactory;

    public const OPTIONS_CACHE_KEY = 'countries.options.v2';

    /** Dial codes several countries share, labelled by the ones people look for. */
    private const SHARED_DIAL_CODE_LABELS = [
        '+1' => 'United States, Canada',
        '+7' => 'Russia, Kazakhstan',
        '+39' => 'Italy',
        '+44' => 'United Kingdom',
        '+47' => 'Norway',
        '+61' => 'Australia',
        '+64' => 'New Zealand',
        '+212' => 'Morocco',
        '+262' => 'Réunion, Mayotte',
        '+358' => 'Finland',
        '+590' => 'Guadeloupe',
        '+599' => 'Curaçao, Caribbean Netherlands',
    ];

    protected $fillable = ['name', 'iso2', 'iso3', 'phone_code', 'nationality', 'is_active'];

    protected static function booted(): void
    {
        static::saved(fn (): bool => Cache::forget(self::OPTIONS_CACHE_KEY));
        static::deleted(fn (): bool => Cache::forget(self::OPTIONS_CACHE_KEY));
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * @param  Builder<Country>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * Active countries keyed by id, labelled by either the country name or the nationality.
     *
     * @param  'name'|'nationality'  $label
     * @return array<int, string>
     */
    public static function options(string $label = 'name'): array
    {
        return collect(static::cachedRows())
            ->mapWithKeys(fn (array $row): array => [$row['id'] => $label === 'nationality'
                ? "{$row['nationality']} ({$row['name']})"
                : $row['name']])
            ->all();
    }

    /**
     * Dial codes of the active countries keyed by the code itself, e.g. `+977` => `+977 (Nepal)`.
     *
     * @return array<string, string>
     */
    public static function dialCodeOptions(): array
    {
        return collect(static::cachedRows())
            ->filter(fn (array $row): bool => filled($row['phone_code']))
            ->groupBy('phone_code')
            ->map(fn (Collection $rows, string $code): string => "{$code} (".(self::SHARED_DIAL_CODE_LABELS[$code] ?? $rows->first()['name']).')')
            ->sortKeys(SORT_NATURAL)
            ->all();
    }

    /**
     * @return list<string>
     */
    public static function dialCodes(): array
    {
        return array_keys(static::dialCodeOptions());
    }

    public static function dialCodeFor(int|string|null $countryId): ?string
    {
        if (blank($countryId)) {
            return null;
        }

        return collect(static::cachedRows())->firstWhere('id', (int) $countryId)['phone_code'] ?? null;
    }

    /**
     * @return array<int, string> dial code keyed by country id
     */
    public static function dialCodesByCountry(): array
    {
        return collect(static::cachedRows())->pluck('phone_code', 'id')->filter()->all();
    }

    /**
     * @return list<array{id: int, name: string, nationality: string, phone_code: ?string}>
     */
    private static function cachedRows(): array
    {
        return Cache::rememberForever(self::OPTIONS_CACHE_KEY, fn (): array => static::query()
            ->active()
            ->orderBy('name')
            ->get(['id', 'name', 'nationality', 'phone_code'])
            ->map(fn (Country $country): array => $country->only(['id', 'name', 'nationality', 'phone_code']))
            ->all());
    }
}
