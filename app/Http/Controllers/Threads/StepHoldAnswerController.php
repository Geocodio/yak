<?php

namespace App\Http\Controllers\Threads;

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\StepHoldAnswer;
use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\AnswerStepHoldRequest;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\ThreadAllowance;
use App\Models\ThreadTurnMessage;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A person's answer to a held step. The answer closes every open hold of the thread, which must be the ones the person
 * was shown, and goes to Claude as the person's own message. A reply that cannot be sent opens the holds again.
 */
class StepHoldAnswerController extends Controller
{
    public function __invoke(AnswerStepHoldRequest $request, Thread $thread, StepHold $hold, StepHolds $holds, ThreadMessageSender $sender): Response|JsonResponse
    {
        $user = $request->user() ?? abort(401);
        $answer = $request->answer();
        $scope = $request->scope();
        $shownIds = $request->holdIds();
        $allowanceId = null;

        $closedIds = DB::transaction(function () use ($thread, $hold, $holds, $user, $answer, $scope, $shownIds, &$allowanceId): array {
            $locked = StepHold::query()->where('thread_id', $thread->id)->lockForUpdate()->get();
            $target = $locked->firstWhere('id', $hold->id) ?? abort(404);

            if ($target->answer !== null) {
                // A retry of the same person's answer whose reply never went out sends it again.
                abort_unless($target->answer === $answer && $target->answered_by_user_id === $user->id && $target->reply_sent_at === null, 409, 'This step was already answered.');

                $retryIds = $locked->filter(fn (StepHold $row): bool => $row->answer === $answer && $row->answered_by_user_id === $user->id && $row->reply_sent_at === null)->pluck('id')->all();
                StepHold::query()->whereIn('id', $retryIds)->update(['reply_sent_at' => now()]);

                return $retryIds;
            }

            $open = $locked->whereNull('answer');
            $openIds = $open->pluck('id')->all();

            // One answer closes every open step, so it may only answer the steps the person was shown.
            abort_unless($open->pluck('public_id')->sort()->values()->all() === collect($shownIds)->sort()->values()->all(), 409, 'The held steps changed.');

            // A step a person may allow only once is never allowed for the rest of the thread with the others.
            abort_if($answer === StepHoldAnswer::AllowSimilar && $open->contains(fn (StepHold $row): bool => ! $row->kind->allowsSimilar()), 422, 'Similar steps cannot be allowed here.');

            if ($answer === StepHoldAnswer::AllowSimilar) {
                $allowanceId = ThreadAllowance::query()->create(['thread_id' => $thread->id, 'scope' => $scope, 'user_id' => $user->id, 'step_hold_id' => $target->id, 'thread_session_id' => $thread->activeSession()?->id])->id;
            }

            $holds->closeAll($thread, $answer, $user, null);
            // The reply is claimed here, under the lock, so two retries never both send it.
            StepHold::query()->whereIn('id', $openIds)->update(['reply_sent_at' => now()]);

            return $openIds;
        });

        try {
            $result = $sender->send($thread, $user, new ThreadMessageInput(
                match ($answer) {
                    StepHoldAnswer::AllowOnce => 'Go on',
                    StepHoldAnswer::AllowSimilar => 'For the rest of this thread you may ' . ThreadAllowance::phrase((string) $scope) . '.',
                    default => "Don't do that.",
                },
                null,
                'held_step',
                null,
                MessageDelivery::Steer,
                null,
                isHoldAnswer: true,
            ));
        } catch (Throwable $failure) {
            // Claude never heard the answer: the steps open again and the allowance it gave goes away, so Retry answers anew.
            $holds->reopenUnsent($thread, array_values(array_map(intval(...), $closedIds)));

            if ($allowanceId !== null) {
                ThreadAllowance::query()->whereKey($allowanceId)->delete();
            }

            if ($failure instanceof ThreadActionRefused) {
                return response()->json(['message' => $failure->getMessage()], 503);
            }

            throw $failure;
        }

        StepHold::query()->whereIn('id', $closedIds)->update([
            'reply_message_id' => $result->uuid === null ? null : ThreadTurnMessage::query()->where('uuid', $result->uuid)->value('id'),
        ]);

        return response()->noContent();
    }
}
