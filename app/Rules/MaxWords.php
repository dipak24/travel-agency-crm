<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class MaxWords implements ValidationRule
{
    public function __construct(private readonly int $limit) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $words = count(preg_split('/\s+/u', (string) $value, -1, PREG_SPLIT_NO_EMPTY) ?: []);

        if ($words > $this->limit) {
            $fail("The description may not be longer than {$this->limit} words (currently {$words}).");
        }
    }
}
