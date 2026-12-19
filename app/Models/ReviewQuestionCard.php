<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ReviewQuestionCardFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The review question card of a thread, kept on the server so every person who drives the thread sees and answers the
 * same card. Steps can be added (they show as new) and removed (they keep a one-line reason); an answer stays when the
 * steps change. Each change raises the version. A person's pick and note that are not saved as the answer yet are kept
 * as their own draft.
 *
 * @phpstan-type ReviewQuestionFile array{artifactId: string, caption: string}
 * @phpstan-type ReviewQuestionOption array{label: string, example?: string, description: string, recommended: bool, preview?: ?string, attachments?: list<ReviewQuestionFile>}
 * @phpstan-type ReviewQuestionAnswer array{choices: list<string>, other: ?string, byUserId: int, byName: string, at: string}
 * @phpstan-type ReviewQuestionDraft array{choices: list<string>, other: ?string, at: string}
 * @phpstan-type ReviewQuestionStep array{id: string, pr: ?int, header: string, question: string, found?: ?string, why: ?string, recommendation?: ?string, findingId: ?int, itemKey: ?string, multiSelect: bool, options: list<ReviewQuestionOption>, addedInVersion: int, removedReason: ?string, answer: ?ReviewQuestionAnswer, attachments?: list<ReviewQuestionFile>, sentAt?: ?string, deliveredAt?: ?string}
 *
 * @property int $id
 * @property int $thread_id
 * @property int|null $task_run_id
 * @property int $version
 * @property list<ReviewQuestionStep> $steps
 * @property array<string, array<string, ReviewQuestionDraft>>|null $drafts each person's unsent pick and note, by user id and step id
 * @property string $state open, sent or closed
 * @property string|null $closed_reason
 * @property CarbonImmutable|null $sent_at
 * @property int|null $sent_by_user_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ReviewQuestionCard extends Model
{
    /** @use HasFactory<ReviewQuestionCardFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'steps' => 'array',
            'drafts' => 'array',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * The steps that still stand.
     *
     * @return list<ReviewQuestionStep>
     */
    public function currentSteps(): array
    {
        return array_values(array_filter($this->steps, fn (array $step): bool => $step['removedReason'] === null));
    }
}
