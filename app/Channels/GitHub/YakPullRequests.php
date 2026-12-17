<?php

namespace App\Channels\GitHub;

use App\Enums\TaskMode;
use App\Models\ThreadRepository;
use App\Models\YakTask;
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
     * Whether a person asked for every piece of Yak work that changed the pull request, through a `/yak` request or a
     * turn in a thread that links it, so Yak's commits there count as that person's. Each task needs its own linked requester (`author_user_id`); a follow-up
     * does not inherit the root's. Fails closed: no recorded work means no.
     */
    public static function isPersonDriven(string $repoFullName, int $number): bool
    {
        $url = strtolower("https://github.com/{$repoFullName}/pull/{$number}");
        $tasks = YakTask::query()->withoutGlobalScopes()->where('mode', '!=', TaskMode::Review)->whereRaw('LOWER(pr_url) = ?', [$url])->get();

        return $tasks->isNotEmpty()
            && $tasks->every(fn (YakTask $task): bool => $task->author !== null);
    }

    /** @return Builder<YakTask> */
    private static function openingTasks(string $url): Builder
    {
        return YakTask::query()->withoutGlobalScopes()->where('mode', '!=', TaskMode::Review)->where('targets_external_pr', false)->whereNotNull('pr_opened_at')->whereRaw('LOWER(pr_url) = ?', [$url]);
    }
}
