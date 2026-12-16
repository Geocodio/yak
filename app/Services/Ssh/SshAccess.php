<?php

namespace App\Services\Ssh;

use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Files\LockedFilePath;
use App\Services\Threads\Repos\ThreadGhIdentity;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Collection;

/**
 * Who may open a shell in which sandbox: whoever may drive the thread, while it is open, lives on the Yak side and
 * still has a sandbox. Everyone else gets no key line, so the jump host refuses them before any sandbox is reached.
 */
class SshAccess
{
    public const MAX_SANDBOXES_PER_KEY = 200;

    public function __construct(private ThreadAccess $access) {}

    public function canOpenShell(?User $user, Thread $thread): bool
    {
        return $this->denial($user, $thread) === null;
    }

    /**
     * @return 'not_found'|'thread_closed'|'thread_owned_by_device'|'sandbox_destroyed'|'no_sandbox'|'person_turn'|null
     */
    public function denial(?User $user, Thread $thread): ?string
    {
        return match (true) {
            ! $this->access->canSee($user, $thread) => 'not_found',
            $thread->status !== ThreadStatus::Open => 'thread_closed',
            $thread->owner_side !== ThreadOwnerSide::Yak => 'thread_owned_by_device',
            in_array($thread->sandbox_state, [ThreadSandboxState::Destroyed, ThreadSandboxState::Destroying], true) => 'sandbox_destroyed',
            $thread->sandbox_state === ThreadSandboxState::None => 'no_sandbox',
            $this->isPersonTurnOfAnother($user, $thread) => 'person_turn',
            default => null,
        };
    }

    /**
     * The person whose GitHub account the sandbox's `gh` carries right now, or null. While it does, nobody else gets a
     * shell, because the account's token sits in a file the shell can read. A research sub-thread shares its parent's
     * sandbox, so the parent's turn decides.
     */
    public function turnPerson(Thread $thread): ?User
    {
        $holder = $thread->sharesParentSandbox() ? Thread::withoutGlobalScopes()->findOrFail($thread->parent_thread_id) : $thread;

        return ThreadGhIdentity::for($holder)->person;
    }

    /** The sentence a refused shell shows: whose turn it is and why only they may open one. */
    public static function personTurnSentence(string $name): string
    {
        return "{$name}'s turn is running. Yak is using {$name}'s GitHub account right now, so only {$name} can open a shell. Try again when the turn ends.";
    }

    /** Refuses a sandbox file view or save to anyone but the person whose turn holds the GitHub token. */
    public function assertNoShellLock(?User $user, Thread $thread): void
    {
        if ($this->isPersonTurnOfAnother($user, $thread)) {
            throw new LockedFilePath(self::personTurnSentence($this->turnPerson($thread)?->name ?? 'Someone'));
        }
    }

    private function isPersonTurnOfAnother(?User $user, Thread $thread): bool
    {
        $person = $this->turnPerson($thread);

        return $person !== null && $person->id !== $user?->id;
    }

    /**
     * @return Collection<int, Thread>
     */
    public function drivableThreads(User $user): Collection
    {
        return $this->access->scopeVisibleTo(Thread::withoutGlobalScopes()->with('root'), $user)
            ->where('status', ThreadStatus::Open->value)
            ->where('owner_side', ThreadOwnerSide::Yak->value)
            ->whereNotIn('sandbox_state', [ThreadSandboxState::None->value, ThreadSandboxState::Destroying->value, ThreadSandboxState::Destroyed->value])
            ->orderBy('id')
            ->get()
            ->filter(fn (Thread $thread): bool => $this->access->canDrive($user, $thread) && ! $this->isPersonTurnOfAnother($user, $thread))
            ->values();
    }

    /**
     * People with at least one key who may drive the thread.
     *
     * @return Collection<int, User>
     */
    public function drivers(Thread $thread): Collection
    {
        $person = $this->turnPerson($thread);

        return User::query()->whereHas('sshKeys')->orderBy('id')->get()
            ->filter(fn (User $user): bool => $this->access->canDrive($user, $thread) && ($person === null || $person->id === $user->id))
            ->values();
    }

    /**
     * One line for the presented key. sshd honours only the first matching line, so every reachable sandbox is a
     * permitopen option on that one line.
     *
     * @return list<string>
     */
    public function authorizedKeyLines(string $fingerprint): array
    {
        $key = app(SshKeyDirectory::class)->keyForFingerprint($fingerprint);
        $user = $key?->user;

        if ($key === null || $user === null) {
            return [];
        }

        $threads = $this->drivableThreads($user)->take(self::MAX_SANDBOXES_PER_KEY);

        if ($threads->isEmpty()) {
            return [];
        }

        $options = $threads->map(fn (Thread $thread): string => 'permitopen="' . SandboxSshAddress::for($thread) . ':22"')->implode(',');

        return ["restrict,port-forwarding,{$options} {$key->public_key}"];
    }
}
