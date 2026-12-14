<?php

namespace App\Channels\Slack;

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Finds the work in a Slack thread that a new message continues, in the order a reply is tried: an open question, a
 * change held for a co-owner, an open pull request, a finished research report, a running task, a stopped task.
 */
class ThreadWork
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
     * @return array{kind: string, task: YakTask}|null
     */
    public function find(string $channel, string $threadTs, bool $isAddressed): ?array
    {
        if ($channel === '' || $threadTs === '') {
            return null;
        }

        $tasks = fn (): Builder => YakTask::query()
            ->where('slack_channel', $channel)
            ->where('slack_thread_ts', $threadTs)
            ->when($isAddressed, fn (Builder $query) => $query->where('status', '!=', TaskStatus::Cancelled));

        $clarification = $tasks()->where('status', TaskStatus::AwaitingClarification)->first();

        if ($clarification !== null) {
            return ['kind' => self::CLARIFICATION, 'task' => $clarification];
        }

        $held = $tasks()->where('status', TaskStatus::AwaitingCoOwner)->latest('id')->first();

        if ($held !== null) {
            return ['kind' => self::HELD, 'task' => $held];
        }

        $withPullRequest = $tasks()->whereNotNull('pr_url')->when($isAddressed, fn (Builder $query) => $query->whereNull('pr_merged_at')->whereNull('pr_closed_at'))->latest()->first();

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
     */
    public static function namesOtherRepository(YakTask $task, ?string $requested): bool
    {
        if ($requested === null || $task->repo === 'unknown') {
            return false;
        }

        // "in short: ..." reads like a repository name, so only a repository Yak knows counts.
        return Repository::selectable()->where('is_active', true)->pluck('slug')->contains(
            fn (string $slug): bool => $slug !== $task->repo && in_array(strtolower($requested), [strtolower($slug), strtolower(Str::afterLast($slug, '/'))], true),
        );
    }
}
