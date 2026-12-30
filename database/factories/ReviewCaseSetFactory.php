<?php

namespace Database\Factories;

use App\Models\Repository;
use App\Models\ReviewCaseSet;
use App\Services\Reviews\App\ReviewCasePlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewCaseSet>
 */
class ReviewCaseSetFactory extends Factory
{
    protected $model = ReviewCaseSet::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'repository_id' => Repository::factory(),
            'pr_number' => 7,
            'head_sha' => str_repeat('a', 40),
            'base_sha' => str_repeat('b', 40),
            'status' => 'picking',
        ];
    }

    /**
     * A set that is ready, with these cases in the way Claude writes them.
     *
     * @param  list<array<string, mixed>>  $cases
     * @param  list<string>  $notes
     */
    public function ready(array $cases = [], array $notes = []): static
    {
        $cases = $cases === [] ? [['name' => 'A long order', 'kind' => 'page', 'page' => '/orders/{{id}}', 'reason' => 'The issue names an order with 200 lines.', 'setup' => 'php seed.php', 'expect' => ['Total']]] : $cases;

        return $this->state(fn (): array => ['status' => 'ready', 'plan' => ReviewCasePlan::parse((string) json_encode(['save' => 'cp db saved', 'restore' => 'cp saved db', 'notes' => $notes, 'cases' => $cases]))]);
    }
}
