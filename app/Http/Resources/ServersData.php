<?php

namespace App\Http\Resources;

use App\DataTransferObjects\HostReading;
use App\DataTransferObjects\SandboxReference;
use App\Enums\GitHubVisibility;
use App\Enums\SandboxServerState;
use App\Enums\TemplateCopyStatus;
use App\Models\ActionRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\User;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\ServerDrain;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\SandboxPoolUsage;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\SandboxCapacity;
use App\Support\Docs;
use Illuminate\Support\Collection;

/**
 * The servers page. It reads the database, Redis, the cache and files of this machine only.
 *
 * The array shape of {@see self::for()} is the source of truth for the types of the page.
 *
 * `mainService` is the telemetry service of the main server, for the panels of the package.
 * `copies` and `controls` are null unless an admin looks at a runner, and `routing` unless an admin looks at all of several servers. `problem` is set for the state `problem` only;
 * the page words the other states itself. `note` is a sentence about one copy. `at` is the time that
 * belongs to the state: ready since, copying since, or the last try.
 *
 * @phpstan-import-type Template from TemplateCopies
 * @phpstan-import-type Drain from ServerDrain
 * @phpstan-import-type Routing from ThreadRoutingData
 *
 * @phpstan-type ActionRunShape array{id: int, kind: string, status: 'pending'|'done'|'failed', message: ?string, result: array<string, mixed>|null, startedAt: string, finishedAt: ?string}
 * @phpstan-type Server array{name: string, label: string, state: 'active'|'preparing'|'problem'|'unreachable'|'never'|'draining'|'empty', awake: int, awakeCap: int, memory: array{percent: int, total: int}|null, cpu: array{percent: int, threads: int}|null, disk: array{percent: int, total: int}|null, unreachableSince: ?string, templates: array{ready: int, total: int}|null, problem: ?string, problemCount: int, reviews: int}
 * @phpstan-type Controls array{sandboxes: int, settings: array{acceptsThreads: bool, awakeLimit: ?int, reviewLimit: ?int, defaultAwakeLimit: int}|null, drain: Drain|null}
 * @phpstan-type Copy array{id: int, name: string, state: 'pending'|'copying'|'ready'|'failed'|'deleting', error: ?string, note: ?string, at: ?string, attempts: int, nextTryAt: ?string, retry: ActionRunShape|null}
 */
class ServersData
{
    public const string RUN_KIND = 'template-copy';

    private const int DISK_PROBLEM_PERCENT = 90;

    public function __construct(
        private readonly SandboxServers $servers,
        private readonly TemplateCopies $copies,
        private readonly SandboxCapacity $capacity,
        private readonly SandboxManager $sandboxes,
        private readonly SandboxPoolUsage $pool,
        private readonly SandboxPlacement $placement,
        private readonly ServerDrain $drain,
        private readonly ThreadRoutingData $routing,
    ) {}

    /**
     * @return array{telemetryBase: string, telemetryEnabled: bool, mainService: string, servers: list<Server>, selected: ?string, awakeSlots: array{total: int, used: int, perPersonCap: int, people: list<array{name: string, initials: string, awake: int}>}|null, copies: list<Copy>|null, controls: Controls|null, routing: Routing|null, docs: array{baseUrl: string, addServer: string, serverTrouble: string, telemetry: string}}
     */
    public function for(?string $selected, User $user): array
    {
        $names = $this->servers->names();
        // One list and one query for all runners, so the queries do not grow with the repositories.
        $templates = count($names) > 1 ? $this->copies->templates() : [];
        $rows = SandboxTemplateCopy::query()->whereIn('server', array_diff($names, [SandboxReference::LOCAL]))->get()->toBase()->groupBy('server');
        $reviews = $this->placement->reviewCounts();
        $servers = array_map(
            fn (string $name): array => $name === SandboxReference::LOCAL
                ? $this->mainServer($reviews[$name] ?? 0)
                : $this->runner($name, $this->wanted($rows->get($name), $templates), $reviews[$name] ?? 0),
            $names,
        );
        $controlled = $selected !== SandboxReference::LOCAL && $user->isAdmin() ? $selected : null;

        return [
            'telemetryBase' => '/' . trim((string) config('telemetry-ui.path'), '/'),
            'telemetryEnabled' => (bool) config('telemetry.enabled') && (bool) config('telemetry-ui.enabled'),
            'mainService' => (string) config('telemetry.service.name'),
            'servers' => $servers,
            'selected' => $selected,
            'awakeSlots' => $user->can('create', [ClaudeAccount::class, true]) ? AwakeShareData::slots() : null,
            'copies' => $controlled === null ? null : $this->copyList($controlled, $this->wanted($rows->get($controlled), $templates), $rows->get($controlled)),
            'controls' => $controlled === null ? null : $this->controls($controlled, $user),
            'routing' => $selected === null && count($names) > 1 && $user->isAdmin() ? $this->routing->for($names, $user) : null,
            // Takes the place of the shared `docs` prop, so it keeps its `baseUrl`.
            'docs' => [
                'baseUrl' => Docs::url(),
                'addServer' => Docs::url('servers.add'),
                'serverTrouble' => Docs::url('servers.trouble'),
                'telemetry' => Docs::url('servers.telemetry'),
            ],
        ];
    }

