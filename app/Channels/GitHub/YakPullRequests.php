<?php

namespace App\Channels\GitHub;

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Recognises Yak's own pull requests. Yak opens them as the person who started the work, so the author alone
 * does not tell: a pull request is Yak's when the bot authored it or when a thread (not one that only links a person's pull request) or a task that opened it records its URL. A review task records the URL of the pull request it reviews, so it does not count; neither does a task that targets or only started from a person's pull request: `pr_opened_at` is set only when Yak opens or adopts the pull request on its own branch.
 */
class YakPullRequests
{
    public static function isYaks(string $repoFullName, int $number, string $authorLogin): bool
    {
        if (strcasecmp($authorLogin, app(AppService::class)->appBotLogin()) === 0) {
            return true;
        }

        $url = strtolower("https://github.com/{$repoFullName}/pull/{$number}");

        return ThreadRepository::query()->withoutGlobalScopes()->where('pull_request_opened_by_yak', true)->whereRaw('LOWER(pull_request_url) = ?', [$url])->exists()
            || self::openingTasks($url)->exists();
    }

    /**
     * Whether Yak opened the pull request with no person behind the work: automation, a Sentry alert, an
     * origin Yak has no record of, or any of those next to a person's thread. A pull request a person asked Yak for counts as that person's.
     */
    public static function isUnattended(string $repoFullName, int $number, string $authorLogin): bool
    {
        if (! self::isYaks($repoFullName, $number, $authorLogin)) {
            return false;
        }

        $url = strtolower("https://github.com/{$repoFullName}/pull/{$number}");
        $threads = ThreadRepository::query()->withoutGlobalScopes()->with('thread')->where('pull_request_opened_by_yak', true)->whereRaw('LOWER(pull_request_url) = ?', [$url])->get();
        $tasks = self::openingTasks($url)->get();

        // Fails closed: every thread and task that opened the pull request needs a person behind it.
        return ($threads->isEmpty() && $tasks->isEmpty())
            || $threads->contains(fn (ThreadRepository $row): bool => $row->thread === null || PullRequestAuthor::forThread($row->thread) === null)
            || $tasks->contains(fn (YakTask $task): bool => PullRequestAuthor::forTask($task) === null);
    }

    /**
     * Whether a person asked for the Yak commits made at these times on the pull request, through a `/yak` request or a
     * turn in a thread that links it, so they count as that person's. Every Yak task that could change the pull request
     * needs its own requester: the linked person who sent it (`author_user_id`) or, for a task with no parent, started it (`started_by_user_id`); a follow-up copies its head's starter, so it counts only its own `author_user_id`, and each commit time
     * must fall inside the run of one of them, which keeps out Yak commits from a branch the pull request is stacked on.
     * Fails closed: no recorded work, or a commit with no time, means no.
     *
     * @param  list<?CarbonInterface>  $commitTimes
     */
    public static function isPersonDriven(string $repoFullName, int $number, array $commitTimes): bool
    {
        $url = strtolower("https://github.com/{$repoFullName}/pull/{$number}");
        $tasks = YakTask::query()->withoutGlobalScopes()->where('mode', '!=', TaskMode::Review)->where('answer_only', false)->whereRaw('LOWER(pr_url) = ?', [$url])->get();

        if ($tasks->isEmpty() || $tasks->contains(fn (YakTask $task): bool => ($task->author ?? ($task->parent_task_id === null ? $task->startedBy : null)) === null)) {
            return false;
        }

        foreach ($commitTimes as $time) {
            if ($time === null || ! $tasks->contains(fn (YakTask $task): bool => $task->created_at !== null && $time->between($task->created_at, self::runEnd($task)))) {
                return false;
            }
        }

        return true;
    }

    /** When a task's run ends: its finish time, now while it is active, or its last update when it stopped without a finish time. */
    private static function runEnd(YakTask $task): CarbonInterface
    {
        if ($task->completed_at !== null) {
            return $task->completed_at;
        }

        return in_array($task->status->value, TaskStatus::activeValues(), true) ? now() : ($task->updated_at ?? $task->created_at ?? now());
    }

    /** @return Builder<YakTask> */
    private static function openingTasks(string $url): Builder
    {
        return YakTask::query()->withoutGlobalScopes()->where('mode', '!=', TaskMode::Review)->where('targets_external_pr', false)->whereNotNull('pr_opened_at')->whereRaw('LOWER(pr_url) = ?', [$url]);
    }
}
