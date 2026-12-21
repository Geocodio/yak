<?php

namespace App\Channels\GitHub;

use App\Models\YakTask;
use Illuminate\Database\Eloquent\Builder;

/**
 * The GitHub issue that work was asked for on. A task keeps it as its external id (`acme/app#12`, by Yak's own name of
 * the repository, which a rename on GitHub never changes) and its external url.
 */
final readonly class GitHubIssue
{
    public function __construct(public int $number, public string $url) {}

    /** The issue the task's conversation started from, or null when it started somewhere else. */
    public static function of(YakTask $task): ?self
    {
        $url = (string) $task->external_url;

        return preg_match('~^https://github\.com/[^/\s]+/[^/\s]+/issues/(\d+)$~', $url, $matches) === 1
            ? new self((int) $matches[1], $url)
            : null;
    }

    /**
     * The issue Yak answers this task on: only a request that was written there. A follow-up from the dashboard or from a
     * comment on the pull request belongs to the same conversation and is answered where it was asked.
     */
    public static function answeredOn(YakTask $task): ?self
    {
        return $task->source === 'github' && ($task->channel_card['channel'] ?? null) === 'github' ? self::of($task) : null;
    }

    public static function externalId(string $repo, int $number): string
    {
        return "{$repo}#{$number}";
    }

    /**
     * Every task of the conversations that started from the issue.
     *
     * @return Builder<YakTask>
     */
    public static function tasks(string $repo, int $number): Builder
    {
        $externalId = self::externalId($repo, $number);

        return YakTask::query()->where('repo', $repo)
            ->where(fn (Builder $query) => $query->where('external_id', $externalId)->orWhere('external_id', 'like', "{$externalId}-followup-%"));
    }
}
