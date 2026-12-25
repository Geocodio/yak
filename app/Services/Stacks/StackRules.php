<?php

namespace App\Services\Stacks;

use App\DataTransferObjects\RepositoryAccessResult;
use App\Enums\RepositoryRole;
use App\Enums\ThreadKind;
use App\Enums\ThreadOwnerSide;
use App\Exceptions\StackRuleViolation;
use App\Exceptions\ThreadActionRefused;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\Repos\RepositoryCardPublisher;
use App\Services\Threads\ThreadAccess;

/**
 * Who may spawn and who may talk to whom inside a stack. Every refusal is a
 * StackRuleViolation whose message goes back to Claude as the tool result.
 */
class StackRules
{
    public function assertMaySpawn(Thread $parent): void
    {
        $violation = $this->spawnViolation($parent);

        if ($violation !== null) {
            throw $violation;
        }
    }

    /**
     * The refusal a person sees for adding a sub-thread to `$parent`, or null
     * when it is allowed. Shares its rule list with `assertMaySpawn()`.
     */
    public function refusalForSpawn(Thread $parent, ?User $actor): ?ThreadActionRefused
    {
        if (! app(ThreadAccess::class)->canDrive($actor, $parent->rootThread())) {
            return new ThreadActionRefused('forbidden', 'You do not have access to this.', [], 403);
        }

        return $this->spawnViolation($parent)?->toRefusal();
    }

    private function spawnViolation(Thread $parent): ?StackRuleViolation
    {
        if ($parent->isChild()) {
            return new StackRuleViolation(
                'Sub-threads cannot spawn their own sub-threads.',
                ThreadActionRefused::SUB_THREAD_CANNOT_SPAWN,
                'A sub-thread cannot start sub-threads of its own. Add it to the main thread instead.',
                ['parentId' => $parent->rootThread()->public_id],
            );
        }

        if (! $parent->hasRepository()) {
            return new StackRuleViolation(
                'This thread has no repository yet, so it cannot spawn sub-threads.',
                ThreadActionRefused::NO_REPOSITORY,
                ThreadActionRefused::NO_REPOSITORY_SENTENCE,
            );
        }

        if (! $parent->isOpen()) {
            return new StackRuleViolation(
                'This thread is closed, so it cannot spawn sub-threads.',
                ThreadActionRefused::THREAD_CLOSED,
                'This thread is closed, so it cannot start sub-threads.',
            );
        }

        if ($parent->owner_side === ThreadOwnerSide::Device) {
            return new StackRuleViolation(
                'Teleport this session to Yak first.',
                ThreadActionRefused::THREAD_OWNED_BY_DEVICE,
                'Your computer is working on this thread. Hand it back to Yak before adding a sub-thread.',
            );
        }

        if ($parent->stack_stopped_at !== null) {
            return new StackRuleViolation(
                'This stack was stopped, so it cannot spawn sub-threads.',
                ThreadActionRefused::STACK_STOPPED,
                'This stack was stopped, so it cannot start sub-threads.',
            );
        }

        $maxChildren = (int) config('yak.threads.max_children');
        $count = Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $parent->id)->count();

        if ($count >= $maxChildren) {
            return new StackRuleViolation(
                "A thread can have at most {$maxChildren} sub-threads.",
                ThreadActionRefused::STACK_FULL,
                "This thread has started {$count} of {$maxChildren} sub-threads, the most one thread can have.",
                ['count' => $count, 'max' => $maxChildren],
            );
        }

