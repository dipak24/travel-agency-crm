<?php

namespace Database\Factories;

use App\Enums\ReviewPlatform;
use App\Models\TenantReviewChannel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TenantReviewChannel>
 */
class TenantReviewChannelFactory extends Factory
{
    protected $model = TenantReviewChannel::class;

    public function definition(): array
    {
        return [
            'platform' => ReviewPlatform::Google,
            'label' => null,
            'url' => 'https://g.page/r/'.fake()->unique()->lexify('??????????').'/review',
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
