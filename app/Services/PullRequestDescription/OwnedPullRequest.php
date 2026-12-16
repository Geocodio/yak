<?php

namespace App\Services\PullRequestDescription;

use App\Channels\GitHub\YakPullRequests;
use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use Illuminate\Support\Str;

/**
 * A pull request Yak opened. `$task` is the task that owns it, null for a
 * pull request of a thread's extra repository, which has no task of its own.
 * `$imageOwner` is the task its description images are stored under.
 * `$threadRepository` is the extra repository's row, set when `$task` is null.
 */
final readonly class OwnedPullRequest
{
    public function __construct(public ?YakTask $task, public ?YakTask $imageOwner, public ?ThreadRepository $threadRepository = null) {}

    /** Null when Yak did not open the pull request. */
    public static function find(string $repoSlug, int $prNumber): ?self
    {
        $task = YakTask::query()->withoutGlobalScopes()
            ->where('repo', $repoSlug)
            ->where('pr_number', $prNumber)
            ->where('targets_external_pr', false)
            ->where('mode', '!=', TaskMode::Review)
            // A thread that a person started from the pull request works on it, but did not open it.
            ->where(fn ($query) => $query->whereNull('thread_id')
                ->orWhereNotIn('thread_id', Thread::query()->withoutGlobalScopes()->where('started_from_pull_request', $prNumber)->select('id')))
            ->latest('id')
            ->first();

        if ($task !== null) {
            return new self($task, $task);
        }

        // A primary row mirrors its thread's task chain, which also records the pull requests of summons and
        // reviews; only an extra repository's row names a pull request Yak opened without a task.
        $row = ThreadRepository::query()
            ->where('repo', $repoSlug)
            ->where('pull_request_number', $prNumber)
            ->where('role', '!=', RepositoryRole::Primary->value)
            ->latest('id')
            ->first();

        if ($row === null) {
            return null;
        }

        return new self(null, YakTask::query()->withoutGlobalScopes()->where('thread_id', $row->thread_id)->latest('id')->first(), $row);
    }

    /**
     * Whether the pull request is Yak's to write to: its author is Yak's bot, or Yak opened it as the person who
     * started the work. An account that only carries the bot's login without being the app never counts.
     *
     * @param  array<string, mixed>  $pullRequest  as `getPullRequest` returns it
     */
    public static function isYours(array $pullRequest, string $botLogin, string $repoFullName, int $number): bool
    {
        if (self::isAuthoredBy($pullRequest, $botLogin)) {
            return true;
        }

        $login = (string) ($pullRequest['user']['login'] ?? '');

        return strcasecmp(Str::chopEnd($login, '[bot]'), Str::chopEnd($botLogin, '[bot]')) !== 0
            && YakPullRequests::isYaks($repoFullName, $number, $login);
    }

    /**
     * Whether GitHub names Yak's app as the author of the pull request: the account is of type `Bot` and its
     * login matches. GitHub writes an app's login with a `[bot]` suffix, and the configured login may lack it,
     * so both are compared without it.
     *
     * @param  array<string, mixed>  $pullRequest  as `getPullRequest` returns it
     */
    public static function isAuthoredBy(array $pullRequest, string $botLogin): bool
    {
        $author = Str::chopEnd((string) ($pullRequest['user']['login'] ?? ''), '[bot]');

        return ($pullRequest['user']['type'] ?? null) === 'Bot' && $author !== '' && strcasecmp($author, Str::chopEnd($botLogin, '[bot]')) === 0;
    }
}
