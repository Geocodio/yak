<?php

namespace Database\Factories;

use App\Models\ReviewTuningSuggestion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewTuningSuggestion>
 */
class ReviewTuningSuggestionFactory extends Factory
{
    protected $model = ReviewTuningSuggestion::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'scope' => 'global',
            'kind' => 'deep_review',
            'title' => 'Raise the large change threshold',
            'why' => 'Four large changes got a deep review that found nothing (finding:1, finding:2).',
            'change' => ['values' => ['large_change_lines' => 1500]],
            'evidence' => ['finding:1', 'finding:2'],
            'state' => 'new',
        ];
    }

    public function applied(?int $userId = null, ?\DateTimeInterface $at = null): static
    {
        return $this->state(fn (): array => ['state' => 'applied', 'applied_by_user_id' => $userId, 'applied_at' => $at ?? now()]);
    }

    public function prompt(string $slug = 'tasks-review'): static
    {
        return $this->state(['kind' => 'prompt', 'title' => 'Stop flagging style nits', 'change' => ['prompt' => $slug, 'edits' => [['find' => 'Be thorough.', 'replace' => 'Be thorough, and skip style nits.']]]]);
    }

    public function pathExcludes(string $scope = 'acme/api'): static
    {
        return $this->state(['scope' => $scope, 'kind' => 'path_excludes', 'title' => 'Skip generated clients', 'change' => ['patterns' => ['clients/generated/**']]]);
    }
}
