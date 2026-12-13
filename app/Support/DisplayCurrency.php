<?php

namespace App\Support;

/**
 * The currency to show for money that doesn't carry its own: the signed-in tenant's (staff or
 * customer), else the platform default. Records with a `currency` column use theirs instead.
 */
class DisplayCurrency
{
    public static function current(): string
    {
        return auth('tenant')->user()?->tenant?->currency
            ?? auth('customer')->user()?->tenant?->currency
            ?? Currencies::defaultCode();
    }
}
