<?php

namespace App\Http\Resources;

use App\DataTransferObjects\HostReading;
use App\DataTransferObjects\SandboxReference;
use App\Enums\GitHubVisibility;
use App\Enums\TemplateCopyStatus;
use App\Models\ActionRun;
use App\Models\CapacitySample;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\SandboxPoolUsage;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\SandboxCapacity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The servers page. It reads the database, Redis, the cache and files of this machine only.
 *
 * The array shape of {@see self::for()} is the source of truth for the types of the page.
 *
 * `mainService` is the telemetry service of the main server, for the panels of the package.
 * `copies` is null unless an admin looks at a runner. `problem` is set for the state `problem` only;
 * the page words the other states itself. `note` is a sentence about one copy. `at` is the time that
 * belongs to the state: ready since, copying since, or the last try.
 *
 * @phpstan-type ActionRunShape array{id: int, kind: string, status: 'pending'|'done'|'failed', message: ?string, result: array<string, mixed>|null, startedAt: string, finishedAt: ?string}
 * @phpstan-type Server array{name: string, label: string, state: 'active'|'preparing'|'problem'|'unreachable'|'never', awake: int, awakeCap: int, memory: array{percent: int, total: int}|null, cpu: array{percent: int, threads: int}|null, disk: array{percent: int, total: int}|null, unreachableSince: ?string, templates: array{ready: int, total: int}|null, problem: ?string, placesSandboxes: bool}
 * @phpstan-type Copy array{id: int, name: string, state: 'pending'|'copying'|'ready'|'failed'|'deleting', error: ?string, note: ?string, at: ?string, attempts: int, nextTryAt: ?string, retry: ActionRunShape|null}
 */
class ServersData
{
    public const string RUN_KIND = 'template-copy';

    private const int DISK_PROBLEM_PERCENT = 90;

    /** The pause before the sync offers a failed copy again, as in TemplateCopies. */
    private const int FAILED_RETRY_MINUTES = 60;

    /** @var array<string, bool> the same template on two servers is asked about once */
    private array $wanted = [];

    public function __construct(
        private readonly SandboxServers $servers,
        private readonly TemplateCopies $copies,
        private readonly SandboxCapacity $capacity,
        private readonly SandboxManager $sandboxes,
        private readonly SandboxPoolUsage $pool,
    ) {}

    /**
     * @return array{telemetryBase: string, telemetryEnabled: bool, mainService: string, servers: list<Server>, selected: ?string, awakeSlots: array{total: int, used: int, perPersonCap: int, people: list<array{name: string, initials: string, awake: int}>}|null, copies: list<Copy>|null}
     */
    public function for(?string $selected, User $user): array
    {
        $servers = array_map(
            fn (string $name): array => $name === SandboxReference::LOCAL ? $this->mainServer() : $this->runner($name),
            $this->servers->names(),
        );

        return [
            'telemetryBase' => '/' . trim((string) config('telemetry-ui.path'), '/'),
            'telemetryEnabled' => (bool) config('telemetry.enabled') && (bool) config('telemetry-ui.enabled'),
            'mainService' => (string) config('telemetry.service.name'),
            'servers' => $servers,
            'selected' => $selected,
            'awakeSlots' => $user->can('create', [ClaudeAccount::class, true]) ? AwakeShareData::slots() : null,
            'copies' => $selected !== null && $selected !== SandboxReference::LOCAL && $user->isAdmin() ? $this->copyList($selected) : null,
        ];
    }

