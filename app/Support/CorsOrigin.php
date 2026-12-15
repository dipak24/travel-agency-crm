<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Validates and normalises a browser origin (`scheme://host[:port]`, no path) for the public API's
 * per-agency CORS allow-list. Only https is accepted, except for localhost during development.
 */
class CorsOrigin
{
    private const PATTERN = '/^(?<scheme>https?):\/\/(?<host>localhost|127\.0\.0\.1|(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63})(?::(?<port>\d{1,5}))?$/';

    /**
     * The canonical form of the origin, or null when it isn't an acceptable one.
     */
    public static function normalise(?string $value): ?string
    {
        $origin = rtrim(Str::lower(trim((string) $value)), '/');

        if (preg_match(self::PATTERN, $origin, $parts) !== 1) {
            return null;
        }

        $isLocal = in_array($parts['host'], ['localhost', '127.0.0.1'], true);

        if ($parts['scheme'] === 'http' && ! $isLocal) {
            return null;
        }

        if (isset($parts['port']) && $parts['port'] !== '' && (int) $parts['port'] > 65535) {
            return null;
        }

        return $origin;
    }

    /**
     * @param  array<int, mixed>|null  $origins
     * @return list<string>
     */
    public static function normaliseAll(?array $origins): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn (mixed $origin): ?string => is_string($origin) ? self::normalise($origin) : null, $origins ?? [])
        )));
    }
}
