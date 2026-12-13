<?php

namespace App\Rules;

use App\Support\PhoneNumber;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Compares the normalised number, so "98604 72487" can't slip past an existing "9860472487".
 * The given query decides the uniqueness scope (tenant-scoped, platform-wide, ...).
 */
class UniquePhoneNumber implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function __construct(
        private readonly Builder $query,
        private readonly string $prefix,
        private readonly int|string|null $ignoreKey = null,
    ) {}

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
        $dialCode = data_get($this->data, Str::replaceLast('_number', '_dial_code', $attribute));
        $phone = PhoneNumber::from(is_string($dialCode) ? $dialCode : null, is_string($value) ? $value : null);

        if ($phone === null) {
            return;
        }

        $taken = (clone $this->query)
            ->where("{$this->prefix}_dial_code", $phone->dialCode)
            ->where("{$this->prefix}_number", $phone->number)
            ->when($this->ignoreKey !== null, fn (Builder $query): Builder => $query->whereKeyNot($this->ignoreKey))
            ->exists();

        if ($taken) {
            $fail('This phone number is already in use.');
        }
    }
}
