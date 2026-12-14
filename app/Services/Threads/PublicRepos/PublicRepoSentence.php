<?php

namespace App\Services\Threads\PublicRepos;

use App\Enums\GitHubVisibility;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use Illuminate\Support\Arr;

/**
 * The fixed sentence that tells a person, in the first reply of a channel, that a request is about a public repo.
 * It is never generated: it goes after the generated text. A repo whose visibility is unknown gets no sentence; the
 * thread page says what is off there.
 */
class PublicRepoSentence
{
    /**
     * The sentence for a task, or null when no repo of the request is known to be public. Once the task has a thread,
     * the thread's own flag decides for a request about one repo. `$otherRepos` are the repos of the same request
     * that run as tasks of their own.
     *
     * @param  list<string>  $otherRepos
     */
    public static function for(YakTask $task, array $otherRepos = []): ?string
    {
        $thread = $task->thread;
        $slugs = array_values(array_unique(array_filter(
            [$task->repo, ...$otherRepos, ...($thread === null ? [] : ThreadRepository::query()->where('thread_id', $thread->id)->pluck('repo')->all())],
            fn (mixed $slug): bool => is_string($slug) && $slug !== '' && $slug !== 'unknown',
        )));
        $repositories = Repository::query()->whereIn('slug', $slugs)->get();
        $publicSlugs = $repositories->filter(fn (Repository $repository): bool => ! $repository->is_workspace && $repository->github_visibility === GitHubVisibility::Public)->pluck('slug')->all();

        if ($publicSlugs === [] || ($thread !== null && count($slugs) === 1 && ! $thread->hasPublicRepoLimits())) {
            return null;
        }

        $names = Arr::join($publicSlugs, ', ', ' and ');

        if (count($publicSlugs) < count($slugs)) {
            return "{$names} is a public repo, so its part runs in its own sub-thread with limited access, and that pull request is public.";
        }

        return (count($publicSlugs) === 1 ? "{$names} is a public repo" : "{$names} are public repos") . ', so Yak works with limited access: private repos and connections are off, and the pull request is public.';
    }

    /**
     * The reply with the sentence as its own paragraph after it, or the reply alone when there is no sentence.
     */
    public static function appendTo(string $message, ?string $sentence): string
    {
        return $sentence === null ? $message : rtrim($message) . "\n\n" . $sentence;
    }
}
