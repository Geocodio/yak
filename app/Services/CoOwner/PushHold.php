<?php

namespace App\Services\CoOwner;

use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadRequesters;

/**
 * Whether Claude must leave every push and pull request of a thread to Yak. The co-owner gate looks at a change before
 * its pull request opens, so while somebody without write access asked in the thread, or an outside text alone directs it, the
 * sandbox gets no token that could go around the gate. It reads stored data only: it answers in requests and on every turn.
 */
class PushHold
{
    public function __construct(
        private readonly ThreadRequesters $requesters,
        private readonly RepositoryPeople $people,
        private readonly OutsideText $outsideText,
    ) {}

    public function applies(Thread $thread): bool
    {
        $repositories = $this->gatedRepositories($thread);

        if ($repositories === []) {
            return false;
        }

        if ($this->outsideText->directs($thread)) {
            return true;
        }

        $asked = $this->requesters->everyoneWhoAskedIn($thread, countsAlerts: false);

        // Other work that nobody asked for has no person whose access could be too low.
        return array_any($repositories, fn (Repository $repository): bool => $asked->contains(
            fn (array $requester): bool => ! $this->mayWrite($requester['user'], $repository),
        ));
    }

    /**
     * Whether a request of this person ends the right of Claude to push, which the tokens in the sandbox do not know yet.
     * `$author` is null for somebody whom Yak cannot match to a person.
     */
    public function startsWith(Thread $thread, ?User $author): bool
    {
        return array_any($this->gatedRepositories($thread), fn (Repository $repository): bool => ! $this->mayWrite($author, $repository))
            && (! $this->applies($thread) || ! $this->areTokensCurrent($thread));
    }

    /**
     * The same for a text that no person wrote in the thread, such as the answer that Claude gives from another thread. It
     * can pass on what an outsider wrote, whatever name it carries.
     */
    public function startsWithForeignText(Thread $thread): bool
    {
        return $this->gatedRepositories($thread) !== []
            && $this->outsideText->started($thread)
            && (! $this->applies($thread) || ! $this->areTokensCurrent($thread));
    }

    /**
     * Whether Claude may not push any more while the sandbox still has a token that does. A text that no person wrote and
     * that waits for this thread counts already: it can pass on what an outsider wrote.
     */
    public function waitsForTokens(Thread $thread): bool
    {
        return $this->applies($thread) && ! $this->areTokensCurrent($thread);
    }

    private function areTokensCurrent(Thread $thread): bool
    {
        return app(ThreadGitHubCredentials::class)->isCurrent($thread);
    }

    private function mayWrite(?User $user, Repository $repository): bool
    {
        $permission = $user === null ? null : $this->people->permission($user, $repository);

        return $permission instanceof RepositoryPermission && $permission->canWrite();
    }

    /**
     * One git token serves every repository of the thread, so the ones it only reads as context count too.
     *
     * @return list<Repository>
     */
    private function gatedRepositories(Thread $thread): array
    {
        $slugs = [$thread->repo, ...$thread->repositories()->pluck('repo')->all()];

        return array_values(Repository::query()->withoutVisibilityScope()->selectable()->whereIn('slug', $slugs)->get()
            ->filter(fn (Repository $repository): bool => $repository->storedSettings()->coOwnerGateMode() === 'enforce')
            ->all());
    }
}
