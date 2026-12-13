<?php

namespace Database\Factories;

use App\Models\Connection;
use App\Models\ConnectionCall;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ConnectionCall>
 */
class ConnectionCallFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'connection_id' => Connection::factory(),
            'call_id' => (string) Str::uuid(),
            'tool' => 'read_report',
            'input' => '{"report":"weekly"}',
            'is_error' => false,
            'duration_ms' => 120,
            'created_at' => now(),
        ];
    }
}
