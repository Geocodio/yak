<?php

namespace Database\Factories;

use App\Enums\FeedbackIntent;
use App\Models\PrTeammateReviewThread;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PrTeammateReviewThread>
 */
class PrTeammateReviewThreadFactory extends Factory
{
    protected $model = PrTeammateReviewThread::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $commentId = fake()->unique()->numberBetween(1_000, 999_999_999);
        $author = fake()->userName();
        $body = fake()->sentence();

        return [
            'repo' => 'acme/widgets',
            'pr_number' => 42,
            'pr_url' => 'https://github.com/acme/widgets/pull/42',
            'github_thread_id' => 'PRRT_' . fake()->unique()->lexify('????????'),
            'github_comment_id' => $commentId,
            'github_review_id' => fake()->numberBetween(1_000, 999_999_999),
            'author_login' => $author,
            'review_state' => 'commented',
            'body' => $body,
            'intent' => FeedbackIntent::Request,
            'file_path' => 'app/Services/Example.php',
            'line_number' => fake()->numberBetween(1, 500),
            'diff_hunk' => "@@ -1,2 +1,3 @@\n ctx\n+added",
            'url' => "https://github.com/acme/widgets/pull/42#discussion_r{$commentId}",
            'is_resolved' => false,
            'is_outdated' => false,
            'comments' => [['id' => $commentId, 'author' => $author, 'body' => $body, 'url' => null, 'createdAt' => now()->toIso8601String()]],
            'commented_at' => now(),
            'last_commented_at' => now(),
        ];
    }

    public function resolved(): static
    {
        return $this->state(['is_resolved' => true]);
    }
}
