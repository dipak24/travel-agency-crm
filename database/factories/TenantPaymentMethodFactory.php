<?php

namespace Database\Factories;

use App\Enums\ManualPaymentType;
use App\Models\TenantPaymentMethod;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TenantPaymentMethod>
 */
class TenantPaymentMethodFactory extends Factory
{
    protected $model = TenantPaymentMethod::class;

    public function definition(): array
    {
        return [
            'type' => ManualPaymentType::BankTransfer,
            'title' => fake()->unique()->company().' account',
            'currency' => null,
            'details' => [['label' => 'Account number', 'value' => fake()->numerify('##########')]],
            'instructions' => null,
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
