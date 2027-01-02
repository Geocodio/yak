<?php

namespace App\Services\Threads\PublicRepos;

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Exceptions\StackRuleViolation;
use App\Models\Connection;
use App\Models\Thread;
use App\Services\Stacks\StackRules;
use App\Services\Threads\YakToolRouter;

/**
 * Answers every tool of a thread under the limits of a public repo. A tool that is not on the list is refused here and
 * never reaches the routers it wraps, also one that Yak adds later. It is the outermost router.
 */
class PublicRepoToolRouter implements YakToolRouter
{
    /** @var list<string> */
    public const array ALLOWED_TOOLS = [
        'add_to_project', 'ask_review_questions', 'assign_thread_owner', 'create_thread', 'describe_held_step', 'find_threads', 'finish_run', 'list_threads', 'mark_review_item', 'merge_pull_request', 'offer_choice', 'propose_plan', 'queue_review_reply', 'raise_decision', 'read_thread', 'record_reading', 'report_joint_test', 'report_note_outcome', 'schedule_follow_up', 'start_thread', 'suggest_change',
        'request_details', 'request_follow_up_review', 'request_github_link', 'request_refresh', 'request_walkthrough', 'review_items', 'send_message', 'set_checklist', 'set_merge_order', 'set_remaining_work', 'spawn_thread', 'update_review_questions', 'update_steps',
    ];

    /** The tools the runner of a limited thread does not offer, because the router refuses them. */
    public const array HIDDEN_TOOLS = ['add_repository', 'answer_decision', 'answer_question', 'approve_plan', 'automation_inventory', 'automation_runs', 'close_thread', 'fix_ci', 'interrupt_thread', 'link_linear_issue', 'list_automations', 'list_decisions', 'propose_automation', 'request_access', 'request_preview', 'request_review', 'run_automation', 'send_api_request', 'thread_pull_request', 'thread_status', 'wait_for_thread'];

    public function __construct(
        private readonly YakToolRouter $inner,
        private readonly LimitCardPublisher $cards,
    ) {}

    public function handle(Thread $thread, YakToolCall $call): YakToolResult
    {
        if (! $thread->hasPublicRepoLimits()) {
            return $this->inner->handle($thread, $call);
        }

        // The call job checks the gate again and asks GitHub about an access the cache no longer knows, so a long turn
        // keeps its connections, and one that closes the gate after this check still gets the refusal.
        $isOpenConnectionCall = $call->tool === 'connection_call' && $this->mayCallConnection($thread, $call);

        if (! $isOpenConnectionCall && ! in_array($call->tool, self::ALLOWED_TOOLS, true)) {
            return new YakToolResult(true, "This thread works in a public repo, so {$call->tool} is off. Ask the person for what you need with request_details.");
        }

        return match ($call->tool) {
            'request_details' => $this->requestDetails($thread, $call->input),
            'send_message' => $this->sendMessage($thread, $call),
            default => $this->inner->handle($thread, $call),
        };
    }

    private function mayCallConnection(Thread $thread, YakToolCall $call): bool
    {
        $slug = $call->input['connection'] ?? null;
        $tool = $call->input['tool'] ?? null;
        $connection = is_string($slug) ? Connection::query()->where('slug', $slug)->first() : null;

        return app(PublicRepoConnectionGate::class)->mayCall($thread, $connection, is_string($tool) ? $tool : '', passesUnread: true);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function requestDetails(Thread $thread, array $input): YakToolResult
    {
        $source = $input['source'] ?? null;
        $needed = $input['needed'] ?? null;

        if (! is_string($source) || ! is_string($needed) || trim($source) === '' || trim($needed) === '') {
            return new YakToolResult(true, 'request_details needs a source (where the information lives) and needed (what you need from it), both as text.');
        }

        if (! $this->cards->publish($thread, $source, $needed)) {
            return new YakToolResult(true, 'Enough requests for details are open in this thread. Wait for the person to answer.');
        }

        return new YakToolResult(false, 'The person sees your request. End your reply; they answer in this thread.');
    }

    /**
     * A limited sub-thread talks to its parent only, never to a sibling that may have private access. A limited main
     * thread talks only to sub-threads that have limits too.
     */
    private function sendMessage(Thread $thread, YakToolCall $call): YakToolResult
    {
        $to = trim((string) ($call->input['to'] ?? ''));

        if ($thread->isChild()) {
            return $to === 'parent'
                ? $this->inner->handle($thread, $call)
                : new YakToolResult(true, 'This thread works in a public repo, so it can message only its parent. Use to: parent.');
        }

        try {
            $target = app(StackRules::class)->resolveTarget($thread, $to);
        } catch (StackRuleViolation) {
            return $this->inner->handle($thread, $call);
        }

        return $target->hasPublicRepoLimits()
            ? $this->inner->handle($thread, $call)
            : new YakToolResult(true, 'This thread works in a public repo, so it can message only sub-threads that work in a public repo too.');
    }
}
