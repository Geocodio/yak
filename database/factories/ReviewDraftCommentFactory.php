<?php

namespace Database\Factories;

use App\Models\ReviewDraft;
use App\Models\ReviewDraftComment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewDraftComment>
 */
class ReviewDraftCommentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['review_draft_id' => ReviewDraft::factory(), 'uuid' => fake()->uuid(), 'place' => 'pr:1', 'body' => fake()->sentence(), 'state' => ReviewDraftComment::KEPT];
    }
}
