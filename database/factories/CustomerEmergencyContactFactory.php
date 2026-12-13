<?php

namespace Database\Factories;

use App\Models\CustomerEmergencyContact;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerEmergencyContact>
 */
class CustomerEmergencyContactFactory extends Factory
{
    protected $model = CustomerEmergencyContact::class;

    public function definition(): array
    {
        return [
            'full_name' => fake()->name(),
            'relationship' => 'Spouse',
            'mobile_dial_code' => '+977',
            'mobile_number' => fake()->numerify('98########'),
        ];
    }
}
