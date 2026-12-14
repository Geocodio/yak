<?php

namespace App\Services\Threads\PublicRepos;

use App\Enums\GitHubVisibility;
use App\Models\Repository;
use App\Models\YakTask;

/**
 * The fixed sentence that tells a person, in the first reply of a channel, that a request is about a public repo.
 * It is never generated: it goes after the generated text. A repo whose visibility is unknown gets no sentence; the
 * thread page says what is off there.
 */
class PublicRepoSentence
{
    /**
     * Matches the last paragraph of a reply when it is this sentence, one line for each public repo of a request.
     */
    private const TRAILING_PATTERN = '/\n\n((?:[^\n]* (?:is a public repo|are public repos), so Yak works [^\n]*(?:\n|$))+)$/';

    /**
     * The sentence for a task, or null when no repo of the request is known to be public. Once the task has a thread,
     * the thread's own flag decides for a request about one repo. `$otherRepos` are the repos of the same request
     * that run as tasks of their own; each public one gets a line.
     *
     * @param  list<string>  $otherRepos
     */
    public static function for(YakTask $task, array $otherRepos = []): ?string
    {
        $slugs = array_values(array_unique(array_filter(
            [$task->repo, ...$otherRepos],
            fn (string $slug): bool => $slug !== '' && $slug !== 'unknown',
        )));
        $publicSlugs = Repository::query()->whereIn('slug', $slugs)->get()
            ->filter(fn (Repository $repository): bool => ! $repository->is_workspace && $repository->github_visibility === GitHubVisibility::Public)
            ->pluck('slug')
            ->all();
        $thread = $task->thread;

        if ($publicSlugs === [] || ($otherRepos === [] && $thread !== null && ! $thread->hasPublicRepoLimits())) {
            return null;
        }

        if ($otherRepos !== []) {
            return implode("\n", array_map(fn (string $slug): string => "{$slug} is a public repo, so Yak works on it with limited access, and that pull request is public.", array_values(array_intersect($slugs, $publicSlugs))));
        }

        return "{$publicSlugs[0]} is a public repo, so Yak works with limited access: private repos and connections are off, and the pull request is public.";
    }

    /**
     * The reply with the sentence as its own paragraph after it, or the reply alone when there is no sentence.
     */
    public static function appendTo(string $message, ?string $sentence): string
    {
        return $sentence === null ? $message : rtrim($message) . "\n\n" . $sentence;
    }

    /**
     * A reply split into its text and the trailing sentence, so a channel can give the sentence a block of its own.
     *
     * @return array{0: string, 1: ?string}
     */
    public static function split(string $message): array
    {
        if (preg_match(self::TRAILING_PATTERN, $message, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            return [$message, null];
        }

        return [substr($message, 0, $matches[0][1]), rtrim($matches[1][0])];
    }
}
