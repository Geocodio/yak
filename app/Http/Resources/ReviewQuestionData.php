<?php

namespace App\Http\Resources;

use App\Models\AskMessage;
use App\Support\Markdown;

/**
 * One question about a place in a review, for the person who asked. Mirrored by resources/js/reviews/questions/types.ts.
 *
 * @phpstan-type Question array{id: int, state: string, activity: ?string, failure: ?string, isAccountProblem: bool, retryAt: ?string, place: string, quote: ?string, question: string, answer: ?string, answerHtml: ?string, askedAt: string}
 */
final class ReviewQuestionData
{
    /**
     * @return Question
     */
    public static function from(AskMessage $message): array
    {
        return [
            ...AskMessageData::progress($message),
            'place' => (string) $message->review_place,
            'quote' => $message->review_quote,
            'question' => $message->question,
            'answer' => $message->answer,
            'answerHtml' => $message->answer === null || $message->state->isOpen() ? null : Markdown::toHtml($message->answer),
            'askedAt' => $message->created_at->toIso8601String(),
        ];
    }
}