    /** @return Server */
    private function mainServer(): array
    {
        $total = $this->sandboxes->totalMemoryBytes();
        $usage = $this->pool->cached();
        $disk = $usage === null ? null : $this->share($usage['usedBytes'], $usage['totalBytes']);
        $isFull = $usage !== null && $this->isFull($usage['usedBytes'], $usage['totalBytes']);

        return [
            'name' => SandboxReference::LOCAL,
            'label' => 'Main server',
            'state' => $isFull ? 'problem' : 'active',
            'awake' => $this->capacity->awakeCount(SandboxReference::LOCAL),
            'awakeCap' => (int) config('yak.threads.awake_cap'),
            'memory' => $this->share($total - $this->sandboxes->availableMemoryBytes(), $total),
            'cpu' => $total > 0 ? ['percent' => (int) round($this->sandboxes->cpuUsedRatio() * 100), 'threads' => $this->sandboxes->cpuCores()] : null,
            'disk' => $disk,
            'unreachableSince' => null,
            'templates' => null,
            'problem' => $isFull ? $this->diskProblem() : null,
            'placesSandboxes' => true,
        ];
    }

    /** @return Server */
    private function runner(string $name): array
    {
        $reading = $this->servers->reading($name);
        $row = SandboxServer::query()->where('name', $name)->first();
        $copies = $this->wantedCopies($name);
        $ready = $copies->where('status', TemplateCopyStatus::Ready)->count();
        $failed = $copies->where('status', TemplateCopyStatus::Failed)->count();
        $isFull = $reading !== null && $this->isFull((int) $reading->poolUsed, (int) $reading->poolTotal);
        $answeredAt = $reading === null ? rescue(fn () => Cache::get("sandbox-server-answered:{$name}")) : null;

        $state = match (true) {
            // The sync stamps unreachable_since also on a server that never answered, so that says nothing.
            $reading === null && ! is_int($answeredAt) && ! CapacitySample::query()->where('server', $name)->exists() => 'never',
            $reading === null => 'unreachable',
            $failed > 0 || $isFull => 'problem',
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
                ? ($row->unreachable_since ?? (is_int($answeredAt) ? now()->setTimestamp($answeredAt) : null))?->toIso8601String()
                : null,
            'templates' => ['ready' => $ready, 'total' => $copies->count()],
            'problem' => match (true) {
                $state !== 'problem' => null,
                $failed > 0 => $failed === 1 ? '1 template copy failed' : "{$failed} template copies failed",
                default => $this->diskProblem(),
            },
            // Yak starts no sandbox on a runner yet.
            'placesSandboxes' => false,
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

    /** @return Collection<int, SandboxTemplateCopy> */
    private function wantedCopies(string $server): Collection
    {
        return SandboxTemplateCopy::query()
            ->where('server', $server)
            ->where('status', '!=', TemplateCopyStatus::Deleting)
            ->get()
            ->toBase()
            ->filter(fn (SandboxTemplateCopy $copy): bool => $this->wanted["{$copy->container}|{$copy->repository_id}|{$copy->source}"] ??= $this->copies->isStillWanted($copy));
    }

    /**
     * The wanted copies, and the old copies of repositories that became public. A repository that this
     * person cannot open on GitHub is left out.
     *
     * @return list<Copy>
     */
    private function copyList(string $server): array
    {
        $deleting = SandboxTemplateCopy::query()
            ->where('server', $server)
            ->where('status', TemplateCopyStatus::Deleting)
            ->whereNotNull('repository_id')
            ->get();
        $copies = $this->wantedCopies($server)->concat($deleting);
        $repositories = Repository::query()->whereKey($copies->pluck('repository_id')->filter())->get()->keyBy('id');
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
                'nextTryAt' => $copy->status === TemplateCopyStatus::Failed ? $copy->last_attempt_at?->addMinutes(self::FAILED_RETRY_MINUTES)->toIso8601String() : null,
                'retry' => $this->retry($copy),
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
    private function retry(SandboxTemplateCopy $copy): ?array
    {
        if (! in_array($copy->status, [TemplateCopyStatus::Failed, TemplateCopyStatus::Pending, TemplateCopyStatus::Copying], true)) {
            return null;
        }

        $run = ActionRuns::latest($copy, self::RUN_KIND);

        if (! $run instanceof ActionRun) {
            return null;
        }

        $data = ActionRunData::for($run);

        return $copy->status === TemplateCopyStatus::Failed || $data['status'] === 'pending' ? $data : null;
    }
}
