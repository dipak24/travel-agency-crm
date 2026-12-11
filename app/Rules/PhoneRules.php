<?php

namespace App\Rules;

use App\Models\Country;
use Illuminate\Validation\Rule;

/**
 * Request validation for one phone number, shared by every controller that accepts one.
 */
class PhoneRules
{
    /**
     * @param  string  $prefix  e.g. `mobile`, or `recipients.*.mobile`
     * @param  array<int, mixed>  $conditions  extra rules prepended to both fields, e.g. `exclude_if:...`
     * @return array<string, array<int, mixed>>
     */
    public static function for(string $prefix, bool $required = false, array $conditions = []): array
    {
        return [
            "{$prefix}_dial_code" => [
                ...$conditions,
                $required ? 'required' : "required_with:{$prefix}_number",
                'nullable', 'string', Rule::in(Country::dialCodes()),
            ],
            "{$prefix}_number" => [
                ...$conditions,
                $required ? 'required' : 'nullable',
                'string', 'max:30', new ValidPhoneNumber,
            ],
        ];
    }
}
