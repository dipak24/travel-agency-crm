<?php

namespace App\Rules;

use App\Support\PhoneNumber;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/**
 * Validates a `{prefix}_number` field against its sibling `{prefix}_dial_code`. Spaces, dashes,
 * dots and brackets are accepted, because they are stripped before the number is stored.
 */
class ValidPhoneNumber implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match('/^[\d\s\-().]+$/', $value)) {
            $fail('Enter the phone number using digits only, without the dial code.');

            return;
        }

        $dialCode = data_get($this->data, Str::replaceLast('_number', '_dial_code', $attribute));
        $dialCode = is_string($dialCode) ? $dialCode : null;
        $number = (string) PhoneNumber::normaliseNumber($value, $dialCode);
        $maxDigits = PhoneNumber::MAX_DIGITS - strlen(PhoneNumber::digits($dialCode));

        if (strlen($number) < PhoneNumber::MIN_DIGITS || strlen($number) > $maxDigits) {
            $fail('Enter a valid phone number of '.PhoneNumber::MIN_DIGITS." to {$maxDigits} digits.");
        }
    }
}
