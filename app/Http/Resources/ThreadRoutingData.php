<?php

namespace App\Http\Resources;

use App\DataTransferObjects\SandboxReference;
use App\Enums\EvictionReason;
use App\Models\Thread;
use App\Models\ThreadPlacement;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadNotificationGuard;
use App\Services\Threads\WaitingPlace;

/**
 * Where the new sandboxes of threads went and why, with the threads that wait for a server first.
 *
 * @phpstan-import-type Compared from SandboxPlacement
 *
 * @phpstan-type ComparedServer array{label: string, isChosen: bool, awake: int, cap: int, cpu: ?int, memory: ?int, full: ?int, result: string}
 * @phpstan-type RoutedThread array{key: string, at: string, title: ?string, repo: ?string, isSubThread: bool, url: ?string, server: ?string, label: string, why: string, compared: list<ComparedServer>}
 * @phpstan-type Routing array{share: list<array{label: string, count: int}>, threads: list<RoutedThread>, moreWaiting: int}
 */
class ThreadRoutingData
{
    private const int SHOWN_PLACED = 25;

    private const int SHOWN_WAITING = 5;

    public function __construct(
        private readonly SandboxPlacement $placement,
        private readonly SandboxCapacity $capacity,
        private readonly WaitingPlace $places,
        private readonly RepositoryPeople $people,
        private readonly ThreadAccess $access,
        private readonly ThreadNotificationGuard $guard,
    ) {}

    /**
     * @param  non-empty-list<string>  $servers
     * @return Routing
     */
    public function for(array $servers, User $viewer): array
    {
        /** @var array<string, int> $counts */
        $counts = ThreadPlacement::query()
            ->where('created_at', '>', now()->subDay())
            ->selectRaw('server, count(*) as placed')
            ->groupBy('server')
            ->pluck('placed', 'server')
            ->all();
        // A thread with a sandbox goes back to its own server, so nothing is chosen for it.
        $waiting = $this->places->line()->reject(fn (Thread $thread): bool => $thread->isBoundToServer());
        // One page reads each server and repository once, however many threads wait.
        $placement = $this->placement->readingOnce();
        $reasons = [];
        $placed = ThreadPlacement::query()->with('thread')->latest('id')->limit(self::SHOWN_PLACED)->get();
        $this->people->readFamilies([...$waiting->take(self::SHOWN_WAITING), ...$placed->pluck('thread')]);

        return [
            'share' => array_map(
                fn (string $server): array => ['label' => $this->label($server), 'count' => (int) ($counts[$server] ?? 0)],
                // A server that was removed today still took its part.
                array_values(array_unique([...$servers, ...array_map(strval(...), array_keys($counts))])),
            ),
            'threads' => [
                ...$waiting->take(self::SHOWN_WAITING)->map(function (Thread $thread) use ($viewer, $placement, &$reasons): array {
                    return $this->waiting($thread, $viewer, $placement, $reasons);
                })->values()->all(),
                ...$placed->map(fn (ThreadPlacement $placement): array => $this->placed($placement, $viewer))->values()->all(),
            ],
            'moreWaiting' => max(0, $waiting->count() - self::SHOWN_WAITING),
        ];
    }

    /**
     * @param  array<string, EvictionReason|null>  $reasons  what this page found out already
     * @return RoutedThread
     */
    private function waiting(Thread $thread, User $viewer, SandboxPlacement $placement, array &$reasons): array
    {
        $compared = $placement->compareForWaiting($thread);
        $reason = $this->whyItWaits($thread, array_column($compared, 'result'), $reasons);

        if ($reason === EvictionReason::GlobalCap) {
            $compared = array_map(fn (array $server): array => $server['result'] === SandboxPlacement::HAS_ROOM ? [...$server, 'result' => SandboxPlacement::KEPT_PLACE] : $server, $compared);
        }

        return [
            'key' => "waiting-{$thread->id}",
            'at' => ($thread->blocked_at ?? now())->toIso8601String(),
            ...$this->thread($thread, $viewer),
            'server' => null,
            'label' => 'Waiting',
            'why' => match ($reason) {
                EvictionReason::GlobalCap => 'Every server that may take it is full. It takes the next free place.',
                EvictionReason::MemoryFloor => 'The servers that may take it have too little free memory.',
                EvictionReason::PersonShare => 'Its owner has as many awake sandboxes as one person may have while somebody else waits.',
                EvictionReason::AutomationShare => 'Automations have as many awake sandboxes as they may have.',
                null => 'There is a place for it now. It starts soon.',
            },
            'compared' => $this->servers($compared, null),
        ];
    }

