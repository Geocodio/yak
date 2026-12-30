<?php

namespace Database\Factories;

use App\Models\DatasetLogin;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DatasetLogin>
 */
class DatasetLoginFactory extends Factory
{
    protected $model = DatasetLogin::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['name' => strtoupper(fake()->unique()->lexify('LOGIN_??????')), 'value' => 'hunter-22'];
    }
}
