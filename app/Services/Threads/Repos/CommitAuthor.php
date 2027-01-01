<?php

namespace App\Services\Threads\Repos;

use App\Channels\GitHub\PullRequestAuthor;
use App\Channels\GitHub\YakPullRequests;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Ssh\ShellGitHubCredentials;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Decides whose name the commits of a thread carry: the person the latest turn works for, else the person who started
 * the thread. Work with no person behind it (a Sentry alert, an automation) or asked for by somebody without a Yak account is Yak's. Yak stays the committer of every
 * commit, which is how {@see YakPullRequests::isYakCommit()} knows what Yak wrote.
 */
class CommitAuthor
{
    public function __construct(private readonly SandboxManager $sandboxes) {}

    /** @return array{0: string, 1: string}|null the name and email, or null when the work is Yak's own */
    public static function for(Thread $thread): ?array
    {
        $person = self::person($thread);

        // A teleported thread knows the git identity its creator uses on their own computer. Its email address stays out of public repos.
        if ($person !== null && $person->id === $thread->created_by_user_id && filled($thread->git_author_name) && filled($thread->git_author_email) && ! $thread->hasPublicRepoLimits()) {
            return [$thread->git_author_name, $thread->git_author_email];
        }

        return self::ofUser($person);
    }

    /**
     * Null for a person without a linked GitHub account: GitHub could not show the commit as theirs, and their email
     * address would become public.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function ofUser(?User $person): ?array
    {
        return $person !== null && $person->hasLinkedGitHub() && filled($person->github_login)
            ? ShellGitHubCredentials::gitIdentity($person)
            : null;
    }

    /** @return list<string> the `-c` arguments that make one git command commit as the author, with Yak as committer */
    public static function gitArguments(Thread $thread): array
    {
        $yak = [(string) config('yak.git_user_name'), (string) config('yak.git_user_email')];
        [$name, $email] = self::for($thread) ?? $yak;

        return ['-c', "user.name={$name}", '-c', "user.email={$email}", '-c', "committer.name={$yak[0]}", '-c', "committer.email={$yak[1]}"];
    }

    /** Sets the author for the commits the agent makes in a turn. A research sub-thread reads in its parent's sandbox and commits nothing. */
    public function install(Thread $thread): void
    {
        if (! $this->sandboxes instanceof IncusThreadSandboxManager || $thread->sharesParentSandbox()) {
            return;
        }

        try {
            app(SandboxServers::class)->assertReachable($thread->sandboxServer());
            app(IncusSandboxManager::class)->configureGitIdentity($this->sandboxes->containerName($thread), self::for($thread));
        } catch (Throwable $exception) {
            Log::warning('Setting the commit author in the sandbox failed', ['thread' => $thread->id, 'error' => $exception->getMessage()]);
        }
    }

    /** The person whose request the latest turn serves. Yak's own turns go on with the work of the person who started the thread or wrote the brief of the sub-thread. */
    private static function person(Thread $thread): ?User
    {
        // Work is also committed after its turn ended, so the latest turn counts when none is active.
        $turn = ThreadTurns::activeTurn($thread) ?? TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();

        // The turn of an automation names the person who owns it, who did not ask for this work.
        if ($turn !== null && TurnRequester::keepsAutomationLimits($turn)) {
            return null;
        }

        if ($thread->isChild()) {
            return ActiveRequester::ofSubThread($thread, $turn);
        }

        $starter = PullRequestAuthor::forThread($thread);

        return $turn === null ? $starter : ActiveRequester::writerOf($turn, $starter);
    }
}
