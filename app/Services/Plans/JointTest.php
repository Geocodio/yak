<?php

namespace App\Services\Plans;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\JointTestState;
use App\Enums\PublicTextCheckKind;
use App\Exceptions\ThreadActionRefused;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Services\Push\PushEvent;
use App\Services\Push\PushRecipients;
use App\Services\Push\ThreadPush;
use App\Services\Stacks\FinishedWithoutPullRequest;
use App\Services\Stacks\PublicTextChecks;
use App\Services\Stacks\StackActions;
use App\Services\Teleport\ThreadOwnership;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadTurns;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The test of all parts together: one turn on the main thread after every pull request of the plan is open. A failed
 * test sends the parts it names back to their sub-threads, inside the limit of tries. A test turn that ends without a
 * report runs again inside the same limit. After that the person is asked, so no state waits for something that no
 * event brings.
 */
class JointTest
{
    private const int LOCK_SECONDS = 60;

    /** A part that was sent back, worked and pushed nothing in this time will not push. */
    private const int NO_PUSH_AFTER_MINUTES = 2;

    public function __construct(
        private readonly ThreadTurns $turns,
        private readonly QueuedMessageRunner $queue,
        private readonly StackActions $stack,
        private readonly ActiveRequester $requesters,
        private readonly PublicTextChecks $checks,
    ) {}

