<?php

namespace Database\Factories;

use App\Models\OnePasswordVault;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OnePasswordVault>
 */
class OnePasswordVaultFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'token' => 'ops_test-token',
            'vault_id' => 'vault1',
            'name' => 'Yak',
            'items_count' => 2,
            'checked_at' => now(),
        ];
    }
}
