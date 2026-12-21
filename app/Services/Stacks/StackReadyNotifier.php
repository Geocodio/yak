<?php

namespace App\Services\Stacks;

use App\Channels\Slack\SlackText;
use App\Enums\JointTestState;
use App\Enums\ThreadStatus;
use App\Mail\ThreadNoticeMail;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadRequesters;
use App\Services\Threads\ThreadTurns;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One "All of it is ready" message for the people who asked, when the last pull request of a stack is open and its CI
 * is green (and the joint test passed, if the plan has one). It goes out once; the stamp on the main thread clears
 * when new work starts, so that work can trigger it again. A turn of the main thread alone, for example one that reads
 * a report, only delays the message.
 */
class StackReadyNotifier
{
    public function __construct(
        private readonly ThreadPush $push,
        private readonly StackNotifier $notifier,
        private readonly ThreadRequesters $requesters,
    ) {}

    /**
     * Accepts any thread of the stack, by row or by id.
     */
    public function check(Thread|int $thread): void
    {
        $thread = $thread instanceof Thread ? $thread : Thread::query()->withoutGlobalScopes()->find($thread);

        if ($thread === null) {
            return;
        }

        $root = $thread->rootThread();

        if (! Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $root->id)->exists()) {
            return;
        }

        $isDone = $this->isDone($root);

        if ($isDone && ThreadTurns::activeTurn($root) !== null) {
            return;
        }

        $isFirst = DB::transaction(function () use ($root, $isDone): bool {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($root->id);

            if (! $isDone) {
                if ($locked->all_ready_notified_at !== null) {
                    $locked->forceFill(['all_ready_notified_at' => null])->save();
                }

                return false;
            }

            if ($locked->all_ready_notified_at !== null) {
                return false;
            }

            $locked->forceFill(['all_ready_notified_at' => now()])->save();

            return true;
        });

