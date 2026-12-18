<?php

namespace App\Services\Threads\Reviews;

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\Enums\MessageDelivery;
use App\Enums\RepositoryRole;
use App\Enums\TurnMessageKind;
use App\Exceptions\ThreadActionRefused;
use App\Models\PrReviewFinding;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadReviewFlow;
use App\Services\Threads\ThreadReviews;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Addressing review feedback from a thread: the Address and Apply buttons, and the news that reaches a running address
 * turn (a deep review that finished, teammates' new comments, a pull request that merged or closed). Every entry is a
 * no-op while thread reviews are off.
 *
 * @phpstan-import-type ReviewRow from ThreadReviews
 */
class ReviewAddressFlow
{
    public const INTENT_ADDRESS = 'address_review';

    public const INTENT_APPLY = 'apply_review_fixes';

    public function __construct(
        private readonly ReviewAddressItems $items,
        private readonly ReviewQuestionCards $cards,
        private readonly ThreadTurns $turns,
    ) {}

    /**
     * Posts "Address the review feedback on #N" as the person's message and starts or joins a turn. A second press
     * while an address turn runs joins it and sends nothing. With no number, a main thread addresses every pull request
     * it and its sub-threads hold.
     *
     * @throws ThreadActionRefused
     */
    public function address(Thread $thread, User $person, ?int $number, ?string $repo = null): ThreadMessageResult
    {
        $rows = $this->addressable($thread, $person, $number, $repo);

        if ($this->runningAddressTurn($thread) !== null) {
            return new ThreadMessageResult('joined', null, null, 'Yak is already addressing the review feedback.');
        }

        $numbers = array_map(fn (array $row): string => "#{$row['pullRequest']['number']}", $rows);
        $text = 'Address the review feedback on ' . (count($numbers) > 1 ? implode(', ', array_slice($numbers, 0, -1)) . ' and ' . Arr::last($numbers) : $numbers[0]);

        return app(ThreadMessageSender::class)->send($thread, $person, new ThreadMessageInput($text, null, self::INTENT_ADDRESS, null, MessageDelivery::Steer, null));
    }

    /**
     * The Apply button of a quick review: a short turn that applies the ticked findings, with no plan and no questions.
     *
     * @param  list<int>  $findingIds
     *
     * @throws ThreadActionRefused
     */
    public function apply(Thread $thread, User $person, int $number, ?string $repo, array $findingIds): ThreadMessageResult
    {
        $row = $this->addressable($thread, $person, $number, $repo)[0];
        $open = app(ThreadReviews::class)->openFindings($row['pullRequest']['url'])->whereIn('id', $findingIds);

        if ($open->isEmpty()) {
            throw self::refused('Pick at least one open finding to apply.');
        }

        $count = $open->count();
        $text = "Apply {$count} review " . ($count === 1 ? 'fix' : 'fixes') . " on #{$number}: " . $open->map(fn (PrReviewFinding $finding): string => "finding:{$finding->id} ({$finding->file_path}:{$finding->line_number})")->implode(', ') . '.';

        return app(ThreadMessageSender::class)->send($thread, $person, new ThreadMessageInput($text, null, self::INTENT_APPLY, null, MessageDelivery::Steer, null));
    }

    /**
     * The pull requests a person may address from this thread.
     *
     * @return non-empty-list<ReviewRow>
     *
     * @throws ThreadActionRefused
     */
    public function addressable(Thread $thread, User $person, ?int $number, ?string $repo = null): array
    {
        if (! ThreadReviewFlow::enabled()) {
            throw self::refused('Addressing review feedback from a thread is off.');
        }

        if (! app(ThreadAccess::class)->canDrive($person, $thread)) {
            throw self::refused('You cannot send messages to this thread.');
        }

        $rows = array_values(array_filter($this->items->pullRequests($thread, $number), fn (array $row): bool => $repo === null || $row['pullRequest']['repo'] === $repo));

        if ($rows === []) {
            throw self::refused($number === null ? 'This thread holds no pull request it can address.' : "This thread does not hold #{$number}, so it cannot address its review.");
        }

        return $rows;
    }

    /**
     * The thread's running turn when it addresses review feedback: its prompt came from an Address button, or it made a plan.
     */
    public function runningAddressTurn(Thread $thread): ?TaskRun
    {
        $run = ThreadTurns::activeTurn($thread);

        if ($run === null) {
            return null;
        }

        $isAddress = ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->where('intent', self::INTENT_ADDRESS)->exists()
            || ReviewAddressItem::query()->where('task_run_id', $run->id)->exists();

        return $isAddress ? $run : null;
    }

    /**
     * The deep review of a pull request finished: new findings join the running plans, withdrawn ones leave them and
     * their question steps are removed.
     */
    public function deepReviewFinished(string $prUrl): void
    {
        $this->lateArrival($prUrl, 'The deep review of #%d finished.', 'Deep review withdrew this finding.');
    }

    /**
     * Teammates' review comments on a pull request changed: new items join the running plans.
     */
    public function teammatesChanged(string $prUrl): void
    {
        $this->lateArrival($prUrl, 'Teammates left new review comments on #%d.', 'The teammate resolved this thread.');
    }

    /**
     * A pull request merged or closed while an address turn worked on it: the turn stops its items, the cards drop,
     * and Yak says what it fixed and what is left.
     */
    public function pullRequestEnded(string $prUrl, bool $merged): void
    {
        $this->forEachRunningPlan($prUrl, function (Thread $thread, TaskRun $run, Collection $items) use ($merged): void {
            $number = (int) $items->first()?->pr_number;
            $word = $merged ? 'merged' : 'closed';
            $left = $items->whereIn('status', [...ReviewAddressItem::OPEN_STATUSES, 'held']);
            $left->each(fn (ReviewAddressItem $item) => $item->update(['status' => 'skipped', 'why' => "The pull request was {$word} first."]));
            $this->cards->close($thread, "#{$number} was {$word}.");

            $this->steer($thread, "#{$number} was {$word} while you addressed its review. Stop work on its items now: do not commit or push to its branch. Reply with what you fixed and what is left ({$left->count()} " . Str::plural('item', $left->count()) . '), then end your turn.');
        });
    }

    /**
     * @param  string  $news  a sentence with `%d` for the pull request number
     */
    private function lateArrival(string $prUrl, string $news, string $removedReason): void
    {
        $this->forEachRunningPlan($prUrl, function (Thread $thread, TaskRun $run, Collection $before) use ($prUrl, $news, $removedReason): void {
            $number = (int) $before->first()?->pr_number;
            $fresh = array_values(array_filter($this->items->openItems($thread, $number), fn (array $item): bool => $item['pr']['url'] === $prUrl));
            $this->items->syncPlan($thread, $run, $fresh, [$prUrl]);

            $after = ReviewAddressItem::query()->where('task_run_id', $run->id)->where('pr_url', $prUrl)->get();
            $added = $after->whereNotIn('item_key', $before->pluck('item_key')->all());
            $withdrawn = $after->where('status', 'withdrawn')->whereNotIn('item_key', $before->where('status', 'withdrawn')->pluck('item_key')->all());
            $withdrawn->each(fn (ReviewAddressItem $item) => $this->cards->removeFor($thread, $item->item_key, $removedReason));

            if ($added->isEmpty() && $withdrawn->isEmpty()) {
                return;
            }

            $lines = [sprintf($news, $number)];
            $lines[] = $added->isEmpty() ? null : 'New on the plan: ' . $added->map(fn (ReviewAddressItem $item): string => "{$item->item_key} ({$item->summary})")->implode('; ') . '. Settle them in this turn like the others; a question becomes a new step with update_review_questions.';
            $lines[] = $withdrawn->isEmpty() ? null : 'Off the plan, do not work on them: ' . $withdrawn->pluck('item_key')->implode(', ') . '.';
            $this->steer($thread, implode(' ', array_filter($lines)));
        });
    }

    /**
     * @param  callable(Thread, TaskRun, Collection<int, ReviewAddressItem>): void  $each
     */
    private function forEachRunningPlan(string $prUrl, callable $each): void
    {
        if (! ThreadReviewFlow::enabled() || $prUrl === '') {
            return;
        }

        $holders = ThreadRepository::query()->where('pull_request_url', $prUrl)->where('role', '!=', RepositoryRole::Context->value)->pluck('thread_id');
        $threads = Thread::query()->withoutGlobalScopes()->whereIn('id', $holders)->get();
        $threads = $threads->merge(Thread::query()->withoutGlobalScopes()->whereIn('id', $threads->pluck('parent_thread_id')->filter())->get())->unique('id');

        foreach ($threads as $thread) {
            $run = $this->runningAddressTurn($thread);
            $items = $run === null ? new Collection : ReviewAddressItem::query()->where('task_run_id', $run->id)->where('pr_url', $prUrl)->get();

            if ($run === null || $items->isEmpty()) {
                continue;
            }

            try {
                $each($thread, $run, $items);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    private function steer(Thread $thread, string $text): void
    {
        $this->turns->steer($thread, $text, null, null);
    }

    private static function refused(string $sentence): ThreadActionRefused
    {
        return new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, $sentence, [], 422);
    }
}
