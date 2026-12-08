<?php

namespace App\Http\Controllers\Api\App\Tasks;

use App\Channels\Slack\CoOwnerMessenger;
use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\App\TagAppCoOwnerRequest;
use App\Http\Resources\EarlyWarningData;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\CoOwnerTagging;
use App\Services\CoOwner\CoOwnerTaggingException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The requester's answer to the early warning from the phone: tag a co-owner or decline to, and the people who can be tagged.
 * Every GitHub call is time bounded and a lock wait ends after five seconds.
 */
class EarlyWarningController extends Controller
{
    public function __construct(private CoOwnerTagging $tagging, private CoOwnerMessenger $messenger) {}

    public function candidates(Request $request, YakTask $task): JsonResponse
    {
        return response()->json(EarlyWarningData::candidatesWithin($task->rootTask(), $request->user()));
    }

    public function tag(TagAppCoOwnerRequest $request, YakTask $task): JsonResponse
    {
        $coOwnerId = $request->integer('user_id');

        return $this->answer($request, $task, 'tagged', $coOwnerId, function (User $actor) use ($task, $coOwnerId): void {
            if (! EarlyWarningData::isRequester($task->rootTask(), $actor)) {
                throw CoOwnerTaggingException::notRequester();
            }

            $coOwner = User::query()->find($coOwnerId) ?? throw ValidationException::withMessages(['user_id' => 'The selected user id is invalid.']);

            $this->tagging->tag($task->rootTask(), $coOwner, $actor, isTimeBounded: true, guard: $this->requireUndecided(...));
        });
    }

    public function decline(Request $request, YakTask $task): JsonResponse
    {
        return $this->answer($request, $task, 'declined', null, fn (User $actor) => $this->tagging->decline($task->rootTask(), $actor, isTimeBounded: true, guard: $this->requireUndecided(...)));
    }

    /**
     * A repeat of the answer already given answers the same status and does nothing. The requester check comes first, so nobody else learns the state.
     *
     * @param  Closure(User): void  $answer
     */
    private function answer(Request $request, YakTask $task, string $status, ?int $coOwnerId, Closure $answer): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $root = $task->rootTask();

        if (EarlyWarningData::isRequester($root, $actor)) {
            if ($this->isAnswered($root, $status, $coOwnerId)) {
                return response()->json(['status' => $status]);
            }

            $this->requireUndecided($root->fresh() ?? $root);
        }

        try {
            $answer($actor);
        } catch (ThreadActionRefused $refused) {
            // Losing the race to an identical answer is a success for this caller.
            if ($refused->errorCode !== CoOwnerTaggingException::ALREADY_DECIDED || ! $this->isAnswered($root, $status, $coOwnerId)) {
                throw $refused;
            }

            return response()->json(['status' => $status]);
        } catch (CoOwnerTaggingException $exception) {
            if ($exception->reason === CoOwnerTaggingException::ALREADY_DECIDED && $this->isAnswered($root, $status, $coOwnerId)) {
                return response()->json(['status' => $status]);
            }

            throw new ThreadActionRefused($exception->reason, $exception->getMessage(), [], match ($exception->reason) {
                CoOwnerTaggingException::NOT_REQUESTER => 403,
                CoOwnerTaggingException::ACCESS_CHECK_FAILED => 503,
                default => 409,
            });
        }

        $fresh = $root->fresh() ?? $root;
        defer(fn () => $this->messenger->updateEarlyWarning($fresh));

        return response()->json(['status' => $status]);
    }

    /** Refuses a task with no early warning (404) and one already answered (409). Also runs under the row lock, so two answers at once cannot both succeed. */
    private function requireUndecided(YakTask $root): void
    {
        $warning = $root->early_warning;

        if ($warning === null) {
            throw new ThreadActionRefused('not_found', 'Not found.', [], 404);
        }

        if (in_array($warning['state'] ?? 'shown', ['tagged', 'declined'], true)) {
            throw new ThreadActionRefused(CoOwnerTaggingException::ALREADY_DECIDED, CoOwnerTaggingException::alreadyDecided()->getMessage(), [], 409);
        }
    }

    private function isAnswered(YakTask $root, string $status, ?int $coOwnerId): bool
    {
        $fresh = $root->fresh();

        return ($fresh?->early_warning['state'] ?? null) === $status
            && ($coOwnerId === null || $fresh?->tagged_co_owner_user_id === $coOwnerId);
    }
}
