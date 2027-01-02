<?php

namespace App\Services\Stacks;

use App\DataTransferObjects\TaskStop;
use App\DataTransferObjects\TurnSpeaker;
use App\Enums\StackThreadMessageKind;
use App\Enums\StopKind;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Mail\ThreadNoticeMail;
use App\Models\PendingSteeringMessage;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Push\PushEvent;
use App\Services\Push\PushRecipients;
use App\Services\Push\ThreadPush;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use App\Services\Threads\TurnResult;
use App\Services\Threads\WaitingPlace;
use App\Services\Threads\WipPreserver;
use App\Services\Walkthroughs\WalkthroughTurn;
use App\Support\ReplyTrailers;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Turns the end of a child's turn into a message for its parent: the result
 * is queued for batching, a failure is delivered at once. The child's branch
 * is pushed before an implement or mockup result is queued; the agent never pushes.
 * The sandbox goes later, in the finisher job (removeSandboxAfterTurn).
 */
class ChildOutcomeRecorder
{
    private const SUMMARY_LIMIT = 4000;

    public function __construct(
        private readonly ThreadSandbox $sandbox,
        private readonly SandboxManager $sandboxes,
        private readonly WipPreserver $wip,
        private readonly StackResultBatcher $batcher,
        private readonly StackNotifier $notifier,
        private readonly WalkthroughTurn $walkthrough,
    ) {}

    public function recordFinished(Thread $child, TaskRun $run): void
    {
        if ($this->isIgnored($child, $run) || $this->walkthrough->isRecording($run) || ReviewLoop::isFixTurn($run)) {
            return;
        }

        $summary = $this->summaryOf($run);
        $child->forceFill(['result_summary' => $summary])->save();
        $text = $summary;
        $isHeld = false;

        if (in_array($child->kind, [ThreadKind::Implement, ThreadKind::Mockup], true)) {
            $artifacts = $child->kind === ThreadKind::Mockup ? $this->artifactNames($child) : [];

            if (! $this->pushWork($child)) {
                $this->queueFailure($child, "Sub-thread {$child->name} finished, but its work could not be pushed to {$child->branch}. Its sandbox is kept. Summary: {$summary}", $run);

                return;
            }

            $isHeld = ThreadPublishGuard::hasHeldWork($child);

            if ($artifacts !== []) {
                $text .= "\n\nArtifacts: " . implode(', ', $artifacts);
            }
        }

        if ($isHeld) {
            $text .= "\n\nIts commits stay in its sandbox until the owner of this private thread publishes them, so there is no branch on GitHub to merge or review yet.";
        } elseif ($this->opensOwnPullRequest($child)) {
            $text .= "\n\n" . $this->pullRequestLine($child);
        }

        $this->queue($child, StackThreadMessageKind::Result, $text, now(), $isHeld || $this->opensOwnPullRequest($child) ? null : $child->branch, $run);

        $parent = Thread::query()->withoutGlobalScopes()->find($child->parent_thread_id);

        if ($parent !== null) {
            $this->tryDeliver(fn () => $this->batcher->deliverFor($parent));
        }
    }

    /**
     * The owner published a held sub-thread. Its parent takes the branch in now; one with a pull request of its own needs nothing.
     */
    public function recordPublished(Thread $child): void
    {
        if ($this->isIgnored($child, null) || $this->opensOwnPullRequest($child) || blank($child->branch)) {
            return;
        }

        $this->queue($child, StackThreadMessageKind::Result, "The owner published the work of sub-thread {$child->name}. Its branch is on GitHub now.", now(), $child->branch);
        $this->tryDeliver(fn () => $this->batcher->deliverFor(Thread::query()->withoutGlobalScopes()->findOrFail($child->parent_thread_id)));
    }

    /**
     * The finisher job calls this as its last step, after the branch is pushed and the pull request is on its way, so
     * the sandbox never goes before the work that still needs it.
     */
    public function removeSandboxAfterTurn(Thread $child, TaskRun $run, ?YakTask $task): void
    {
        $isWorkChild = in_array($child->kind, [ThreadKind::Implement, ThreadKind::Mockup], true);

        if (! $isWorkChild || $this->isIgnored($child, $run) || ($task !== null && PendingSteeringMessage::hasQueuedRequestFor($child, $task))) {
            return;
        }

        $this->removeSandbox($child);
    }

    /**
     * Destroying keeps the work: it is pushed first, and a sandbox with a turn running or waiting is left alone. One with
     * commits that wait for the owner of a private thread only stops, and gives its place away as well.
     */
    public function removeSandbox(Thread $child): void
    {
        // Commits that GitHub refused are the only copy of the work: only a person may drop that sandbox.
        if ($child->unpushed_commits_error !== null && ! ThreadPublishGuard::hasHeldWork($child)) {
            $this->queueFailure($child, "Sub-thread {$child->name} finished, but its commits are not on GitHub yet. Its sandbox is kept and Yak tries the push again. Only a person can drop it.");

            return;
        }

        $this->sandbox->destroy($child);

        if (in_array($child->refresh()->sandbox_state, [ThreadSandboxState::Destroyed, ThreadSandboxState::Stopped], true)) {
            app(WaitingPlace::class)->handOut();
        }
    }

