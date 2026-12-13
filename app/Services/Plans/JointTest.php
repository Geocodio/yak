<?php

namespace App\Services\Plans;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\JointTestState;
use App\Exceptions\ThreadActionRefused;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Services\Push\PushEvent;
use App\Services\Push\PushRecipients;
use App\Services\Push\ThreadPush;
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
        private readonly ActiveRequester $requester,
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
     */
    public function report(Thread $thread, bool $passed, string $summary): string
    {
        $plan = ThreadPlan::query()->where('thread_id', $thread->id)->first();

        if ($plan === null || ! $plan->needs_joint_test) {
            return 'This thread has no joint test to report.';
        }

        $summary = Str::limit(trim($summary), 1000, '');

        if ($passed) {
            $plan->forceFill(['joint_test_state' => JointTestState::Passed, 'joint_test_summary' => $summary, 'joint_test_tries' => 0])->save();
            ThreadPageRevision::bump($thread->id);

            return 'Recorded: the parts work together.';
        }

        $sentBack = [];
        $needPerson = [];

        $parts = $this->namedParts($plan, $summary);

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
                $isSentBack = $this->stack->rerun($child, $this->requester->for($thread), null, "The test of all parts together failed:\n{$summary}");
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
            default => 'Recorded as failed. Name the part that must change by its key in the summary, or tell the person what failed.',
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
     * Whether the test should run as soon as the main thread is free: every part has a pull request, one of them is
     * still open, no part works, and each part that had to change has pushed something new since.
     */
    private function isDue(ThreadPlan $plan): bool
    {
        $parts = $plan->currentParts();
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

    /**
     * The parts that had to change, whose last turn ended a while ago and that have nothing new on GitHub.
     *
     * @return Collection<int, ThreadPlanPart>
     */
    private function partsThatPushNothing(ThreadPlan $plan): Collection
    {
        return $plan->currentParts()->whereNotNull('sent_back_at')->filter(function (ThreadPlanPart $part): bool {
            $lastRun = $part->childThread?->runs()->latest('id')->first();

            // A turn that has not ended has no end time.
            return $part->hasNotPushedSinceSentBack() && $lastRun?->finished_at?->lte(now()->subMinutes(self::NO_PUSH_AFTER_MINUTES)) === true;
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
        $request = $this->turns->steer($plan->thread, $this->prompt($plan), null, null, source: PendingSteeringMessage::STACK_SOURCE, isQueueOnly: true, author: $person === null ? null : TurnSpeaker::person($person));

        if ($this->queue->startNext($plan->thread, requestId: $request->id) === null) {
            $request->withdraw();
            $this->endWithoutReport($plan->refresh());

            return;
        }

        $plan->parts()->whereNotNull('sent_back_at')->update(['sent_back_at' => null]);
        ThreadPageRevision::bump($plan->thread_id);
    }

    private function prompt(ThreadPlan $plan): string
    {
        return trim(view('prompts.tasks.joint-test', [
            'headline' => $plan->headline,
            'parts' => $plan->currentParts()->map(fn (ThreadPlanPart $part): array => [
                'key' => $part->key,
                'name' => $part->name,
                'repo' => $part->repo,
                'branch' => $part->childThread?->branch,
                'pullRequest' => $part->childThread?->primaryRepository?->pull_request_url,
            ])->all(),
        ])->render());
    }
}
