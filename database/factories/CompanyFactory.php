<?php

namespace Database\Factories;

use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Company>
 */
class CompanyFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'pan_number' => fake()->unique()->numerify('#########'),
            'email' => fake()->unique()->companyEmail(),
            'phone_dial_code' => '+977',
            'phone_number' => fake()->unique()->numerify('98########'),
            'address' => fake()->streetAddress(),
            'currency' => 'USD',
        ];
    }
}
