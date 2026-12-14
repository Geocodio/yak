<?php

namespace App\Services\Plans;

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Exceptions\StackRuleViolation;
use App\Jobs\OfferChoiceJob;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Services\Stacks\PublicTextChecks;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\ThreadSteps;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\YakToolRouter;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Support\Str;

/**
 * Serves the plan, steps, checklist, joint test, walkthrough request and choice tools and passes every other tool to the router it wraps.
 */
class PlanToolRouter implements YakToolRouter
{
    public function __construct(
        private readonly YakToolRouter $inner,
        private readonly ThreadPlans $plans,
        private readonly ThreadSteps $steps,
        private readonly PlanChecklist $checklist,
        private readonly JointTest $jointTest,
        private readonly ChoiceOffers $choices,
        private readonly ActiveRequester $requester,
        private readonly WalkthroughTurn $walkthrough,
        private readonly PublicTextChecks $checks,
    ) {}

    public function handle(Thread $thread, YakToolCall $call): YakToolResult
    {
        try {
            return match ($call->tool) {
                'propose_plan' => $this->proposePlan($thread, $call->input),
                'update_steps' => $this->updateSteps($thread, $call->input),
                'set_checklist' => $this->setChecklist($thread, $call->input),
                'report_joint_test' => $this->reportJointTest($thread, $call->input),
                'offer_choice' => $this->offerChoice($thread, $call),
                'request_walkthrough' => $this->requestWalkthrough($thread),
                default => $this->inner->handle($thread, $call),
            };
        } catch (StackRuleViolation $violation) {
            return new YakToolResult(true, $violation->getMessage());
        }
    }

    private function requestWalkthrough(Thread $thread): YakToolResult
    {
        if ($thread->planPart?->plan?->needs_joint_test === true) {
            return new YakToolResult(false, 'Nothing to ask for: the main thread records one walkthrough of all parts together after the joint test.');
        }

        if ($thread->isChild() && ! $thread->opens_pull_request) {
            return new YakToolResult(false, 'Yak records nothing here, because this sub-thread opens no pull request. Say in your result what can be seen in a browser, so that the main thread can ask for the recording.');
        }

        $this->walkthrough->request($thread);

        return new YakToolResult(false, 'Noted. Yak opens the pull request first and then records the walkthrough in its own turn. Do not record anything now.');
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function proposePlan(Thread $thread, array $input): YakToolResult
    {
        $before = ThreadPlan::query()->where('thread_id', $thread->id)->first()?->parts()->get() ?? collect();
        $startedBefore = $before->whereNotNull('child_thread_id')->reject(fn (ThreadPlanPart $part): bool => $this->checks->briefIsWaiting($part->child_thread_id))->pluck('key')->all();
        $plan = $this->plans->propose($thread, ThreadTurns::activeTurn($thread), $input, $this->requester->for($thread));
        $parts = $plan->parts()->get();
        $active = $parts->whereNull('left_out_at');
        $leftOut = $parts->whereNotNull('left_out_at')->whereNotIn('key', $before->whereNotNull('left_out_at')->pluck('key')->all());
        $notes = $leftOut->isEmpty() ? '' : " Left out: {$leftOut->pluck('name')->implode(', ')}.";

        if (! $plan->isStarted()) {
            return new YakToolResult(false, "Plan saved with {$active->count()} parts ({$active->pluck('name')->implode(', ')}).{$notes} Nothing starts until a person presses Start. Say that the plan waits for them and end your turn.");
        }

        $started = $active->whereNotNull('child_thread_id')->whereNotIn('key', $startedBefore);
        $unchanged = $active->whereIn('key', $startedBefore)->whereIn('key', array_column($input['parts'], 'key'));
        $failed = $active->whereNotNull('start_error');
        $checked = $active->filter(fn (ThreadPlanPart $part): bool => $this->checks->briefIsWaiting($part->child_thread_id));
        $notes .= $checked->isEmpty() ? '' : " A person reads the text of {$checked->pluck('name')->implode(', ')} first, because the repository is public. Go on with other work.";
        $notes .= $unchanged->isEmpty() ? '' : " Not changed, because it has started already: {$unchanged->pluck('name')->implode(', ')}. To change such a part, write to its sub-thread with send_message.";
        $notes .= $failed->isEmpty() ? '' : ' These parts could not start: ' . $failed->map(fn (ThreadPlanPart $part): string => "{$part->name} ({$part->start_error})")->implode('; ') . '. The person can try again from the board.';

        return new YakToolResult(false, ($started->isEmpty() ? 'Nothing new started.' : "Started {$started->count()} " . Str::plural('sub-thread', $started->count()) . " ({$started->pluck('name')->implode(', ')}). Results come back to this thread on their own.") . $notes . ' End your turn and write no code here.');
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function updateSteps(Thread $thread, array $input): YakToolResult
    {
        if (! is_array($input['steps'] ?? null) || ! array_is_list($input['steps'])) {
            return new YakToolResult(true, 'update_steps needs a list of steps, each with a title and a state of pending, active or done.');
        }

        $this->steps->replace($thread, array_values(array_filter($input['steps'], 'is_array')));

        return new YakToolResult(false, 'Steps updated.');
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function setChecklist(Thread $thread, array $input): YakToolResult
    {
        $stored = $this->checklist->set($thread, $input);

        return new YakToolResult(false, $stored === 0 ? 'The checklist is empty.' : "Checklist saved with {$stored} " . ($stored === 1 ? 'item' : 'items') . '. A person ticks them off.');
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function reportJointTest(Thread $thread, array $input): YakToolResult
    {
        if (! is_bool($input['passed'] ?? null) || trim((string) ($input['summary'] ?? '')) === '') {
            return new YakToolResult(true, 'report_joint_test needs passed (true or false) and a summary.');
        }

        $mustChange = is_array($input['must_change'] ?? null) ? array_values(array_map(strval(...), array_filter($input['must_change'], is_scalar(...)))) : null;
        $keys = ThreadPlan::query()->where('thread_id', $thread->id)->first()?->currentParts()->pluck('key')->all() ?? [];
        $unknown = array_diff($mustChange ?? [], $keys);

        // A wrong key would send nothing back and look like a test that blames no part.
        if ($unknown !== [] && $keys !== []) {
            return new YakToolResult(true, 'No part has the key ' . implode(', ', $unknown) . '. The keys are ' . implode(', ', $keys) . '. Report again.');
        }

        return new YakToolResult(false, $this->jointTest->report($thread, $input['passed'], (string) $input['summary'], $mustChange));
    }

    private function offerChoice(Thread $thread, YakToolCall $call): YakToolResult
    {
        $missing = $this->choices->missingFiles($thread, $call->input);

        if ($missing !== []) {
            OfferChoiceJob::dispatch($thread->id, $call->callId, $call->input, $missing)->afterCommit();

            return YakToolResult::pending();
        }

        $this->choices->offer($thread, $call->input);

        return new YakToolResult(false, ChoiceOffers::OFFERED);
    }
}
