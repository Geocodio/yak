<?php

namespace Database\Factories;

use App\Models\Connection;
use App\Models\ConnectionCredential;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConnectionCredential>
 */
class ConnectionCredentialFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'connection_id' => Connection::factory(),
            'user_id' => User::factory(),
            'secret' => ['token' => 'example-token'],
        ];
    }
}