    public function recordFailed(Thread $child, TaskRun $run): void
    {
        // A recording is not the sub-thread's work: when it fails, the work is still done.
        if ($this->isIgnored($child, $run) || $this->walkthrough->isRecording($run) || ReviewLoop::isFixTurn($run)) {
            return;
        }

        $child->refresh();
        $usageLimit = $child->blocked_reason === ThreadBlockReason::UsageLimit;
        $what = match (true) {
            $usageLimit => 'hit its Claude usage limit',
            $run->turn_state === TurnState::StoppedByGuard => 'was stopped by the runaway guard',
            $run->turn_state === TurnState::Completed => 'stopped with an error: ' . Str::limit(rtrim($this->errorTextOf($child, $run), '. '), 300),
            filled($run->runner_failure['summary'] ?? null) => 'failed before finishing: ' . SecretRedactor::redact(rtrim($run->runner_failure['summary'], '. ')),
            default => 'failed before finishing; its runner stopped or crashed',
        };
        if (! $usageLimit && $this->startsAgain($child, $run)) {
            return;
        }

        $last = $child->result_summary ?? $child->current_step ?? 'nothing yet';
        $branch = $child->branch === null ? '' : " Its branch is {$child->branch}.";

        $this->queueFailure($child, "Sub-thread {$child->name} {$what}. Last progress: {$last}.{$branch} {$this->retryNote($child)}", $run);

        if ($usageLimit) {
            $this->notifier->notifyOwner($child->rootThread(), "sub-thread {$child->name} hit its usage limit", ThreadNoticeMail::usageLimit($child->rootThread(), $child));

            return;
        }

        $this->askRequester($child, $run);
    }

    /**
     * The work of a sub-thread stopped after its turn ended, for example because its checks stay red. Its parent hears
     * the reason and the person who asked is told, unless the sub-thread already reported a failure since its last turn.
     * A turn that failed itself is reported where it ends.
     */
    public function recordStopped(Thread $child, TaskStop $stop): void
    {
        $run = $child->runs()->latest('id')->first();

        if ($run === null || $run->endedInError() || $this->isIgnored($child, null) || StackListing::hasFailed($child)) {
            return;
        }

        $link = $child->primaryRepository->pull_request_url ?? (preg_match('/^## .+? \((https?:\/\/\S+)\)/m', $stop->detail, $check) === 1 ? $check[1] : null);
        $pullRequest = $link === null ? '' : " See {$link}.";

        $this->queueFailure($child, SecretRedactor::redact("Sub-thread {$child->name} stopped: {$stop->summary}{$pullRequest} A person decides what happens next."), $run);
        $this->askRequester($child, $run);
    }

