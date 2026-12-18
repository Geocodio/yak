<?php

namespace Database\Factories;

use App\Models\ReviewQuestionCard;
use App\Models\Thread;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewQuestionCard>
 */
class ReviewQuestionCardFactory extends Factory
{
    protected $model = ReviewQuestionCard::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => Thread::factory(),
            'version' => 1,
            'steps' => [[
                'id' => 's1', 'pr' => 42, 'header' => 'Format', 'question' => 'Which format should the export use?', 'why' => null, 'findingId' => null, 'itemKey' => null, 'multiSelect' => false,
                'options' => [['label' => 'CSV', 'description' => '', 'recommended' => true], ['label' => 'JSON', 'description' => '', 'recommended' => false]],
                'addedInVersion' => 1, 'removedReason' => null, 'answer' => null,
            ]],
            'state' => 'open',
        ];
    }
}