    /** @return Server */
    private function mainServer(int $reviews): array
    {
        $total = $this->sandboxes->totalMemoryBytes();
        $usage = rescue(fn (): ?array => $this->pool->cached());
        $disk = $usage === null ? null : $this->share($usage['usedBytes'], $usage['totalBytes']);
        $isFull = $usage !== null && $this->isFull($usage['usedBytes'], $usage['totalBytes']);

        return [
            'name' => SandboxReference::LOCAL,
            'label' => 'Main server',
            'state' => $isFull ? 'problem' : 'active',
            'awake' => $this->capacity->awakeCount(SandboxReference::LOCAL),
            'awakeCap' => $this->capacity->awakeCap(SandboxReference::LOCAL),
            'memory' => $this->share($total - $this->sandboxes->availableMemoryBytes(), $total),
            'cpu' => $total > 0 ? ['percent' => (int) round($this->sandboxes->cpuUsedRatio() * 100), 'threads' => $this->sandboxes->cpuCores()] : null,
            'disk' => $disk,
            'unreachableSince' => null,
            'templates' => null,
            'problem' => $isFull ? $this->diskProblem() : null,
            'problemCount' => (int) $isFull,
            'reviews' => $reviews,
        ];
    }

    /**
     * @param  Collection<int, SandboxTemplateCopy>  $copies  the wanted ones
     * @return Server
     */
    private function runner(string $name, Collection $copies, int $reviews): array
    {
        $reading = $this->servers->reading($name);
        $row = SandboxServer::query()->where('name', $name)->first();
        $ready = $copies->where('status', TemplateCopyStatus::Ready)->count();
        $failed = $copies->where('status', TemplateCopyStatus::Failed)->count();
        $isFull = $reading !== null && $this->isFull((int) $reading->poolUsed, (int) $reading->poolTotal);
        $answeredAt = $reading === null ? $this->servers->answeredAt($name) : null;

        $isPaused = $reading !== null && $this->servers->isPaused($name);

        $state = match (true) {
            $reading === null && ! $this->servers->hasEverAnswered($name) => 'never',
            $reading === null => 'unreachable',
            $row?->state === SandboxServerState::Draining => $this->drain->isEmpty($name) ? 'empty' : 'draining',
            $failed > 0 || $isFull || $isPaused => 'problem',
            $copies->isEmpty() || $ready < $copies->count() => 'preparing',
            default => 'active',
        };

        return [
            'name' => $name,
            'label' => $name,
            'state' => $state,
            'awake' => $this->capacity->awakeCount($name),
            'awakeCap' => $row->awake_cap ?? (int) config('yak.threads.awake_cap'),
            'memory' => $reading === null ? null : $this->share($reading->memoryTotal - $reading->memoryAvailable, $reading->memoryTotal),
            'cpu' => $reading === null ? null : $this->load($reading),
            'disk' => $reading === null ? null : $this->share((int) $reading->poolUsed, (int) $reading->poolTotal),
            'unreachableSince' => $state === 'unreachable'
                ? ($row->unreachable_since ?? ($answeredAt !== null ? now()->setTimestamp($answeredAt) : null))?->toIso8601String()
                : null,
            'templates' => ['ready' => $ready, 'total' => $copies->count()],
            'problem' => $state !== 'problem' ? null : implode('. ', array_filter([
                $failed > 0 ? ($failed === 1 ? '1 template copy failed' : "{$failed} template copies failed") : null,
                $isFull ? $this->diskProblem() : null,
                // Last, because it ends with its own full stop.
                $isPaused ? 'Incus on this server does not respond. Yak tries again in a few minutes.' : null,
            ])),
            'problemCount' => $failed + (int) $isFull + (int) $isPaused,
            'reviews' => $reviews,
        ];
    }

    /**
     * The settings wait while the server drains: they say what runs there after that.
     *
     * @return Controls
     */
    private function controls(string $server, User $user): array
    {
        $row = SandboxServer::query()->where('name', $server)->first();
        $isDraining = $row?->state === SandboxServerState::Draining;

        return [
            'sandboxes' => $this->drain->sandboxCount($server),
            'settings' => $isDraining ? null : [
                'acceptsThreads' => $row->accepts_threads ?? false,
                'awakeLimit' => $row?->awake_cap,
                'reviewLimit' => $row?->review_cap,
                'defaultAwakeLimit' => (int) config('yak.threads.awake_cap'),
            ],
            'drain' => $isDraining ? $this->drain->status($server, $user) : null,
        ];
    }

    /** @return array{percent: int, total: int}|null */
    private function share(int $used, int $total): ?array
    {
        return $total > 0 ? ['percent' => (int) round(min(1, max(0, $used / $total)) * 100), 'total' => $total] : null;
    }

    /** @return array{percent: int, threads: int}|null */
    private function load(HostReading $reading): ?array
    {
        return $reading->cpuThreads > 0
            ? ['percent' => (int) round(min(1, max(0, $reading->load1 / $reading->cpuThreads)) * 100), 'threads' => $reading->cpuThreads]
            : null;
    }

