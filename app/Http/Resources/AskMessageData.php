<?php

namespace App\Http\Resources;

use App\Models\AskMessage;

/**
 * One question and its answer, for the person who asked.
 */
final class AskMessageData
{
    /**
     * @return array{id: int, state: string, question: string, answer: ?string, activity: ?string, failure: ?string, retryAt: ?string, pagePath: ?string, pageTitle: ?string, askedAt: string}
     */
    public static function from(AskMessage $message): array
    {
        return [
            'id' => $message->id,
            'state' => $message->state->value,
            'question' => $message->question,
            'answer' => $message->answer,
            'activity' => $message->activity,
            'failure' => $message->failure?->sentence(),
            'retryAt' => $message->retry_at?->toIso8601String(),
            'pagePath' => $message->page_path,
            'pageTitle' => $message->page_title,
            'askedAt' => $message->created_at->toIso8601String(),
        ];
    }
}
