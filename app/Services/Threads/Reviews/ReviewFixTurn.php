<?php

namespace App\Services\Threads\Reviews;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\TurnMessageKind;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Threads\FinishFixTurnJob;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Prompts\ReviewAddressRules;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The turn Yak starts by itself to fix what a review found on one pull request: a normal turn with the address intent,
 * no driver, nobody speaking and Yak's own prompt, which carries the rules. A person's message never steers it; it waits
 * as its own request, and the fix turn gets one note to finish its item, push and end.
 *
 * @phpstan-import-type ReviewItem from ReviewAddressItems
 */
class ReviewFixTurn
{
    /** The source of the fix turn's prompt: Yak wrote it. */
    public const SOURCE = 'system';

    public function __construct(
        private readonly ThreadTurns $turns,
        private readonly ReviewAddressItems $items,
        private readonly ReviewQuestionCards $cards,
        private readonly ThreadSandbox $sandbox,
        private readonly SandboxManager $sandboxes,
    ) {}

    /**
     * Starts the turn and puts its items on the plan, or returns null when the thread could not start it (busy, a
     * person's start won, the thread is not Yak's to run): the caller gives the round back and the next trigger tries again.
     *
     * @param  list<ReviewItem>  $items
     * @param  string  $headSha  the head GitHub reports now; the commits after it are the turn's
     */
    public function start(ThreadRepository $row, array $items, string $headSha): ?TaskRun
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);
        $task = $thread?->headTask();

        if ($thread === null || $task === null) {
            return null;
        }

        $number = (int) $row->pull_request_number;
        $url = (string) $row->pull_request_url;
        $isClean = $this->isClean($thread, $row, $headSha);
        $latestBefore = (int) TaskRun::query()->where('thread_id', $thread->id)->max('id');
        $keys = array_column($items, 'key');
        $requests = ReviewAddressItem::query()->where('thread_id', $thread->id)->where('pr_url', $url)->whereNull('task_run_id')->whereNotNull('request')->where('status', 'queued')->orderBy('id')->get();
        $pressed = $requests->pluck('request', 'id');
        $requests = $requests->filter(fn (ReviewAddressItem $request): bool => $request->request !== 'fix' || ! in_array($request->item_key, $keys, true))->values();
        $answers = $this->cards->undelivered($thread, $number);
        $prompt = view('prompts.review-fix', [
            'number' => $number,
            'repo' => $row->repo,
            'items' => $items,
            'requests' => $requests,
            'earlierFixes' => ReviewAddressItem::fixesOf($url, array_values([...$keys, ...$requests->where('request', 'fix')->pluck('item_key')->all()])),
            'answers' => $answers['text'] ?? null,
            'rules' => ReviewAddressRules::text($thread),
        ])->render();

        try {
            $run = $this->turns->start(
                $task,
                $prompt,
                null,
                null,
                shownText: "Fix the review feedback on #{$number}",
                intent: ReviewAddressFlow::INTENT_ADDRESS,
                answeredQuestions: $answers['answeredQuestions'] ?? null,
                speaker: TurnSpeaker::nobody(),
            );

            ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->update(['source' => self::SOURCE]);
        } catch (ThreadBusy|ThreadActionRefused|ThreadNotOwnedByYak) {
            return null;
        } catch (Throwable $exception) {
            report($exception);
            $run = TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $latestBefore)->latest('id')->first();

            if ($run === null) {
                return null;
            }
        }

        // The answers count as delivered only now that the turn has started.
        if ($answers !== null) {
            rescue(fn () => $this->cards->markDelivered($thread, $answers['delivered']));
        }

        try {
            $row->forceFill(['review_fix_run_id' => $run->id, 'review_fix_base_sha' => $headSha, 'review_fix_is_clean' => $isClean])->save();
            // What people pressed joins the turn; the plan then holds the open items beside it.
            // Only what the prompt holds: a press made while the turn started waits for the next one.
            foreach ($pressed as $id => $request) {
                ReviewAddressItem::query()->whereKey($id)->whereNull('task_run_id')->where('request', $request)->update(['task_run_id' => $run->id]);
            }

            $this->items->syncPlan($thread, $run, $items, []);
        } catch (Throwable $exception) {
            report($exception);
        }

        return $run;
    }

    /**
     * Whether the sandbox holds exactly the commit GitHub has, with nothing uncommitted. Work an earlier turn left
     * behind would go out with the fixes, and an approval by Yak must never cover it. False when it cannot be read.
     */
    private function isClean(Thread $thread, ThreadRepository $row, string $headSha): bool
    {
        try {
            if (! $this->sandbox->ensureAwake($thread)->ready) {
                return false;
            }

            $result = $this->sandboxes->exec($thread->refresh(), ['bash', '-c', 'cd ' . escapeshellarg((string) $row->sandbox_path) . ' && git rev-parse HEAD && git -c core.fsmonitor=false status --porcelain --untracked-files=all --ignore-submodules=none'], timeout: 60);

            return $result->successful() && trim($result->output()) === $headSha;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * A turn of the thread ended and it was a fix turn: the server finishes the round itself.
     */
    public function afterTurn(TaskRun $run): void
    {
        FinishFixTurnJob::dispatch($run->id);
    }

    /**
     * Whether the turn was asked to end early for a person's message, so items it left open are no failure.
     */
    public static function wasAskedToFinish(TaskRun $run): bool
    {
        return Cache::has(self::noteKey($run));
    }

    private static function noteKey(TaskRun $run): string
    {
        return "review-fix-note:{$run->id}";
    }

    /**
     * A person wrote while the fix turn runs: the turn gets one note to finish the item it is on, push and end. The
     * person's message is its own turn after it.
     */
    public function askToFinish(Thread $thread, TaskRun $run): void
    {
        if (! Cache::add(self::noteKey($run), true, 6 * 3600)) {
            return;
        }

        try {
            $this->turns->steer($thread, 'A person wrote to this thread. Finish the item you are on, commit, push, call request_follow_up_review and end your turn. Do not start another item. Their message runs next.', null, null);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