        if ($isFirst) {
            $this->send($root);
        }
    }

    /**
     * Every part of the plan has started, every sub-thread that opens a pull request has one or is finished without one, every pull request is open
     * with CI green (or merged), no commit waits for the owner, no sub-thread works or waits for a place, no walkthrough is due, and the joint test of
     * the plan passed.
     */
    private function isDone(Thread $root): bool
    {
        $family = $this->family($root);
        $rows = $this->pullRequests($family);

        if ($rows->where('pull_request_state', 'open')->isEmpty()) {
            return false;
        }

        if ($rows->contains(fn (ThreadRepository $row): bool => $row->pull_request_state !== 'merged' && ! $row->hasGreenChecks())) {
            return false;
        }

        $withPullRequest = $rows->pluck('thread_id');

        if ($family->contains(fn (Thread $member): bool => FinishedWithoutPullRequest::isPullRequestToCome($member, $withPullRequest))) {
            return false;
        }

        if ($family->contains(fn (Thread $member): bool => $member->unpushed_commits_error === ThreadPublishGuard::HELD_MESSAGE || $member->walkthrough_requested_at !== null || $member->queued_for_slot_at !== null || $member->start_requested_at !== null)
            || $family->contains(fn (Thread $member): bool => $member->isChild() && ThreadTurns::activeTurn($member) !== null)) {
            return false;
        }

        if ($family->contains(fn (Thread $member): bool => WalkthroughTurn::hasFailedChecks(TaskRun::query()->where('thread_id', $member->id)->latest('id')->first()))) {
            return false;
        }

        $plan = $root->plan()->first();

        return $plan === null
            || (! $plan->currentParts()->contains(fn (ThreadPlanPart $part): bool => $part->child_thread_id === null)
                && (! $plan->needs_joint_test || $plan->joint_test_state === JointTestState::Passed));
    }

    /**
     * The main thread and its sub-threads that are open.
     *
     * @return Collection<int, Thread>
     */
    private function family(Thread $root): Collection
    {
        return Thread::query()->withoutGlobalScopes()
            ->where(fn ($query) => $query->where('id', $root->id)->orWhere('root_thread_id', $root->id))
            ->where('status', ThreadStatus::Open->value)
            ->orderBy('id')
            ->get();
    }

    /**
     * Their pull requests that are open or merged.
     *
     * @param  Collection<int, Thread>  $family
     * @return Collection<int, ThreadRepository>
     */
    private function pullRequests(Collection $family): Collection
    {
        return ThreadRepository::query()->whereIn('thread_id', $family->pluck('id'))->whereNotNull('pull_request_number')->orderBy('id')->get()
            ->filter(fn (ThreadRepository $row): bool => $row->pull_request_state !== 'closed');
    }

    private function send(Thread $root): void
    {
        $people = $this->people($root);
        $family = $this->family($root);
        $subThreads = $family->filter(fn (Thread $member): bool => $member->isChild());
        $left = FinishedWithoutPullRequest::sentences($subThreads);
        $body = trim('All of it is ready: the pull requests are open and CI is green. ' . $left);

        $this->push->send(PushEvent::PullRequest, $root, $people, $body, "all-ready-{$root->id}-{$root->fresh()?->all_ready_notified_at?->getTimestamp()}");
        $pullRequests = $this->pullRequests($family);
        $items = $this->pullRequestItems($pullRequests);
        $finished = $this->finishedItems($subThreads);
        $openCount = $pullRequests->where('pull_request_state', 'open')->count();

        $this->notifier->notifyReady(
            $root,
            $people,
            $left === '' ? 'all of it is ready' : "all of it is ready. {$left}",
            ThreadNoticeMail::ready($root, $openCount, $items, $finished),
            $this->slackBlocks($root, $openCount, $pullRequests, $items, $finished),
        );
    }

    /**
     * The same facts as the email: what is open, each pull request with its details, what finished without one, and
     * buttons to the thread and each pull request.
     *
     * @param  Collection<int, ThreadRepository>  $pullRequests
     * @param  list<array{text: string, detail: string, url?: string|null}>  $items
     * @param  list<array{text: string, detail: string, url?: string|null}>  $finished
     * @return list<array<string, mixed>>
     */
    private function slackBlocks(Thread $root, int $openCount, Collection $pullRequests, array $items, array $finished): array
    {
        $line = fn (array $item): string => '• ' . (($item['url'] ?? null) === null ? SlackText::escape($item['text']) : '<' . $item['url'] . '|' . SlackText::escape($item['text'], isLinkText: true) . '>') . "\n   " . SlackText::escape($item['detail']);

        $blocks = [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => ($openCount === 1 ? '1 pull request is open' : "{$openCount} pull requests are open") . ' and CI is green.']]];

        if ($items !== []) {
            $blocks[] = ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => Str::limit("*Pull requests*\n" . implode("\n", array_map($line, $items)), 2990)]];
        }

        if ($finished !== []) {
            $blocks[] = ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => Str::limit("*Finished without a pull request*\n" . implode("\n", array_map($line, $finished)), 2990)]];
        }

        $isSingle = $pullRequests->count() === 1;
        $buttons = [['type' => 'button', 'action_id' => 'yak_view_thread', 'text' => ['type' => 'plain_text', 'text' => 'Open thread'], 'url' => route('threads.show', $root), 'style' => 'primary']];

        foreach ($pullRequests->filter(fn (ThreadRepository $row): bool => filled($row->pull_request_url))->take(24)->values() as $index => $row) {
            $buttons[] = ['type' => 'button', 'action_id' => "yak_view_pr_{$index}", 'text' => ['type' => 'plain_text', 'text' => Str::limit($isSingle ? 'View PR' : "View {$row->repo} #{$row->pull_request_number}", 72)], 'url' => (string) $row->pull_request_url];
        }

        $blocks[] = ['type' => 'actions', 'elements' => $buttons];

        return $blocks;
    }

    /**
     * @param  Collection<int, ThreadRepository>  $pullRequests
     * @return list<array{text: string, detail: string, url?: string|null}>
     */
    private function pullRequestItems(Collection $pullRequests): array
    {
        return array_values($pullRequests->map(fn (ThreadRepository $row): array => [
            'text' => $row->pull_request_title ?? "{$row->repo} #{$row->pull_request_number}",
            'url' => $row->pull_request_url,
            'detail' => collect([
                "{$row->repo} #{$row->pull_request_number}",
                $row->additions === null ? null : "+{$row->additions} \u{2212}" . (int) $row->deletions,
                match (true) {
                    $row->pull_request_state === 'merged' => 'Merged',
                    $row->ci_status === 'passing' => 'CI passed',
                    default => 'No CI',
                },
            ])->filter()->implode(' · '),
        ])->all());
    }

    /**
     * @param  Collection<int, Thread>  $subThreads
     * @return list<array{text: string, detail: string, url?: string|null}>
     */
    private function finishedItems(Collection $subThreads): array
    {
        return array_values($subThreads->filter(fn (Thread $subThread): bool => FinishedWithoutPullRequest::reason($subThread) !== null)->map(fn (Thread $subThread): array => [
            'text' => $subThread->shortName(),
            'url' => route('threads.show', $subThread),
            'detail' => Str::ucfirst((string) FinishedWithoutPullRequest::reason($subThread)),
        ])->all());
    }

    /**
     * The owner and everyone who asked in the stack, each once.
     *
     * @return list<User>
     */
    private function people(Thread $root): array
    {
        $ids = $this->requesters->everyoneWhoAskedIn($root)->map(fn (array $requester): ?int => $requester['user']?->id)->push($root->effectiveOwnerUserId())->filter()->unique()->values();

        return array_values(User::query()->whereKey($ids)->get()->all());
    }
}
