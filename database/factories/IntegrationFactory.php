<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Integration;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Integration>
 */
class IntegrationFactory extends Factory
{
    protected $model = Integration::class;

    public function definition(): array
    {
        return [
            'provider' => 'claude',
            'mode' => 'api_token',
            'label' => fake()->unique()->word(),
            'token' => 'sk-ant-'.fake()->sha256(),
            'status' => 'authorized',
            'meta' => null,
        ];
    }
}
