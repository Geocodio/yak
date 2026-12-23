<?php

namespace App\Services\Tasks;

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\User;
use App\Models\YakTask;
use App\Services\RepoDetector;
use App\Services\Threads\ThreadLiveQuestions;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Finds the work that a new message in a channel's conversation continues, such as a Slack thread or a GitHub issue. In
 * the order a reply is tried: an open question, a change held for a co-owner, an open pull request, a finished research
 * report, a running task, a stopped task.
 */
class OpenWork
{
    public const CLARIFICATION = 'clarification';

    public const HELD = 'held';

    public const OPEN_PULL_REQUEST = 'open_pull_request';

    public const RESEARCH = 'research';

    public const ACTIVE = 'active';

    public const STOPPED = 'stopped';

    /**
     * With `$isAddressed` the message asks Yak for something: cancelled tasks and closed pull requests are no work to
     * continue, and a task whose co-owner request lapsed is not retried. Otherwise a reply to a stopped task still
     * reaches it, so it can say that it stays stopped.
     *
     * @param  Closure(): Builder<YakTask>  $conversation  a fresh query for the tasks of the conversation
     * @return array{kind: string, task: YakTask}|null
     */
    public function find(Closure $conversation, bool $isAddressed): ?array
    {
        $tasks = fn (): Builder => $conversation()
            ->when($isAddressed, fn (Builder $query) => $query->where('status', '!=', TaskStatus::Cancelled));

        $notEnded = fn (): Builder => $tasks()->when($isAddressed, fn (Builder $query) => $query->whereNull('pr_merged_at')->whereNull('pr_closed_at'));

        // A later turn of a finished task can ask too, and the task keeps its status.
        $clarification = $tasks()->where('status', TaskStatus::AwaitingClarification)->first()
            ?? $notEnded()->latest('id')->get()->first(fn (YakTask $task): bool => ThreadLiveQuestions::isOpen($task));

        if ($clarification !== null) {
            return ['kind' => self::CLARIFICATION, 'task' => $clarification];
        }

        $held = $tasks()->where('status', TaskStatus::AwaitingCoOwner)->latest('id')->first();

        if ($held !== null) {
            return ['kind' => self::HELD, 'task' => $held];
        }

        $withPullRequest = $notEnded()->whereNotNull('pr_url')->latest()->first();

        if ($withPullRequest !== null) {
            return ['kind' => self::OPEN_PULL_REQUEST, 'task' => $withPullRequest];
        }

        $latest = $tasks()->latest('id')->first();

        if ($latest !== null && $latest->mode === TaskMode::Research && $latest->acceptsFollowUp()) {
            return ['kind' => self::RESEARCH, 'task' => $latest];
        }

        $active = $tasks()->whereIn('status', [TaskStatus::Pending, TaskStatus::Running, TaskStatus::AwaitingCi, TaskStatus::Retrying])->latest()->first();

        if ($active !== null) {
            return ['kind' => self::ACTIVE, 'task' => $active];
        }

        $stopped = $latest;

        if ($stopped !== null && $stopped->pr_url === null && in_array($stopped->status, [TaskStatus::Failed, TaskStatus::Expired, TaskStatus::Cancelled], true) && ! ($isAddressed && $stopped->coOwnerRequests()->exists())) {
            return ['kind' => self::STOPPED, 'task' => $stopped];
        }

        return null;
    }

    /**
     * Whether a message that names a repository leaves the work it would continue: another repository is a new request.
     * "in short: ..." reads like a name, so only a repository that the writer can open counts. A closed one is treated like
     * one that Yak does not have.
     */
    public static function namesOtherRepository(YakTask $task, ?string $requested, ?User $writer): bool
    {
        $slugs = $requested === null || $task->repo === 'unknown' ? [] : array_column(RepoDetector::matching($requested, $writer), 'slug');

        return $slugs !== [] && ! in_array($task->repo, $slugs, true);
    }
}