    /**
     * A failure that another try can fix starts the sub-thread again by itself with the error text, at most
     * `yak.threads.failure_retries` times. Account problems, guard stops and stops by a person are never tried again
     * here: they need a person. Returns false when no turn started, so the failure is told.
     */
    private function startsAgain(Thread $child, TaskRun $run): bool
    {
        // A person was faster.
        if (ThreadTurns::activeTurn($child) !== null) {
            return true;
        }

        $needsPerson = [ThreadBlockReason::AccountInvalid, ThreadBlockReason::AccountExpired, ThreadBlockReason::UsageLimit, ThreadBlockReason::WaitingForAccount];

        // A turn at its size limit gets there again.
        if (! $run->endedInError() || in_array($child->blocked_reason, $needsPerson, true) || TurnResult::toAgentRunResult($run)->stop()->kind === StopKind::NeedsYou) {
            return false;
        }

        $claimed = Thread::query()->withoutGlobalScopes()->whereKey($child->id)->where('failure_retries', '<', (int) config('yak.threads.failure_retries'))->increment('failure_retries');

        if ($claimed === 0) {
            return false;
        }

        try {
            if (app(StackActions::class)->rerun($child, null, errorText: $this->errorTextOf($child, $run), speaker: TurnSpeaker::betweenThreads(ActiveRequester::ofSubThread($child, $run)))) {
                return true;
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        Thread::query()->withoutGlobalScopes()->whereKey($child->id)->where('failure_retries', '>', 0)->decrement('failure_retries');

        return false;
    }

    private function retryNote(Thread $child): string
    {
        $tries = (int) $child->fresh()?->failure_retries;

        return $tries === 0 ? 'A person decides what happens next.' : "Yak started it again {$tries} " . Str::plural('time', $tries) . ', so a person decides what happens next.';
    }

    private function errorTextOf(Thread $child, TaskRun $run): string
    {
        $failure = is_array($run->runner_failure) ? trim(($run->runner_failure['summary'] ?? '') . ' ' . ($run->runner_failure['detail'] ?? '')) : '';
        $last = is_array($run->runner_errors) && $run->runner_errors !== [] ? (string) end($run->runner_errors)['error'] : '';

        if ($run->turn_state === TurnState::Completed) {
            return SecretRedactor::redact(TurnResult::toAgentRunResult($run)->failureMessage());
        }

        return $failure !== '' ? $failure : ($last !== '' ? $last : 'The turn ended before the work was finished.');
    }

    /** After the tries are used up the person whose request failed hears about it once: who asked for the turn, else who asked for the sub-thread. */
    private function askRequester(Thread $child, TaskRun $run): void
    {
        rescue(function () use ($child, $run): void {
            $root = $child->rootThread();
            $asker = TurnRequester::of($run)->user;

            app(ThreadPush::class)->send(PushEvent::NeedsYou, $root, $asker === null ? app(PushRecipients::class)->forChildEscalation($child) : [$asker], "Sub-thread {$child->name} failed and needs you.", "child-failed-{$child->id}-{$run->id}");
        });
    }

    /** A child whose sandbox or first turn could not start shows as failed, with the reason, instead of queued. */
    public function recordStartFailed(Thread $child, string $reason): void
    {
        if ($this->isIgnored($child, null)) {
            return;
        }

        $this->queueFailure($child, "Sub-thread {$child->name} could not start: " . SecretRedactor::redact($reason));
    }

    /** The branch of such a child is never merged into the parent: people merge its pull request. A child in another repository always has its own. */
    private function opensOwnPullRequest(Thread $child): bool
    {
        if ($child->opens_pull_request) {
            return true;
        }

        $parent = Thread::query()->withoutGlobalScopes()->find($child->parent_thread_id);

        return $child->branch !== null && $parent !== null && $parent->repo !== $child->repo;
    }

    private function pullRequestLine(Thread $child): string
    {
        $url = $child->tasks()->whereNotNull('pr_url')->latest('id')->value('pr_url')
            ?? $child->primaryRepository?->pull_request_url;

        return $url === null
            ? "Its work is on branch {$child->branch} in {$child->repo}, which gets its own pull request there. Do not merge it into your branch."
            : "Its own pull request in {$child->repo}: {$url}. Do not merge it into your branch.";
    }

    private function isIgnored(Thread $child, ?TaskRun $run): bool
    {
        return ! $child->isChild()
            || $child->taken_over_at !== null
            || $run?->turn_state === TurnState::Interrupted
            || $child->rootThread()->stack_stopped_at !== null;
    }

    private function queueFailure(Thread $child, string $text, ?TaskRun $run = null): void
    {
        $message = $this->queue($child, StackThreadMessageKind::Failure, $text, null, $this->opensOwnPullRequest($child) ? null : $child->branch, $run);

        $this->tryDeliver(fn () => $this->batcher->deliverImmediate($message));
    }

    /** `$run` is the turn that the report is about; without one it is Yak's own word about the sub-thread. */
    private function queue(Thread $child, StackThreadMessageKind $kind, string $text, mixed $queuedAt, ?string $branch, ?TaskRun $run = null): StackThreadMessage
    {
        return StackThreadMessage::query()->create([
            'root_thread_id' => $child->rootThread()->id,
            'from_thread_id' => $child->id,
            'to_thread_id' => $child->parent_thread_id,
            'task_run_id' => $run?->id,
            'kind' => $kind,
            'text' => $text,
            'branch' => $branch,
            'queued_at' => $queuedAt,
        ]);
    }

    private function summaryOf(TaskRun $run): string
    {
        $text = ReplyTrailers::strip(is_array($run->last_result_event) ? (string) ($run->last_result_event['result'] ?? '') : '');
        $text = trim($text) === '' ? 'The sub-thread finished without a written summary.' : $text;

        return mb_substr(SecretRedactor::redact($text), 0, self::SUMMARY_LIMIT);
    }

    private function pushWork(Thread $child): bool
    {
        try {
            if (! $this->sandbox->ensureAwake($child)->ready) {
                return false;
            }

            $this->wip->preserveAll($child);

            return true;
        } catch (Throwable $exception) {
            Log::warning('Pushing a sub-thread branch failed', ['thread' => $child->id, 'error' => $exception->getMessage()]);

            return false;
        }
    }

    /**
     * @return list<string>
     */
    private function artifactNames(Thread $child): array
    {
        try {
            $listing = $this->sandboxes->exec($child, ['ls', '-1', IncusSandboxManager::workspacePath() . '/.yak-artifacts']);

            return $listing->successful() ? array_values(array_filter(array_map('trim', explode("\n", $listing->output())))) : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  callable(): mixed  $delivery
     */
    private function tryDeliver(callable $delivery): void
    {
        try {
            $delivery();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
