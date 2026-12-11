<?php

namespace App\Models\Concerns;

use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * For models holding phone numbers as `{prefix}_dial_code`, `{prefix}_number` and
 * `{prefix}_is_verified` columns (see the `phone` Blueprint macro). Numbers are normalised on
 * every save, and changing one drops its verified flag. `is_verified` is not fillable.
 */
trait HasPhoneNumbers
{
    /**
     * @return list<string>
     */
    abstract public function phonePrefixes(): array;

    public static function bootHasPhoneNumbers(): void
    {
        static::saving(function (Model $model): void {
            /** @var self&Model $model */
            $model->normalisePhoneNumbers();
        });
    }

    public function normalisePhoneNumbers(): void
    {
        foreach ($this->phonePrefixes() as $prefix) {
            if (! $this->isDirty(["{$prefix}_dial_code", "{$prefix}_number"])) {
                continue;
            }

            $dialCode = PhoneNumber::normaliseDialCode($this->getAttribute("{$prefix}_dial_code"));
            $number = PhoneNumber::normaliseNumber($this->getAttribute("{$prefix}_number"), $dialCode);

            $this->setAttribute("{$prefix}_number", $number);
            $this->setAttribute("{$prefix}_dial_code", $number === null ? null : $dialCode);

            if ($this->isDirty(["{$prefix}_dial_code", "{$prefix}_number"]) && ! $this->isDirty("{$prefix}_is_verified")) {
                $this->setAttribute("{$prefix}_is_verified", false);
            }
        }
    }

    public function phoneNumber(string $prefix): ?PhoneNumber
    {
        return PhoneNumber::from($this->getAttribute("{$prefix}_dial_code"), $this->getAttribute("{$prefix}_number"));
    }

    public function formattedPhone(string $prefix): ?string
    {
        return $this->phoneNumber($prefix)?->format();
    }

    /**
     * Matches a search term against the national number, with or without the dial code.
     * A term without digits matches nothing.
     *
     * @param  Builder<covariant Model>  $query
     */
    public function scopeWherePhoneLike(Builder $query, string $prefix, string $search): void
    {
        $digits = PhoneNumber::digits($search);

        if ($digits === '') {
            $query->whereRaw('1 = 0');

            return;
        }

        $grammar = $query->getQuery()->getGrammar();
        $dialCode = $grammar->wrap($query->qualifyColumn("{$prefix}_dial_code"));
        $number = $grammar->wrap($query->qualifyColumn("{$prefix}_number"));

        $query->whereRaw("replace(coalesce({$dialCode}, ''), '+', '') || {$number} like ?", ["%{$digits}%"]);
    }
}
