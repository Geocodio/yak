<?php

namespace App\Services\Threads;

use App\Enums\TeleportState;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadVisibility;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\CoOwner\PushHold;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Opening a pull request from a thread publishes its branch and a description
 * written from the conversation, so anything not visible to the whole team
 * needs an explicit acknowledgement first. A child follows its root. Every push and every pull request of a thread goes
 * through {@see publish()}.
 */
class ThreadPublishGuard
{
    public const string ACKNOWLEDGEMENT_KEY = 'acknowledged_private_publish';

    public const string MESSAGE = 'This thread is private. Opening a pull request pushes its branch to GitHub.';

    public const string HELD_MESSAGE = 'These changes stay in the sandbox until the owner publishes them.';

    public static function requiresAcknowledgement(Thread $thread): bool
    {
        return $thread->effectiveVisibility() !== ThreadVisibility::Team;
    }

    /**
     * The sentence for somebody whom a private thread is shared with, so they know whom to ask.
     */
    public static function onlyOwnerCan(Thread $thread, string $action): string
    {
        return self::whyHeld($thread) . ' Only ' . self::ownerName($thread) . " can {$action}.";
    }

    /** Why the work waits, so the owner knows what a yes tells the readers of the pull request. */
    public static function whyHeld(Thread $thread): string
    {
        $closed = app(RepositoryPeople::class)->closedToPullRequestReaders($thread);
        $isPrivate = self::requiresAcknowledgement($thread);

        if ($closed === []) {
            return 'This thread is private.';
        }

        return ($isPrivate ? 'This thread is private, and it holds text of ' : 'This thread holds text of ') . Arr::join($closed, ', ', ' and ') . ', which not everybody who can read its pull request can open on GitHub.';
    }

    public static function ownerName(Thread $thread): string
    {
        return User::query()->whereKey($thread->effectiveOwnerUserId())->value('name') ?? 'its owner';
    }

    /**
     * Whether a private thread still needs its owner's confirmation. One on the main thread counts for the whole family,
     * one on a sub-thread for that sub-thread. The build of an idea needs it for the team as well while its pull request
     * would tell somebody about a repository they cannot open: after it was shared, or after it got another repository.
     */
    public static function waitsForOwner(Thread $thread): bool
    {
        return $thread->publish_acknowledged_at === null
            && $thread->rootThread()->publish_acknowledged_at === null
            && self::needsConfirmation($thread);
    }

    private static function needsConfirmation(Thread $thread): bool
    {
        return self::requiresAcknowledgement($thread) || app(RepositoryPeople::class)->closedToPullRequestReaders($thread) !== [];
    }

    /**
     * A private family sends nothing to GitHub until its owner confirmed it. A thread that its owner moves between a
     * computer and Yak travels through its branch on GitHub, so that move lets this one thread push.
     */
    public static function holdsBack(Thread $thread): bool
    {
        return self::waitsForOwner($thread) && ! Teleport::query()
            ->where('thread_id', $thread->id)
            ->where('user_id', $thread->effectiveOwnerUserId())
            ->whereNotIn('state', [TeleportState::Cancelled, TeleportState::Failed, TeleportState::Expired])
            ->exists();
    }

