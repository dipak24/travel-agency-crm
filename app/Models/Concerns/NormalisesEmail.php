<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Support\Str;

/**
 * Stores `email` trimmed and lowercased, so leads, customers and subscribers match each other and
 * per-agency unique indexes can't be bypassed by changing the case.
 */
trait NormalisesEmail
{
    public static function normaliseEmail(?string $email): ?string
    {
        return blank($email) ? null : Str::lower(trim($email));
    }

    /**
     * @return Attribute<?string, ?string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (?string $value): ?string => static::normaliseEmail($value));
    }
}
