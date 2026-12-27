<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ApplicationClient;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApplicationClient>
 */
class ApplicationClientFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => fake()->words(2, asText: true),
        ];
    }
}
