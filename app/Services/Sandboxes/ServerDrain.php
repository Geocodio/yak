<?php

namespace App\Services\Sandboxes;

use App\Enums\SandboxServerState;
use App\Enums\SandboxWarmupState;
use App\Enums\ThreadSandboxState;
use App\Jobs\Sandboxes\DrainSandboxJob;
use App\Jobs\Threads\DeleteWarmSandboxJob;
use App\Jobs\Threads\HandOutSandboxPlacesJob;
use App\Models\SandboxServer;
use App\Models\SandboxWarmup;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Preview\ThreadPreviewActivity;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\WipPreserver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Empties a runner server before somebody restarts or removes it. Running turns and PR reviews finish, and the idle
 * sandboxes are saved and deleted a few at a time. A thread gets a new sandbox on another server when it continues.
 *
 * @phpstan-type HeldThread array{id: int, title: string, url: ?string, reason: string}
 * @phpstan-type Drain array{working: int, idle: int, reviews: int, held: list<HeldThread>}
 */
class ServerDrain
{
    private const int AT_ONCE = 3;

    /** A job can wait behind long reviews. One that waits longer than this counts as lost and ends when it starts. */
    private const int QUEUED_SECONDS = 6 * 3600;

    /** A job that runs for this long is lost. Longer than one job may take. */
    private const int SAVING_SECONDS = DrainSandboxJob::TIMEOUT_SECONDS + 300;

    private const int PUBLIC_RETRY_SECONDS = 3600;

    private const int RETRY_SECONDS = 600;

    /** Traffic to a preview would hold the server up without an end. */
    private const int PREVIEW_MINUTES = 30;

    /** Why the last try left the sandbox where it is. */
    private const string PUBLIC_NOW = 'public';

    private const string FAILED = 'failed';

    /** Something else had the sandbox, or it was tried too soon. */
    private const string LATER = 'later';

    /** {@see LATER} twice in a row, which a person should know about. */
    private const string STUCK = 'stuck';

    public function __construct(
        private readonly SandboxServers $servers,
        private readonly SandboxPlacement $placement,
        private readonly ThreadSandbox $sandboxes,
        private readonly ThreadPreviewActivity $previews,
        private readonly ThreadPreviewDevServer $previewServer,
    ) {}

    /** A second press keeps the time of the first one. */
    public function start(SandboxServer $server): void
    {
        SandboxServer::query()->whereKey($server->id)->where('state', SandboxServerState::Active)
            ->update(['state' => SandboxServerState::Draining, 'draining_since' => now()]);
    }

    public function stop(SandboxServer $server): void
    {
        $server->update(['state' => SandboxServerState::Active, 'draining_since' => null]);
        HandOutSandboxPlacesJob::dispatch();
    }

    /** One step of the drain. It runs each minute, so a deploy or a lost job only delays it. */
    public function advance(SandboxServer $server): void
    {
        if ($server->state !== SandboxServerState::Draining || ! $this->answers($server->name)) {
            return;
        }

        // Two runs at once would both count the free places.
        Cache::lock("server-drain:advance:{$server->name}", 60)->get(function () use ($server): void {
            $this->deleteWarm($server->name);
            $this->queueNext($server);
        });
    }

    private function queueNext(SandboxServer $server): void
    {
        $threads = $this->threadsOn($server->name);
        $free = self::AT_ONCE - $threads->filter(fn (Thread $thread): bool => Cache::has(self::markKey($thread->id)))->count();

        foreach ($threads as $thread) {
            if ($free <= 0) {
                return;
            }

            $mark = Str::random();

            if ($this->mayGo($thread, $server) && Cache::add(self::markKey($thread->id), $mark, self::QUEUED_SECONDS)) {
                DrainSandboxJob::dispatch($thread->id, $server->name, $mark);
                $free--;
            }
        }
    }

