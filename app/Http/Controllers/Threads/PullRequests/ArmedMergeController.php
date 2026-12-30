<?php

namespace App\Http\Controllers\Threads\PullRequests;

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\ArmMergeRequest;
use App\Http\Resources\ArmedMergeData;
use App\Models\ArmedMerge;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\PullRequests\ArmedMerges;
use App\Services\Threads\PullRequests\MergeOrder;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * "Merge when ready" of the PR menu and the armed merge card: arm, cancel, and "Ask Yak to address it". None of
 * them calls GitHub; the check runs in a queued job as the person who armed the merge. The card of a pull request outside
 * the thread names the armed merge instead of a row of the thread.
 */
class ArmedMergeController extends Controller
{
    public function store(ArmMergeRequest $request, Thread $thread, int $row, MergeOrder $mergeOrder, ArmedMerges $armedMerges): JsonResponse
    {
        [$user, $pullRequest, $thread] = $this->start($request, $thread, $row, $mergeOrder);
        $method = $request->validated('method');
        $armed = $armedMerges->arm($thread, $pullRequest, $user, (string) $request->validated('head_sha'), is_string($method) ? $method : null, 'menu', $request->boolean('tells_only'), $request->keepsOpen());

        return response()->json(ArmedMergeData::for($armed), 201);
    }

    public function destroy(Request $request, Thread $thread, int $row, MergeOrder $mergeOrder, ArmedMerges $armedMerges): JsonResponse
    {
        [$user, $pullRequest] = $this->start($request, $thread, $row, $mergeOrder, needsToken: false);
        $armed = $armedMerges->openFor([$pullRequest->id])->get($pullRequest->id) ?? abort(404);
        $armedMerges->cancelAll($pullRequest, $user);

        return response()->json(ArmedMergeData::for($armed->refresh()));
    }

    public function destroyOutside(Request $request, Thread $thread, int $armedMerge, ArmedMerges $armedMerges): JsonResponse
    {
        $user = $this->driver($request, $thread);
        $armed = $this->outside($thread, $armedMerge);
        $armedMerges->cancel($armed, $user);

        return response()->json(ArmedMergeData::for($armed->refresh()));
    }

    /** "Merge anyway" on a pull request outside the thread. */
    public function rearmOutside(ArmMergeRequest $request, Thread $thread, int $armedMerge, ArmedMerges $armedMerges): JsonResponse
    {
        $user = $this->driver($request, $thread);
        $this->requireToken($user);
        $armed = $this->outside($thread, $armedMerge);
        $row = $armed->pullRequest() ?? abort(404);
        // The click is about this card, whoever asked for its merge.
        $armedMerges->move($armed, 'cancelled', 'replaced', by: $user, notify: false);

        return response()->json(ArmedMergeData::for($armedMerges->arm($thread, $row, $user, (string) $request->validated('head_sha'), $armed->method, 'thread', keepsOpen: $armed->keeps_open)), 201);
    }

    /**
     * Sends Yak a request, as the person who clicked, to address what stopped the merge, and arms the merge again for
     * the commit Yak pushes next.
     */
    public function address(Request $request, Thread $thread, int $row, MergeOrder $mergeOrder, ArmedMerges $armedMerges, ThreadMessageSender $sender): JsonResponse
    {
        [$user, $pullRequest, $thread] = $this->start($request, $thread, $row, $mergeOrder);
        $armed = $armedMerges->openFor([$pullRequest->id])->get($pullRequest->id) ?? abort(404);
        abort_if($armed->state === 'armed', 422, 'This merge is not paused or held.');

        try {
            $sender->send($thread, $user, new ThreadMessageInput(self::addressText($armed, $pullRequest), null, null, null, MessageDelivery::Steer, null, queueWithoutRepository: true));
        } catch (ThreadActionRefused $refusal) {
            return response()->json(['message' => $refusal->getMessage()], 422);
        }

        $rearmed = $armedMerges->arm($thread, $pullRequest->refresh(), $user, null, $armed->method, $armed->source, $armed->tells_only, $armed->keeps_open);

        return response()->json(ArmedMergeData::for($rearmed), 201);
    }

    /** What Yak is asked to do about the comment, review, commits, check or conflict that stopped the merge. */
    public static function addressText(ArmedMerge $armed, ThreadRepository $row): string
    {
        $pullRequest = '#' . $row->pull_request_number;
        $detail = $armed->detail ?? [];
        $author = (string) ($detail['author'] ?? 'someone');
        $quote = ($detail['excerpt'] ?? '') === '' ? '' : ': "' . $detail['excerpt'] . '"';
        $link = isset($detail['url']) && is_string($detail['url']) ? " ({$detail['url']})" : '';

        $ask = match ($armed->reason) {
            'comment' => "Address the comment {$author} left on {$pullRequest} after I asked to merge it{$quote}{$link}.",
            'review' => "Address the review {$author} left on {$pullRequest} after I asked to merge it{$quote}{$link}.",
            'commit' => "New commits came in on {$pullRequest} after I asked to merge it. Look at them and address anything that needs it.",
            'check_failed' => "Fix the failing checks on {$pullRequest}: " . implode(', ', (array) ($detail['checks'] ?? [])) . '.',
            'changes_requested' => "Address the changes requested on {$pullRequest}.",
            'conflicts' => "Resolve the conflicts of {$pullRequest} with its base branch.",
            'behind' => "Bring {$pullRequest} up to date with its base branch.",
            default => "Make {$pullRequest} ready to merge.",
        };

        if ($armed->tells_only) {
            return "{$ask} Do not merge it: I asked to be told when it is ready.";
        }

        return "{$ask} Yak merges the commit you push next as me once its checks pass. If nothing needs to change, say so and push nothing: the merge then goes ahead on the current commit.";
    }

    private function outside(Thread $thread, int $id): ArmedMerge
    {
        $armed = ArmedMerge::query()->open()->where('thread_id', $thread->id)->find($id) ?? abort(404);
        abort_unless($armed->isOutside(), 404);

        return $armed;
    }

    private function driver(Request $request, Thread $thread): User
    {
        // A hidden thread answers exactly like a missing one.
        abort_unless(Gate::allows('view', $thread), 404);
        Gate::authorize('drive', $thread);

        return $request->user() ?? abort(401);
    }

    private function requireToken(User $user): void
    {
        abort_if($user->github_access_token === null, 422, 'Connect your GitHub account first: Yak merges as you.');
    }

    /**
     * The thread in the answer is the one that works on the pull request, when that is a sub-thread in the main thread's own
     * repository: the merge is armed there, and Yak addresses there what stops it.
     *
     * @return array{0: User, 1: ThreadRepository, 2: Thread}
     */
    private function start(Request $request, Thread $thread, int $row, MergeOrder $mergeOrder, bool $needsToken = true): array
    {
        $user = $this->driver($request, $thread);
        $pullRequest = $mergeOrder->forMenu($thread)->first(fn (ThreadRepository $candidate): bool => $candidate->id === $row && $candidate->hasOpenPullRequest());
        abort_if($pullRequest === null, 404);

        if ($needsToken) {
            $this->requireToken($user);
        }

        return [$user, $pullRequest, $mergeOrder->isInSet($thread, $pullRequest) ? $thread : Thread::query()->withoutGlobalScopes()->findOrFail($pullRequest->thread_id)];
    }
}