    /**
     * The one way from a thread to GitHub. Runs the push or opens the pull request, or leaves the commits where they are
     * and says so on the thread. False when it was held back.
     *
     * @param  Thread|null  $thread  Null for a task without a thread, which nobody can make private.
     * @param  string|null  $repo  The repository that is pushed when it is not the primary one. A thread without limits never publishes a repository that is public or whose visibility is unknown.
     * @param  Closure(): mixed  $publish
     */
    public static function publish(?Thread $thread, Closure $publish, ?string $repo = null): bool
    {
        if ($thread?->lostPrivateAccess() === true) {
            return false;
        }

        if ($thread !== null && $repo !== null && strcasecmp($repo, $thread->repo) !== 0 && ! $thread->hasPublicRepoLimits() && app(RepositoryMix::class)->isPublic($repo)) {
            return false;
        }

        if ($thread !== null && self::hold($thread)) {
            return false;
        }

        if ($thread?->fresh()?->sandbox_state !== ThreadSandboxState::Running) {
            $publish();

            return true;
        }

        $credentials = app(ThreadGitHubCredentials::class);
        $push = app(PushHold::class)->applies($thread) ? $credentials->startPush($thread) : null;

        try {
            // While the work waited for the owner, the sandbox had a token that only reads.
            if ($push === null) {
                $credentials->ensureFresh($thread);
            }

            $publish();
        } finally {
            if ($push !== null) {
                $credentials->endPush($thread, $push);
            }
        }

        return true;
    }

    /**
     * Records on a held thread that its sandbox has commits that GitHub does not have. False when nothing holds it back.
     */
    public static function hold(Thread $thread): bool
    {
        if (! self::holdsBack($thread)) {
            return false;
        }

        $isNew = $thread->getOriginal('unpushed_commits_error') !== self::HELD_MESSAGE;
        $thread->forceFill(['unpushed_commits_error' => self::HELD_MESSAGE, 'unpushed_commits_attempts' => UnpushedCommits::SWEEP_ATTEMPTS, 'unpushed_commits_at' => now()])->save();

        // The main thread asks for the whole family, so its open pages load the question.
        if ($isNew) {
            ThreadPageRevision::bump($thread->rootThread()->id);
        }

        return true;
    }

    /**
     * Whether commits of this thread wait in its sandbox for the owner.
     */
    public static function hasHeldWork(Thread $thread): bool
    {
        return $thread->unpushed_commits_error === self::HELD_MESSAGE && self::holdsBack($thread);
    }

    /**
     * Records the owner's confirmation, so the thread and the sub-threads it covers may push. Held commits stay marked
     * until the push: the sandbox has the only copy of them, so the work is not finished before.
     */
    public static function acknowledge(Thread $thread): void
    {
        if ($thread->publish_acknowledged_at !== null || ! self::needsConfirmation($thread)) {
            return;
        }

        $failedPush = $thread->unpushed_commits_error === self::HELD_MESSAGE ? [] : ['unpushed_commits_error' => null, 'unpushed_commits_attempts' => 0, 'unpushed_commits_at' => null];
        $thread->forceFill(['publish_acknowledged_at' => now(), ...$failedPush])->save();
        ThreadPageRevision::bump($thread->rootThread()->id);
    }

    /**
     * A thread starts to change a repository. The owner agreed for the repositories it had, so when readers of this one
     * cannot open what the family holds from elsewhere, Yak asks again.
     */
    public static function repositoryIsChanged(ThreadRepository $repository): void
    {
        $people = app(RepositoryPeople::class);
        $thread = $repository->thread()->withoutGlobalScopes()->first();

        if ($thread !== null && $people->closedToReadersOf([$repository->repo], [], $people->readsOf($thread)) !== []) {
            self::askAgain($thread);
        }
    }

    /** Takes the owner's confirmation back for the whole family, and the tokens that push out of its running sandboxes. */
    public static function askAgain(Thread $thread): void
    {
        $root = $thread->rootThread();
        Thread::query()->withoutGlobalScopes()->where(fn ($family) => $family->whereKey($root->id)->orWhere('root_thread_id', $root->id))->update(['publish_acknowledged_at' => null]);
        ThreadPageRevision::bump($root->id);
        app(ThreadSharing::class)->syncSandboxKeys($root);
    }

    /**
     * @throws ValidationException
     */
    public static function assertAcknowledged(Thread $thread, bool $acknowledged): void
    {
        if (self::requiresAcknowledgement($thread) && ! $acknowledged) {
            throw ValidationException::withMessages([self::ACKNOWLEDGEMENT_KEY => self::MESSAGE]);
        }
    }
}