    private function isFull(int $used, int $total): bool
    {
        return $total > 0 && $used * 100 > $total * self::DISK_PROBLEM_PERCENT;
    }

    private function diskProblem(): string
    {
        return 'The sandbox disk is over ' . self::DISK_PROBLEM_PERCENT . '% full';
    }

    /**
     * @param  Collection<int, SandboxTemplateCopy>|null  $rows
     * @param  array<int|string, Template>  $templates
     * @return Collection<int, SandboxTemplateCopy>
     */
    private function wanted(?Collection $rows, array $templates): Collection
    {
        return ($rows ?? collect())
            ->filter(fn (SandboxTemplateCopy $copy): bool => $copy->status !== TemplateCopyStatus::Deleting && $this->copies->isAmong($copy, $templates));
    }

    /**
     * The wanted copies, and the old copies of repositories that became public. A repository that this
     * person cannot open on GitHub is left out.
     *
     * @param  Collection<int, SandboxTemplateCopy>  $wanted
     * @param  Collection<int, SandboxTemplateCopy>|null  $rows  all of this server
     * @return list<Copy>
     */
    private function copyList(string $server, Collection $wanted, ?Collection $rows): array
    {
        $deleting = ($rows ?? collect())->filter(fn (SandboxTemplateCopy $copy): bool => $copy->status === TemplateCopyStatus::Deleting && $copy->repository_id !== null);
        $copies = $wanted->concat($deleting);
        $repositories = Repository::query()->whereKey($copies->pluck('repository_id')->filter())->get()->keyBy('id');
        // Keyed by copy, so the latest run stays.
        $runs = ActionRun::query()
            ->where('subject_type', (new SandboxTemplateCopy)->getMorphClass())
            ->whereIn('subject_id', $copies->pluck('id'))
            ->where('kind', self::RUN_KIND)
            ->orderBy('id')
            ->get()
            ->keyBy('subject_id');
        $isReachable = $this->servers->isReachable($server);
        $order = [TemplateCopyStatus::Failed, TemplateCopyStatus::Copying, TemplateCopyStatus::Pending, TemplateCopyStatus::Deleting, TemplateCopyStatus::Ready];
        $list = [];

        foreach ($copies as $copy) {
            $repository = $copy->repository_id === null ? null : $repositories->get($copy->repository_id);
            $note = null;

            if ($copy->status === TemplateCopyStatus::Deleting) {
                // Only a template that was built with private access has to go because of the change.
                if ($repository?->github_visibility !== GitHubVisibility::Public || ($repository->sandbox_snapshot !== null && $repository->sandbox_built_limited)) {
                    continue;
                }

                $note = 'This repository is public now, so its old copy must go. Yak no longer uses it and deletes it' . ($isReachable ? '.' : " when {$server} is back.");
            } elseif ($copy->repository_id !== null && $repository === null) {
                continue;
            }

            $at = match ($copy->status) {
                TemplateCopyStatus::Ready => $copy->ready_at,
                TemplateCopyStatus::Copying => $copy->started_at,
                TemplateCopyStatus::Deleting => null,
                default => $copy->last_attempt_at,
            };

            $list[] = [
                'id' => $copy->id,
                'name' => $repository->slug ?? 'Base image',
                'state' => $copy->status->value,
                'error' => $copy->status === TemplateCopyStatus::Failed ? $copy->error : null,
                'note' => $note,
                'at' => $at?->toIso8601String(),
                'attempts' => $copy->attempts,
                'nextTryAt' => $copy->status === TemplateCopyStatus::Failed ? $copy->last_attempt_at?->addMinutes(TemplateCopies::FAILED_RETRY_MINUTES)->toIso8601String() : null,
                'retry' => $this->retry($copy, $runs->get($copy->id)),
            ];
        }

        usort($list, fn (array $first, array $second): int => [array_search(TemplateCopyStatus::from($first['state']), $order, true), $first['name'] !== 'Base image', $first['name']]
            <=> [array_search(TemplateCopyStatus::from($second['state']), $order, true), $second['name'] !== 'Base image', $second['name']]);

        return $list;
    }

    /**
     * The row says what the copy does. A run that waits behind other copies reads as failed while its
     * job still waits, so a failed run counts only while the row is failed.
     *
     * @return ActionRunShape|null
     */
    private function retry(SandboxTemplateCopy $copy, ?ActionRun $run): ?array
    {
        if (! in_array($copy->status, [TemplateCopyStatus::Failed, TemplateCopyStatus::Pending, TemplateCopyStatus::Copying], true)) {
            return null;
        }

        if ($run === null) {
            return null;
        }

        // The sync tried again after this run, so the row holds a newer reason.
        if ($copy->status === TemplateCopyStatus::Failed && $copy->last_attempt_at !== null && ($run->finished_at ?? $run->created_at) < $copy->last_attempt_at) {
            return null;
        }

        $data = ActionRunData::for($run);

        return $copy->status === TemplateCopyStatus::Failed || $data['status'] === 'pending' ? $data : null;
    }
}
