<?php

namespace Database\Factories;

use App\Enums\ConnectionAccess;
use App\Enums\ConnectionAccountMode;
use App\Enums\ConnectionAuth;
use App\Enums\ConnectionKind;
use App\Models\Connection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Connection>
 */
class ConnectionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => $name = ucfirst(fake()->unique()->word()) . ' ' . fake()->unique()->numerify('###'),
            'slug' => Str::slug($name),
            'description' => 'Reads numbers from a dashboard.',
            'kind' => ConnectionKind::Mcp,
            'url' => 'https://mcp.example.com/' . Str::slug($name),
            'auth' => ConnectionAuth::Token,
            'account_mode' => ConnectionAccountMode::Shared,
            'access' => ConnectionAccess::Everyone,
            'is_sensitive' => false,
            'allowed_tools' => null,
            'tools' => [['name' => 'read_report', 'description' => 'Reads a report.', 'inputSchema' => ['type' => 'object', 'properties' => ['report' => ['type' => 'string']]]]],
            'tools_checked_at' => now(),
            'is_active' => true,
        ];
    }

    public function sensitive(): static
    {
        return $this->state(fn (): array => ['is_sensitive' => true]);
    }

    public function personal(): static
    {
        return $this->state(fn (): array => ['account_mode' => ConnectionAccountMode::Personal]);
    }

    public function linear(): static
    {
        return $this->state(fn (): array => ['kind' => ConnectionKind::Linear, 'auth' => ConnectionAuth::Oauth, 'url' => 'https://linear.example.com/mcp']);
    }
}
