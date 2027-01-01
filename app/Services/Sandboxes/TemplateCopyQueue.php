<?php

namespace App\Services\Sandboxes;

use App\DataTransferObjects\SandboxReference;
use App\Enums\TemplateCopyStatus;
use App\Jobs\Sandboxes\CopyTemplateToServerJob;
use App\Jobs\Sandboxes\DeleteTemplateCopyJob;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Queues the copy and delete jobs that the rows ask for. With no runners it does nothing.
 */
class TemplateCopyQueue
{
    /** Copies run one at a time, so more waiting jobs only hold up the deletes behind them. */
    private const int COPIES_AT_ONCE = 3;

    private const int DELETES_PER_SERVER = 20;

    public function __construct(
        private readonly SandboxServers $servers,
        private readonly TemplateCopies $copies,
    ) {}

    /** @return list<string> */
    public function runners(): array
    {
        return array_values(array_diff($this->servers->names(), [SandboxReference::LOCAL]));
    }

    /**
     * Syncs every runner that answers and does not drain, and queues what is due, up to the limit over all of them:
     * the base image first, then the most recently used repositories.
     */
    public function copiesEverywhere(): void
    {
        $due = [];

        $reachable = array_values(array_filter($this->reachableRunners(), fn (string $server): bool => ! SandboxServer::isDraining($server)));

        $templates = $reachable === [] ? [] : $this->copies->templates();

        foreach ($reachable as $server) {
            rescue(function () use ($server, $templates, &$due): void {
                $due = [...$due, ...$this->copies->sync($server, $templates)];
            });
        }

        if ($due === []) {
            return;
        }

        // A caller that finds the lock taken leaves the rows for the next run.
        Cache::lock('sandbox-template-copies:queue', 60)->get(function () use ($due, $reachable): void {
            // The job of a server that gives no answer ends without work, so it holds no slot.
            $free = max(0, self::COPIES_AT_ONCE - $this->copies->queuedCount($reachable));

            if ($free === 0) {
                return;
            }

            foreach (array_slice($this->mostWantedFirst($due), 0, $free) as $copy) {
                // Stamped first, so the next run does not queue it again. Pending, so a retry counts as waiting.
                $status = $copy->status === TemplateCopyStatus::Failed ? TemplateCopyStatus::Pending : $copy->status;

                if ($copy->updateIfStatus($copy->status, ['status' => $status, 'last_attempt_at' => now()])) {
                    rescue(fn () => CopyTemplateToServerJob::dispatch($copy->id));
                }
            }
        });
    }

    public function deletesEverywhere(): void
    {
        foreach ($this->reachableRunners() as $server) {
            rescue(function () use ($server): void {
                $offered = $this->copies->deletable($server)
                    ->reject(fn (SandboxTemplateCopy $copy): bool => Cache::has(DeleteTemplateCopyJob::pauseKey($copy->id)))
                    ->take(self::DELETES_PER_SERVER);

                foreach ($offered as $copy) {
                    rescue(function () use ($copy): void {
                        DeleteTemplateCopyJob::dispatch($copy->id);
                    });
                }
            });
        }
    }

    /** @return list<string> */
    private function reachableRunners(): array
    {
        return array_values(array_filter($this->runners(), fn (string $server): bool => $this->servers->isReachable($server) && ! $this->servers->isPaused($server)));
    }

    /**
     * @param  list<SandboxTemplateCopy>  $due  a row without a repository is the base image
     * @return list<SandboxTemplateCopy>
     */
    private function mostWantedFirst(array $due): array
    {
        $slugs = Repository::query()
            ->withoutVisibilityScope()
            ->whereKey(array_filter(array_column($due, 'repository_id')))
            ->pluck('slug', 'id');

        $usedAt = [];

        foreach (['tasks', 'thread_repositories'] as $table) {
            $latest = DB::table($table)->whereIn('repo', $slugs->values())->groupBy('repo')->selectRaw('repo, max(created_at) as used_at')->pluck('used_at', 'repo');

            foreach ($latest as $slug => $moment) {
                $usedAt[$slug] = max($usedAt[$slug] ?? '', (string) $moment);
            }
        }

        $rank = fn (SandboxTemplateCopy $copy): string => $copy->repository_id === null
            ? '~'
            : ($usedAt[$slugs[$copy->repository_id] ?? ''] ?? '');

        usort($due, fn (SandboxTemplateCopy $first, SandboxTemplateCopy $second): int => strcmp($rank($second), $rank($first)));

        return $due;
    }
}
