<?php

namespace App\Services\Reviews;

use App\Enums\AskMessageState;
use App\Jobs\Ask\AdvanceAskJob;
use App\Models\AskMessage;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ReviewQuestions
{
    /** Keeps the question and queues it for Claude. `insteadOf` is a failed question that this one asks again. */
    public function ask(User $person, Repository $repository, int $number, string $place, ?string $quote, string $question, string $sendKey, ?int $insteadOf = null): AskMessage
    {
        $message = DB::transaction(function () use ($person, $repository, $number, $place, $quote, $question, $sendKey, $insteadOf): AskMessage {
            // Of two tries with the same key, the second one gets the question of the first.
            $message = AskMessage::query()->createOrFirst(['user_id' => $person->id, 'send_key' => $sendKey], [
                'state' => AskMessageState::Waiting,
                'question' => $question,
                'review_repository_id' => $repository->id,
                'review_number' => $number,
                'review_place' => $place,
                'review_quote' => $quote,
                'asked_at_ms' => AskMessage::nowInMilliseconds(),
            ]);

            if ($insteadOf !== null) {
                $person->reviewQuestions()->where('state', AskMessageState::Failed)->whereKeyNot($message->id)->find($insteadOf)?->delete();
            }

            return $message;
        });

        AdvanceAskJob::dispatch($person->id);

        return $message;
    }
}
