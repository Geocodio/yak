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
            'answerHtml' => $message->answer === null || $message->state->isOpen() ? null : self::html($message->answer),
            'askedAt' => $message->created_at->toIso8601String(),
        ];
    }

    /**
     * Text of an outsider can steer an answer, so it loads nothing and links only to places of the review: an image or a
     * link to another website could carry code out.
     */
    private static function html(string $answer): string
    {
        return (string) preg_replace(['~<img\b[^>]*>~i', '~<a (?!href="#)[^>]*>(.*?)</a>~is'], ['', '$1'], Markdown::toHtml($answer));
    }
}
