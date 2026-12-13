<?php

namespace Database\Factories;

use App\Models\LeadCustomField;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeadCustomField>
 */
class LeadCustomFieldFactory extends Factory
{
    protected $model = LeadCustomField::class;

    public function definition(): array
    {
        return [
            'question' => fake()->sentence(),
            'answer' => fake()->sentence(),
            'sort_order' => 1,
        ];
    }
}