    /**
     * Moves the test on: a test turn that ended without a report counts as a failed try, and the test starts when it
     * is due and the main thread is free with no request of a person waiting. Calling it again changes nothing.
     */
    public function checkStart(ThreadPlan $plan): void
    {
        $lock = Cache::lock("joint-test:{$plan->id}", self::LOCK_SECONDS);

        if (! $lock->get()) {
            return;
        }

        try {
            $plan = $plan->fresh() ?? $plan;

            if (! $plan->needs_joint_test || ! $plan->isStarted() || ThreadTurns::activeTurn($plan->thread) !== null || ThreadAgent::hasRunning($plan->thread_id)) {
                return;
            }

            $unchanged = $this->partsThatPushNothing($plan);

            if ($plan->joint_test_state === JointTestState::Running) {
                $this->endWithoutReport($plan);
            } elseif ($plan->joint_test_state === JointTestState::Waiting && $unchanged->isNotEmpty()) {
                $this->askPerson($plan, 'The test of all parts cannot run again: ' . $unchanged->pluck('name')->implode(', ') . ' pushed nothing new.');
            }

            if ($this->isDue($plan) && $this->mainThreadIsFree($plan->thread)) {
                $this->start($plan);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Records the result of the test and answers Claude in one sentence.
     *
     * @param  list<string>|null  $mustChange  the keys of the parts that go back to work; null reads them from the summary
     */
    public function report(Thread $thread, bool $passed, string $summary, ?array $mustChange = null): string
    {
        $plan = ThreadPlan::query()->where('thread_id', $thread->id)->first();

        if ($plan === null || ! $plan->needs_joint_test) {
            return 'This thread has no joint test to report.';
        }

        if (! $this->isTestTurn($plan, ThreadTurns::activeTurn($thread))) {
            return 'Not recorded: only the turn in which Yak asks for the test of all parts reports its result. Yak starts that turn by itself.';
        }

        if (in_array($plan->joint_test_state, [JointTestState::Passed, JointTestState::Waiting], true)) {
            return 'This test has its result already.';
        }

        $summary = Str::limit(trim($summary), 1000, '');

        if ($passed && $plan->joint_test_state === null && ! $this->everyPartHasPullRequest($plan)) {
            return 'Recorded for the parts that were ready. The plan has new parts since, so the test of all parts runs again when they have their pull requests.';
        }

        if ($passed) {
            $plan->forceFill(['joint_test_state' => JointTestState::Passed, 'joint_test_summary' => $summary, 'joint_test_tries' => 0])->save();
            ThreadPageRevision::bump($thread->id);

            return 'Recorded: the parts work together.';
        }

        $sentBack = [];
        $needPerson = [];

        $parts = $mustChange === null ? $this->namedParts($plan, $summary) : $plan->currentParts()->whereIn('key', $mustChange)->values();

        foreach ($parts as $part) {
            $child = $part->childThread;

            if ($child === null) {
                continue;
            }

            if (! $this->claimSendBack($part, $child)) {
                $needPerson[] = $part->name;

                continue;
            }

            try {
                // The words of this turn and the brief of the part both reach the next turn, so it has a person only when both have the same.
                $tester = $this->requesters->for($thread);
                $speaker = TurnSpeaker::betweenThreads($tester?->id === ActiveRequester::ofSubThread($child)?->id ? $tester : null);
                $text = "The test of all parts together failed:\n{$summary}";

                if ($this->checks->isNeeded($thread, $child)) {
                    $this->checks->ask($thread, $child, PublicTextCheckKind::Rerun, mb_substr($text, 0, PublicTextChecks::MAX_LENGTH));
                    $isSentBack = true;
                } else {
                    $isSentBack = $this->stack->rerun($child, null, errorText: $text, speaker: $speaker);
                }
            } catch (ThreadActionRefused) {
                $isSentBack = false;
            }

            if ($isSentBack) {
                $sentBack[] = $part->name;
            } else {
                $part->newQuery()->whereKey($part->id)->update(['send_backs' => DB::raw('send_backs - 1'), 'sent_back_at' => null]);
                $needPerson[] = $part->name;
            }
        }

        if ($sentBack === []) {
            // Whoever makes these parts push again, the test is due then.
            $parts->whereIn('name', $needPerson)->each(fn (ThreadPlanPart $part) => $part->mustPushAgain());
        }

        $plan->forceFill(['joint_test_state' => $sentBack === [] ? JointTestState::Failed : JointTestState::Waiting, 'joint_test_summary' => $summary, 'joint_test_tries' => 0])->save();
        ThreadPageRevision::bump($thread->id);

        return match (true) {
            $sentBack !== [] => 'Recorded. Sent back to ' . implode(', ', $sentBack) . '. The test runs again when their pull requests are open.' . ($needPerson === [] ? '' : ' ' . implode(', ', $needPerson) . ' cannot be sent back: ask the person what to do.'),
            $needPerson !== [] => implode(', ', $needPerson) . ' cannot be sent back (tried twice already, at work, or closed). Tell the person what failed and ask what to do.',
            default => 'Recorded as failed, and no part goes back to work. Tell the person what failed, or report again with the keys of the parts that must change in must_change.',
        };
    }

    /**
     * Counts one send-back on the part in a single update that holds the limit, so two reports at once cannot pass it.
     */
    private function claimSendBack(ThreadPlanPart $part, Thread $child): bool
    {
        return $part->newQuery()->whereKey($part->id)->where('send_backs', '<', (int) config('yak.threads.failure_retries'))->update([
            'send_backs' => DB::raw('send_backs + 1'),
            'sent_back_at' => now(),
            'sent_back_sha' => $child->primaryRepository()->value('last_pushed_sha'),
        ]) === 1;
    }

    /**
     * Whether the test should run as soon as the main thread is free: every part has a pull request or is finished
     * without one, one pull request is still open, no part works, and each part that had to change has pushed something
     * new since.
     */
    private function isDue(ThreadPlan $plan): bool
    {
        $parts = $this->partsToTest($plan);
        $mustChange = $parts->whereNotNull('sent_back_at');

        if ($parts->isEmpty()
            || $parts->contains(fn (ThreadPlanPart $part): bool => $part->childThread === null || ThreadTurns::activeTurn($part->childThread) !== null)
            || $plan->joint_test_state === JointTestState::Passed
            || ($plan->joint_test_state === JointTestState::Failed && $mustChange->isEmpty())) {
            return false;
        }

        $rows = ThreadRepository::query()->whereIn('thread_id', $parts->pluck('child_thread_id'))->where('role', '!=', 'context')->whereNotNull('pull_request_url')->get();

        if ($rows->pluck('thread_id')->unique()->count() !== $parts->count() || ! $rows->contains(fn (ThreadRepository $row): bool => in_array($row->pull_request_state, [null, 'open'], true))) {
            return false;
        }

        return ! $mustChange->contains(fn (ThreadPlanPart $part): bool => $part->hasNotPushedSinceSentBack());
    }

    private function everyPartHasPullRequest(ThreadPlan $plan): bool
    {
        return $this->partsToTest($plan)->every(fn (ThreadPlanPart $part): bool => $part->childThread?->primaryRepository?->pull_request_url !== null);
    }

    /**
     * @return Collection<int, ThreadPlanPart>
     */
    private function partsToTest(ThreadPlan $plan): Collection
    {
        return $plan->currentParts()->reject(fn (ThreadPlanPart $part): bool => $part->childThread !== null && FinishedWithoutPullRequest::reason($part->childThread) !== null)->values();
    }

    /**
     * The parts that had to change, whose last turn ended a while ago and that have nothing new to push.
     *
     * @return Collection<int, ThreadPlanPart>
     */
    private function partsThatPushNothing(ThreadPlan $plan): Collection
    {
        return $this->partsToTest($plan)->whereNotNull('sent_back_at')->filter(function (ThreadPlanPart $part): bool {
            $lastRun = $part->childThread?->runs()->latest('id')->first();

            // A turn that has not ended has no end time.
            return $part->hasNotPushedSinceSentBack() && $part->childThread?->unpushed_commits_error === null && $lastRun?->finished_at?->lte(now()->subMinutes(self::NO_PUSH_AFTER_MINUTES)) === true;
        });
    }

    private function mainThreadIsFree(Thread $thread): bool
    {
        return $thread->queue_paused_reason === null
            && $this->queue->isFree($thread)
            && app(ThreadOwnership::class)->yakMayRunTurns($thread)
            && ! PendingSteeringMessage::queuedRequestsFor($thread)->reorder()->exists();
    }

    /**
     * The turn that tested ended and nobody reported a result: it runs again, or the person is asked after the last try.
     */
    private function endWithoutReport(ThreadPlan $plan): void
    {
        if ($plan->joint_test_tries >= (int) config('yak.threads.failure_retries')) {
            $this->askPerson($plan, 'The test of all parts ended twice without a result.');

            return;
        }

        $plan->forceFill(['joint_test_state' => JointTestState::Waiting])->save();
        ThreadPageRevision::bump($plan->thread_id);
    }

    private function askPerson(ThreadPlan $plan, string $sentence): void
    {
        $plan->forceFill(['joint_test_state' => JointTestState::Failed, 'joint_test_summary' => $sentence, 'joint_test_tries' => 0])->save();
        ThreadPageRevision::bump($plan->thread_id);

        $person = $plan->worksFor();
        rescue(fn () => app(ThreadPush::class)->send(PushEvent::NeedsYou, $plan->thread, $person === null ? app(PushRecipients::class)->forStack($plan->thread) : [$person], $sentence, "joint-test-{$plan->id}-" . now()->getTimestamp()));
    }

    /**
     * @return Collection<int, ThreadPlanPart>
     */
    private function namedParts(ThreadPlan $plan, string $summary): Collection
    {
        return $plan->currentParts()
            ->filter(fn (ThreadPlanPart $part): bool => preg_match('/(?<![\w-])(' . preg_quote($part->key, '/') . '|' . preg_quote($part->name, '/') . ')(?![\w-])/iu', $summary) === 1)
            ->values();
    }

    /**
     * Yak writes the request for the person the test is for, so it names them and no page shows it as their words. A
     * request that could not start is taken back, and the try counts.
     */
    private function start(ThreadPlan $plan): void
    {
        $claimed = ThreadPlan::query()->whereKey($plan->id)
            ->where(fn ($query) => $query->whereNull('joint_test_state')->orWhereIn('joint_test_state', [JointTestState::Waiting, JointTestState::Failed]))
            ->update(['joint_test_state' => JointTestState::Running, 'joint_test_summary' => null, 'joint_test_tries' => DB::raw('joint_test_tries + 1')]);

        if ($claimed === 0) {
            return;
        }

        $person = $plan->worksFor();
        $request = $this->turns->steer($plan->thread, $this->prompt($plan), null, null, source: PendingSteeringMessage::STACK_SOURCE, sendKey: self::sendKeyPrefix($plan) . Str::random(8), isQueueOnly: true, author: TurnSpeaker::betweenThreads($person));

        if ($this->queue->startNext($plan->thread, requestId: $request->id) === null) {
            $request->withdraw();
            $this->endWithoutReport($plan->refresh());

            return;
        }

        $plan->parts()->whereNotNull('sent_back_at')->update(['sent_back_at' => null]);
        ThreadPageRevision::bump($plan->thread_id);
    }

    /**
     * Whether the turn is a test of this plan. The stored key of its request says so, never its text.
     */
    private function isTestTurn(ThreadPlan $plan, ?TaskRun $turn): bool
    {
        return $turn !== null && ThreadTurnMessage::query()
            ->where('task_run_id', $turn->id)
            ->where('source', PendingSteeringMessage::STACK_SOURCE)
            ->where('send_key', 'like', self::sendKeyPrefix($plan) . '%')
            ->exists();
    }

    private static function sendKeyPrefix(ThreadPlan $plan): string
    {
        return "joint-test-{$plan->id}-";
    }

    private function prompt(ThreadPlan $plan): string
    {
        return trim(view('prompts.tasks.joint-test', [
            'headline' => $plan->headline,
            'left' => FinishedWithoutPullRequest::sentences($plan->currentParts()->pluck('childThread')->filter()),
            'parts' => $this->partsToTest($plan)->map(fn (ThreadPlanPart $part): array => [
                'key' => $part->key,
                'name' => $part->name,
                'repo' => $part->repo,
                'branch' => $part->childThread?->branch,
                'pullRequest' => $part->childThread?->primaryRepository?->pull_request_url,
            ])->all(),
        ])->render());
    }
}
