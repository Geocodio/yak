<?php

namespace Database\Factories;

use App\Enums\FeedbackIntent;
use App\Models\PrTeammateComment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PrTeammateComment>
 */
class PrTeammateCommentFactory extends Factory
{
    protected $model = PrTeammateComment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $commentId = fake()->unique()->numberBetween(1_000, 999_999_999);

        return [
            'repo' => 'acme/widgets',
            'pr_number' => 42,
            'pr_url' => 'https://github.com/acme/widgets/pull/42',
            'github_comment_id' => $commentId,
            'author_login' => fake()->userName(),
            'body' => fake()->sentence(),
            'url' => "https://github.com/acme/widgets/pull/42#issuecomment-{$commentId}",
            'commented_at' => now(),
            'intent' => FeedbackIntent::Request,
        ];
    }
}
