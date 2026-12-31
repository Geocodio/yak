<?php

namespace App\Jobs\Deployments;

use App\DataTransferObjects\TemplateSnapshotRef;
use App\Enums\DeploymentStatus;
use App\Models\BranchDeployment;
use App\Models\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

class GarbageCollectTemplateSnapshotsJob implements ShouldQueue
{
    use Queueable;

    /** Deleting a snapshot unwinds a ZFS dataset; well past the Process facade's 60s default. */
    private const DELETE_TIMEOUT = 300;

    /** Cheap metadata read. */
    private const LIST_TIMEOUT = 30;

    public function __construct()
    {
        $this->onQueue('yak-deployments');
    }

    public function handle(): void
    {
        $all = $this->listAllSnapshots();
        $pinned = $this->computePinnedSet();

        foreach ($all as $ref) {
            if ($pinned->contains($ref->name())) {
                continue;
            }

            $result = Process::timeout(self::DELETE_TIMEOUT)->run("incus snapshot delete {$ref->name()}");
            if (! $result->successful()) {
                Log::channel('yak')->warning('Failed to GC template snapshot', [
                    'snapshot' => $ref->name(),
                    'stderr' => $result->errorOutput(),
                ]);
            }
        }
    }

    /** @return list<TemplateSnapshotRef> */
    private function listAllSnapshots(): array
    {
        $result = Process::timeout(self::LIST_TIMEOUT)->run('incus snapshot list --format plain');
        if (! $result->successful()) {
            return [];
        }

        $lines = preg_split('/\r?\n/', trim($result->output())) ?: [];

        return array_values(collect($lines)
            ->map(fn (string $line) => TemplateSnapshotRef::parse(trim($line)))
            ->filter()
            ->all());
    }

    /**
     * Snapshot names that must survive, including each repository's stored
     * `sandbox_snapshot`, which keeps its old name after a slug rename.
     *
     * @return Collection<int, string>
     */
    private function computePinnedSet(): Collection
    {
        $pinned = collect();

        Repository::query()
            ->whereNotNull('current_template_version')
            ->where('current_template_version', '>', 0)
            ->get(['slug', 'current_template_version'])
            ->each(fn ($r) => $pinned->push(
                (new TemplateSnapshotRef($r->slug, (int) $r->current_template_version))->name()
            ));

        Repository::query()
            ->whereNotNull('sandbox_snapshot')
            ->pluck('sandbox_snapshot')
            ->each(fn ($stored) => $pinned->push((string) $stored));

        // The copies of reviewers are clones of a snapshot too.
        BranchDeployment::query()->withoutGlobalScopes()
            ->whereNotIn('status', [
                DeploymentStatus::Destroyed->value,
                DeploymentStatus::Destroying->value,
            ])
            ->with('repository:id,slug')
            ->get(['id', 'repository_id', 'template_version'])
            ->each(fn ($d) => $pinned->push(
                (new TemplateSnapshotRef($d->repository->slug, (int) $d->template_version))->name()
            ));

        return $pinned->unique();
    }
}