    /**
     * Runs in {@see DrainSandboxJob}. The drain can have ended and the thread can work again since it was queued. The mark
     * says which job the drain waits for: any other one, and a second delivery of the same one, ends at once.
     */
    public function removeSandbox(int $threadId, string $name, string $mark): void
    {
        if (! $this->hasMark($threadId, $mark) || ! Cache::add("server-drain:started:{$mark}", true, self::SAVING_SECONDS)) {
            return;
        }

        Cache::put(self::markKey($threadId), $mark, self::SAVING_SECONDS);

        try {
            $server = SandboxServer::query()->where('name', $name)->first();
            $thread = $this->find($threadId, $name);

            if ($server?->state !== SandboxServerState::Draining || $thread === null || ! $this->answers($name) || ! $this->mayGo($thread, $server)) {
                return;
            }

            $this->sandboxes->destroy($thread, isStrict: true);
            $left = $this->find($threadId, $name);

            // While somebody uses it, that is the reason.
            if ($left !== null && $this->mayGo($left, $server)) {
                $this->rememberWhyItStays($left);
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->removalFailed($threadId, $mark);
        } finally {
            $this->removeMark($threadId, $mark);
        }
    }

    public function removalFailed(int $threadId, string $mark): void
    {
        if ($this->removeMark($threadId, $mark)) {
            Cache::put(self::keptKey($threadId), self::FAILED, self::RETRY_SECONDS);
        }
    }

    private function hasMark(int $threadId, string $mark): bool
    {
        return Cache::get(self::markKey($threadId)) === $mark;
    }

    private function removeMark(int $threadId, string $mark): bool
    {
        return $this->hasMark($threadId, $mark) && Cache::forget(self::markKey($threadId));
    }

    public function isEmpty(string $server): bool
    {
        return $this->withSandboxOn($server)->doesntExist()
            && $this->startsOn($server)->doesntExist()
            && $this->warmOn($server)->doesntExist()
            && ! isset($this->placement->reviewCounts()[$server]);
    }

    /** The sandboxes that a drain would save and delete. */
    public function sandboxCount(string $server): int
    {
        return $this->threadsOn($server)->count();
    }

    /**
     * What is left on the server, as this person may see it.
     *
     * @return Drain
     */
    public function status(string $server, User $viewer): array
    {
        // shortcut: some queries per thread, batch isSandboxBusy() when a draining server holds hundreds of sandboxes.
        $working = $this->startsOn($server)->count();
        $idle = $this->warmOn($server)->count();
        $held = [];
        $row = SandboxServer::query()->where('name', $server)->first();

        foreach ($this->threadsOn($server) as $thread) {
            if ($thread->isSandboxBusy() || $this->isAboutToWake($thread)) {
                $working++;

                continue;
            }

            $canSee = app(ThreadAccess::class)->canSee($viewer, $thread);
            $reason = $this->reason($thread, $row, $canSee);

            if ($reason === null) {
                $idle++;
            } else {
                $held[] = [
                    'id' => $thread->id,
                    'title' => $canSee ? ($thread->title !== '' ? $thread->title : $thread->name) : $this->hiddenTitle($thread),
                    'url' => $canSee ? route('threads.show', $thread) : null,
                    'reason' => $reason,
                ];
            }
        }

        return [
            'working' => $working,
            'idle' => $idle,
            'reviews' => $this->placement->reviewCounts()[$server] ?? 0,
            'held' => $held,
        ];
    }

    private function mayGo(Thread $thread, SandboxServer $server): bool
    {
        return ! Cache::has(self::keptKey($thread->id))
            && WipPreserver::lastFailure($thread) === null
            && ! $this->waitsForOwner($thread)
            && ! $thread->isSandboxBusy()
            && $this->whoUsesIt($thread, $server) === null
            && ! $this->isAboutToWake($thread);
    }

    private function isAboutToWake(Thread $thread): bool
    {
        return Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->where(SandboxCapacity::tookPlace())->exists();
    }

    /** What somebody does in the sandbox outside a turn, from any thread that shares it. Null when nobody uses it. */
    private function whoUsesIt(Thread $thread, ?SandboxServer $server): ?string
    {
        $sharing = Thread::query()->withoutGlobalScopes()->where('sandbox_container', $thread->sandbox_container)->get();
        $waitsForPreview = $server?->draining_since?->gt(now()->subMinutes(self::PREVIEW_MINUTES)) === true;

        return match (true) {
            $sharing->contains(fn (Thread $sharer): bool => $this->sandboxes->hasOpenSession($sharer)) => 'A terminal or editor is open in it.',
            $sharing->contains(fn (Thread $sharer): bool => $this->sandboxes->isHeld($sharer)) => 'Yak still finishes work in it.',
            $waitsForPreview && ($this->previews->isActive($thread) || $sharing->contains(fn (Thread $sharer): bool => $this->previewServer->isStarting($sharer))) => 'Its preview is in use. Yak waits at most ' . self::PREVIEW_MINUTES . ' minutes for it.',
            default => null,
        };
    }

    /** A private thread has the only copy of its work here, and the sandbox is stopped already. */
    private function waitsForOwner(Thread $thread): bool
    {
        return $thread->sandbox_state === ThreadSandboxState::Stopped && ThreadPublishGuard::hasHeldWork($thread);
    }

    private function rememberWhyItStays(Thread $thread): void
    {
        [$why, $seconds] = match (true) {
            $thread->lostPrivateAccess() => [self::PUBLIC_NOW, self::PUBLIC_RETRY_SECONDS],
            default => [Cache::has(self::missedKey($thread->id)) ? self::STUCK : self::LATER, self::RETRY_SECONDS],
        };

        Cache::put(self::keptKey($thread->id), $why, $seconds);

        if ($why === self::LATER || $why === self::STUCK) {
            // Longer than the wait, so that the next try finds it.
            Cache::put(self::missedKey($thread->id), true, self::RETRY_SECONDS * 3);
        } else {
            Cache::forget(self::missedKey($thread->id));
        }
    }

    /** Null while nothing keeps the sandbox from going. */
    private function reason(Thread $thread, ?SandboxServer $server, bool $canSee): ?string
    {
        if (ThreadPublishGuard::hasHeldWork($thread)) {
            $owner = $this->ownerName($thread);

            return 'It has work that is not published. ' . ($owner === null ? 'Its owner' : Str::before($owner, ' ')) . ' can publish it, or delete the thread.';
        }

        return $this->whoUsesIt($thread, $server) ?? $this->notSaved($thread, $canSee) ?? match (Cache::get(self::keptKey($thread->id))) {
            self::PUBLIC_NOW => 'Its repository is public now, so Yak does not push its work. Delete the thread when nobody needs that work.',
            self::STUCK => 'Yak tried twice and could not delete its sandbox yet. Yak tries again in a few minutes.',
            self::FAILED => 'Yak could not delete its sandbox. Yak tries again in a few minutes.',
            default => null,
        };
    }

    /** Why the last try to save its work failed. The sentence and the wait both end with what {@see WipPreserver} remembers. */
    private function notSaved(Thread $thread, bool $canSee): ?string
    {
        $failure = WipPreserver::lastFailure($thread);

        return match (true) {
            $failure === null => null,
            WipPreserver::isPushedSinceFailure($thread) => 'Its work is pushed now. Yak tries again within an hour to delete its sandbox.',
            $failure === WipPreserver::WITHOUT_BRANCH => 'It has changed files that are not on a branch. They stay until the thread continues or is deleted.',
            $failure === WipPreserver::NOT_FOR_PUBLIC => 'It has work for another repository that is public, so Yak does not push that work. Delete the thread when nobody needs it.',
            // The error can name the branch, which says what a private thread is about.
            default => 'Yak could not push its work' . ($canSee ? $this->pushError($failure) : '') . '. Yak tries again every hour.',
        };
    }

    private function pushError(string $failure): string
    {
        $error = Str::squish((string) preg_replace('/^WIP .+? failed \(exit \d+\): /', '', $failure));

        return $error === '' ? '' : ': ' . rtrim(Str::limit($error, 200, '…', preserveWords: true), '.');
    }

    private function hiddenTitle(Thread $thread): string
    {
        $owner = $this->ownerName($thread);

        return ($thread->isPrivate() ? 'A private thread' : 'A thread') . ($owner === null ? ' that you cannot open' : " of {$owner}");
    }

    private function ownerName(Thread $thread): ?string
    {
        return User::query()->whereKey($thread->effectiveOwnerUserId())->value('name');
    }

    private function find(int $threadId, string $server): ?Thread
    {
        return $this->withSandboxOn($server)->whereKey($threadId)->first();
    }

    /**
     * One thread for each sandbox on the server, the one that is unused for the longest time first. A research sub-thread
     * works in the sandbox of its parent, which stands for both.
     *
     * @return Collection<int, Thread>
     */
    private function threadsOn(string $server): Collection
    {
        return $this->withSandboxOn($server)->orderBy('last_activity_at')->orderBy('id')->get()
            ->reject(fn (Thread $thread): bool => $thread->sharesParentSandbox())
            ->unique('sandbox_container')
            ->toBase()
            ->values();
    }

    /** @return Builder<Thread> */
    private function withSandboxOn(string $server): Builder
    {
        return Thread::query()->withoutGlobalScopes()->where('sandbox_host', $server)->whereNotNull('sandbox_container');
    }

    /**
     * Threads whose first sandbox is about to start here.
     *
     * @return Builder<Thread>
     */
    private function startsOn(string $server): Builder
    {
        return Thread::query()->withoutGlobalScopes()->where('sandbox_host', $server)->whereNull('sandbox_container')->where(SandboxCapacity::tookPlace());
    }

    /**
     * An adopted one belongs to its thread, and its row only keeps a measurement.
     *
     * @return Builder<SandboxWarmup>
     */
    private function warmOn(string $server): Builder
    {
        return SandboxWarmup::query()->where('sandbox_host', $server)->where('state', '!=', SandboxWarmupState::Adopted);
    }

    /** A claimed one is left to its thread, which does not adopt it on a server that drains. */
    private function deleteWarm(string $server): void
    {
        foreach ($this->warmOn($server)->whereNull('thread_id')->get() as $warmup) {
            // One statement, so a thread that claims it at the same moment keeps it.
            if (SandboxWarmup::query()->whereKey($warmup->id)->whereNull('thread_id')->delete() === 1) {
                DeleteWarmSandboxJob::dispatch($warmup->container, $server);
            }
        }
    }

    private function answers(string $server): bool
    {
        return $this->servers->isReachable($server) && ! $this->servers->isPaused($server);
    }

    /** Holds the mark of the one job that is queued or runs for the thread. */
    private static function markKey(int $threadId): string
    {
        return "server-drain:mark:{$threadId}";
    }

    private static function missedKey(int $threadId): string
    {
        return "server-drain:missed:{$threadId}";
    }

    private static function keptKey(int $threadId): string
    {
        return "server-drain:kept:{$threadId}";
    }
}
