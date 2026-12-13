<?php

namespace App\Support;

/**
 * The one definition of how a phone number is stored: an E.164 dial code (`+977`) and the national
 * number as digits only (`9860472487`). Used by models, validation rules and public input alike.
 */
final readonly class PhoneNumber
{
    public const MIN_DIGITS = 4;

    /** E.164 caps dial code plus national number at 15 digits. */
    public const MAX_DIGITS = 15;

    /** Italian landlines keep their leading zero in international format. */
    private const KEEPS_TRUNK_ZERO = ['+39'];

    private function __construct(public string $dialCode, public string $number) {}

    public static function from(?string $dialCode, ?string $number): ?self
    {
        $dialCode = self::normaliseDialCode($dialCode);
        $number = self::normaliseNumber($number, $dialCode);

        return $dialCode === null || $number === null ? null : new self($dialCode, $number);
    }

    public static function normaliseDialCode(?string $dialCode): ?string
    {
        $digits = self::digits($dialCode);

        return $digits === '' ? null : "+{$digits}";
    }

    public static function normaliseNumber(?string $number, ?string $dialCode): ?string
    {
        $digits = self::digits($number);

        if (str_starts_with($digits, '0') && ! in_array(self::normaliseDialCode($dialCode), self::KEEPS_TRUNK_ZERO, true)) {
            $digits = substr($digits, 1);
        }

        return $digits === '' ? null : $digits;
    }

    public static function digits(?string $value): string
    {
        return preg_replace('/\D+/', '', (string) $value) ?? '';
    }

    public function e164(): string
    {
        return $this->dialCode.$this->number;
    }

    public function format(): string
    {
        return "{$this->dialCode} {$this->number}";
    }
}