    /**
     * A share goes before the servers. Then the comparison says it when no server has room. Only a thread that a server has
     * room for needs the full question, which takes many queries. Threads that are alike get one answer.
     *
     * @param  list<string>  $results
     * @param  array<string, EvictionReason|null>  $reasons
     */
    private function whyItWaits(Thread $thread, array $results, array &$reasons): ?EvictionReason
    {
        $owner = [$thread->effectiveOwnerUserId(), $thread->isOfAutomation()];
        $ofShare = json_encode($owner, JSON_THROW_ON_ERROR);

        if (! array_key_exists($ofShare, $reasons)) {
            $reasons[$ofShare] = $this->capacity->shareInTheWay($thread);
        }

        if ($reasons[$ofShare] !== null) {
            return $reasons[$ofShare];
        }

        if ($results !== [] && ! in_array(SandboxPlacement::HAS_ROOM, $results, true)) {
            return in_array(SandboxCapacity::NO_FREE_PLACE, $results, true) ? EvictionReason::GlobalCap : EvictionReason::MemoryFloor;
        }

        $alike = json_encode([...$owner, $thread->waiting_priority_at !== null, $thread->repo, $thread->parent_thread_id], JSON_THROW_ON_ERROR);

        if (! array_key_exists($alike, $reasons)) {
            $reasons[$alike] = $this->capacity->needsEviction($thread);
        }

        return $reasons[$alike];
    }

    /** @return RoutedThread */
    private function placed(ThreadPlacement $placement, User $viewer): array
    {
        return [
            'key' => "placed-{$placement->id}",
            'at' => $placement->created_at->toIso8601String(),
            ...$this->thread($placement->thread, $viewer),
            'server' => $this->label($placement->server),
            'label' => $placement->reason->label(),
            'why' => $placement->reason->sentence($placement->server === SandboxReference::LOCAL ? 'The main server' : $placement->server),
            'compared' => $this->servers($placement->compared, $placement->server),
        ];
    }

    /**
     * An admin sees the title of a private thread too, unless the thread read a sensitive connection: the title can hold its
     * data. A repository that the admin cannot open hides everything.
     *
     * @return array{title: ?string, repo: ?string, isSubThread: bool, url: ?string}
     */
    private function thread(Thread $thread, User $viewer): array
    {
        $canSee = $this->people->canSeeThread($viewer, $thread);
        $canOpen = $canSee && $this->access->canSee($viewer, $thread);

        return [
            'title' => match (true) {
                ! $canSee => null,
                ! $canOpen && $this->guard->hidesContent($thread) => 'Private thread',
                default => $thread->title !== '' ? $thread->title : $thread->name,
            },
            'repo' => $canSee && ! $thread->isWorkspaceOnly() ? $thread->repo : null,
            'isSubThread' => $thread->isChild(),
            'url' => $canOpen ? route('threads.show', $thread) : null,
        ];
    }

    /**
     * @param  list<Compared>  $compared
     * @return list<ComparedServer>
     */
    private function servers(array $compared, ?string $chosen): array
    {
        return array_map(fn (array $server): array => [
            'label' => $this->label($server['server']),
            'isChosen' => $server['server'] === $chosen,
            'awake' => $server['awake'],
            'cap' => $server['cap'],
            'cpu' => $server['cpu'],
            'memory' => $server['memory'],
            'full' => $server['full'],
            'result' => $server['result'],
        ], $compared);
    }

    private function label(string $server): string
    {
        return $server === SandboxReference::LOCAL ? 'Main server' : $server;
    }
}
