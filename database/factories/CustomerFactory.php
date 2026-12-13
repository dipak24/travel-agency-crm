<?php

namespace Database\Factories;

use App\Enums\CustomerStatus;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Customer>
 */
class CustomerFactory extends Factory
{
    protected $model = Customer::class;

    /**
     * Defaults to an already-activated, verified account — the common case in portal tests.
     */
    public function definition(): array
    {
        return [
            'full_name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'status' => CustomerStatus::Active,
            'mobile_dial_code' => '+977',
            'mobile_number' => fake()->unique()->numerify('98########'),
            'type' => 'individual',
        ];
    }

    /**
     * A staff-created customer that hasn't opened their setup link yet.
     */
    public function pending(): static
    {
        return $this->state([
            'password' => null,
            'status' => CustomerStatus::Pending,
            'email_verified_at' => null,
        ]);
    }

    public function suspended(): static
    {
        return $this->state(['status' => CustomerStatus::Suspended]);
    }
}