        return null;
    }

    /**
     * The slug of the other repository a child should build in, or null when
     * the child stays in the parent's repo. With `$showsAccessCard`, a repository Yak can't reach also gets the card
     * that connects it; a person's own sub-thread and a plan part only get the refusal.
     */
    public function resolveChildRepo(Thread $parent, ThreadKind $kind, ?string $repo, bool $showsAccessCard = false): ?string
    {
        $repo = trim((string) $repo);

        if ($repo === '') {
            return null;
        }

        if (! in_array($kind, [ThreadKind::Implement, ThreadKind::Research], true)) {
            throw new StackRuleViolation('Only implement and research sub-threads take a repo.', personMessage: 'Only an implement or research sub-thread works in a repository of its own.', field: 'repo');
        }

        $lowered = mb_strtolower($repo);
        $slug = Repository::selectable()->where(fn ($match) => $match->whereRaw('lower(slug) = ?', [$lowered])->orWhereRaw('lower(github_full_name) = ?', [$lowered]))->value('slug');

        if (! is_string($slug)) {
            if (preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo) !== 1) {
                throw new StackRuleViolation("{$repo} is not a repository. Give it as owner/name.", personMessage: "{$repo} is not a repository. Give it as owner/name.", field: 'repo');
            }

            $this->refuseUnlessEveryoneCanOpen($parent, $repo);
            $refusal = $this->publicRepoRefusal($parent, $repo);

            if ($refusal !== null) {
                throw new StackRuleViolation($refusal, personMessage: $refusal, field: 'repo');
            }

            $this->refuse($parent, $repo, app(RepositoryAccess::class)->check($repo, $parent), $showsAccessCard);
        }

        if ($slug === $parent->repo) {
            return null;
        }

        $this->refuseUnlessEveryoneCanOpen($parent, $slug);
        $refusal = $this->publicRepoRefusal($parent, $slug);

        if ($refusal !== null) {
            throw new StackRuleViolation($refusal, personMessage: $refusal, field: 'repo');
        }

        // Research works in the sandbox of its parent; an implement sub-thread has a sandbox and tokens of its own.
        $otherAccount = $kind === ThreadKind::Research ? app(RepositoryMix::class)->otherAccountInThread($parent, $slug) : null;

        if ($otherAccount !== null) {
            throw new StackRuleViolation($otherAccount, personMessage: $otherAccount, field: 'repo');
        }

        $access = app(RepositoryAccess::class)->check($slug, $parent);

        if (! $access->allowed) {
            $this->refuse($parent, $slug, $access, $showsAccessCard);
        }

        return $slug;
    }

    /**
     * A sub-thread works for everyone who asked in the family, so each of them must be able to open its repository on
     * GitHub. This comes before any answer about the repository, and shows no card.
     */
    private function refuseUnlessEveryoneCanOpen(Thread $parent, string $slug): void
    {
        $refusal = app(RepositoryAccess::class)->refusalForThread($parent, $slug);

        if ($refusal !== null) {
            throw new StackRuleViolation($refusal, personMessage: $refusal, field: 'repo');
        }
    }

    /**
     * Refuses a repository Yak can't reach. For Claude's own request it also shows the thread's people the card that
     * gets the repository connected, and tells Claude to wait for it.
     */
    private function refuse(Thread $parent, string $slug, RepositoryAccessResult $access, bool $showsAccessCard): never
    {
        $reason = $access->reason ?? "Yak cannot reach {$slug}.";

        if (! $showsAccessCard) {
            throw new StackRuleViolation($reason, personMessage: $reason, field: 'repo');
        }

        app(RepositoryCardPublisher::class)->publishDenied($parent->id, $slug, RepositoryRole::Changes->value, null, $access);

        throw new StackRuleViolation($access->agentMessage($slug), personMessage: $reason, field: 'repo');
    }

    /**
     * Why a sub-thread may not work in `$slug` because of who can read it, or null. A sub-thread of a limited thread
     * works in its parent's repo only. A thread without limits may send a sub-thread to a public repo: it is limited,
     * and the text that it gets waits for a person.
     */
    public function publicRepoRefusal(Thread $parent, string $slug): ?string
    {
        return $slug !== $parent->repo && $parent->hasPublicRepoLimits() ? RepositoryMix::SUB_THREADS_STAY : null;
    }

    public function inSameStack(Thread $first, Thread $second): bool
    {
        return $this->rootId($first) === $this->rootId($second);
    }

    /**
     * Finds a thread of the sender's stack by name, `parent` or id.
     */
    public function resolveTarget(Thread $from, string $to): Thread
    {
        $to = trim($to);
        $stack = Thread::query()->withoutGlobalScopes()
            ->where(fn ($query) => $query->whereKey($this->rootId($from))->orWhere('root_thread_id', $this->rootId($from)));

        if ($to === 'parent') {
            $target = $from->isChild() ? (clone $stack)->whereKey($from->parent_thread_id)->first() : null;
        } elseif (ctype_digit($to)) {
            $target = (clone $stack)->whereKey((int) $to)->first();
        } else {
            $target = (clone $stack)->where('name', $to)->first() ?? (clone $stack)->whereNull('parent_thread_id')->where('title', $to)->first();
        }

        return $target ?? throw new StackRuleViolation("No thread \"{$to}\" in this stack. Use list_threads to see the stack.");
    }

    public function assertMaySend(Thread $from, Thread $to): void
    {
        if ($from->is($to)) {
            throw new StackRuleViolation('A thread cannot message itself.');
        }

        if (! $this->inSameStack($from, $to)) {
            throw new StackRuleViolation('That thread is not in this stack.');
        }

        if (! $to->isOpen()) {
            throw new StackRuleViolation('That thread is closed.');
        }
    }

    private function rootId(Thread $thread): int
    {
        return $thread->root_thread_id ?? $thread->id;
    }
}
