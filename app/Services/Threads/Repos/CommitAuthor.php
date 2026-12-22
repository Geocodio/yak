<?php

namespace App\Services\Threads\Repos;

use App\Channels\GitHub\PullRequestAuthor;
use App\Channels\GitHub\YakPullRequests;
use App\DataTransferObjects\TurnSpeaker;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\IncusSandboxManager;
use App\Services\Ssh\ShellGitHubCredentials;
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
        // Work is also committed after its turn ended, so the latest turn counts when none is active.
        $turn = ThreadTurns::activeTurn($thread) ?? TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();
        $requester = $turn === null ? TurnSpeaker::nobody() : TurnRequester::of($turn);

        // Somebody without a Yak account asked, and nobody else gets that work under their name.
        if ($requester->user === null && (filled($requester->name) || in_array($requester->source, TurnSpeaker::OUTSIDE_SOURCES, true))) {
            return null;
        }

        // The turn of an automation names the person who owns it, who did not ask for this work.
        $isYaksTurn = $requester->user === null || $requester->source === PendingSteeringMessage::AUTOMATION_SOURCE;
        $person = $isYaksTurn ? PullRequestAuthor::forThread($thread) : $requester->user;

        // A teleported thread knows the git identity its creator uses on their own computer. Its email address stays out of public repos.
        if (($isYaksTurn || $person?->id === $thread->created_by_user_id) && filled($thread->git_author_name) && filled($thread->git_author_email) && ! $thread->hasPublicRepoLimits()) {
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
            app(IncusSandboxManager::class)->configureGitIdentity($this->sandboxes->containerName($thread), self::for($thread));
        } catch (Throwable $exception) {
            Log::warning('Setting the commit author in the sandbox failed', ['thread' => $thread->id, 'error' => $exception->getMessage()]);
        }
    }
}
