<?php

namespace App\Channels\GitHub;

use App\Models\YakTask;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The GitHub issue that work was asked for on. A task keeps it as its external id (`acme/app#12`, by Yak's own name of
 * the repository, which a rename on GitHub never changes) and its external url.
 */
final readonly class GitHubIssue
{
    /** @param  string  $repo  Yak's own name of the repository the issue is in, which is not always the one the task works in */
    public function __construct(public string $repo, public int $number, public string $url) {}

    /** The issue the task's conversation started from, or null when it started somewhere else. */
    public static function of(YakTask $task): ?self
    {
        $url = (string) $task->external_url;

        if (preg_match('~^https://github\.com/([^/\s]+/[^/\s]+)/issues/(\d+)$~', $url, $matches) !== 1) {
            return null;
        }

        $number = (int) $matches[2];
        $externalId = (string) $task->external_id;

        return new self(str_contains($externalId, "#{$number}") ? Str::beforeLast($externalId, "#{$number}") : $matches[1], $number, $url);
    }

    /**
     * The issue Yak answers this task on: only a request that was written there. A follow-up from the dashboard or from a
     * comment on the pull request belongs to the same conversation and is answered where it was asked.
     */
    public static function answeredOn(YakTask $task): ?self
    {
        return $task->source === 'github' && ($task->channel_card['channel'] ?? null) === 'github' ? self::of($task) : null;
    }

    /** Whether the task works in the issue's own repository. A person can move the work to another one. */
    public function isInRepositoryOf(YakTask $task): bool
    {
        return mb_strtolower($this->repo) === mb_strtolower((string) $task->repo);
    }

    public static function externalId(string $repo, int $number): string
    {
        return "{$repo}#{$number}";
    }

    /**
     * Every task of the conversations that started from the issue, also one that moved to another repository.
     *
     * @return Builder<YakTask>
     */
    public static function tasks(string $repo, int $number): Builder
    {
        $externalId = self::externalId($repo, $number);

        $followUp = "{$externalId}-followup-";

        // A `_` in a repository's name matches any character in LIKE, so the start is compared as well.
        return YakTask::query()
            ->where(fn (Builder $query) => $query->where('external_id', $externalId)->orWhere(fn (Builder $query) => $query->where('external_id', 'like', "{$followUp}%")->whereRaw('substr(external_id, 1, ?) = ?', [strlen($followUp), $followUp])));
    }
}
