<?php

namespace App\Services\Sandboxes;

use App\DataTransferObjects\SandboxReference;
use App\DataTransferObjects\TemplateSnapshotRef;
use App\Enums\TemplateCopyStatus;
use App\Models\Repository;
use App\Models\SandboxTemplateCopy;
use App\Services\IncusSandboxManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Decides which template copies a server must have and which must go. It only reads and writes
 * rows; the Incus commands are elsewhere.
 *
 * @phpstan-type Template array{repository_id: int|null, source: string, version: string, container: string}
 */
class TemplateCopies
{
    private const int NAME_MAX_LENGTH = 63;

    private const string BASE_NAME = 'yak-base';

    /** A queued or running copy that is silent for this long is lost. */
    private const int STALE_MINUTES = 20;

    private const int FAILED_RETRY_MINUTES = 60;

    /** A sandbox that starts from a replaced copy needs it a little longer. */
    private const int REPLACED_KEEP_MINUTES = 10;

    public function __construct(private readonly IncusSandboxManager $sandbox) {}

    public static function containerName(string $templateContainer, string $version): string
    {
        $suffix = "-v{$version}";
        $name = $templateContainer . $suffix;

        if (strlen($name) <= self::NAME_MAX_LENGTH) {
            return $name;
        }

        $hash = '-' . substr(sha1($name), 0, 8);

        return substr($templateContainer, 0, self::NAME_MAX_LENGTH - strlen($hash . $suffix)) . $hash . $suffix;
    }

    /**
     * Creates the missing rows of a server, retires the rows it no longer needs and returns the
     * rows that need a copy job now.
     *
     * @return list<SandboxTemplateCopy>
     */
    public function sync(string $server): array
    {
        if ($server === SandboxReference::LOCAL) {
            return [];
        }

        $templates = $this->templates();
        $rows = SandboxTemplateCopy::query()->where('server', $server)->get()->keyBy('container');

        foreach ($rows as $row) {
            $this->retire($row, $templates, $rows);
        }

        $due = [];

        foreach ($templates as $template) {
            $row = $rows->get($template['container']) ?? SandboxTemplateCopy::query()->createOrFirst(
                ['server' => $server, 'container' => $template['container']],
                [...$template, 'status' => TemplateCopyStatus::Pending],
            );

            // A row that still waits for its delete keeps the name; the next run after that creates it anew.
            if ($this->needsJob($row)) {
                $due[] = $row;
            }
        }

        return $due;
    }

    /** One statement, so no copy of the repository counts as ready on any server after it. */
    public function revoke(Repository $repository): void
    {
        SandboxTemplateCopy::query()
            ->where('repository_id', $repository->id)
            ->update(['status' => TemplateCopyStatus::Deleting]);
    }

    /** @return Collection<int, SandboxTemplateCopy> */
    public function deletable(string $server): Collection
    {
        return SandboxTemplateCopy::query()
            ->where('server', $server)
            ->where('status', TemplateCopyStatus::Deleting)
            ->orderBy('id')
            ->get();
    }

    /**
     * The templates every runner must have now, keyed by owner: the base image and one per repository.
     *
     * @return array<int|string, Template>
     */
    private function templates(): array
    {
        $version = (string) config('yak.sandbox.base_version', 1);
        $extrasHash = (string) config('yak.sandbox.base_extras_hash', '');

        if ($extrasHash !== '') {
            $version .= "-{$extrasHash}";
        }

        $templates = [self::BASE_NAME => [
            'repository_id' => null,
            'source' => config('yak.sandbox.base_template', self::BASE_NAME) . '/' . config('yak.sandbox.snapshot_name', 'ready'),
            'version' => $version,
            'container' => self::containerName(self::BASE_NAME, $version),
        ]];

        $repositories = Repository::query()
            ->withoutVisibilityScope()
            ->selectable()
            ->whereNotNull('sandbox_snapshot')
            ->where('sandbox_snapshot', '!=', '')
            ->orderBy('id')
            ->get();

        foreach ($repositories as $repository) {
            if (! $this->sandbox->isTemplateUpToDate($repository)) {
                continue;
            }

            $source = (string) $repository->sandbox_snapshot;
            $reference = TemplateSnapshotRef::parse($source);

            if ($reference === null) {
                $this->logUnreadableSnapshot($repository, $source);

                continue;
            }

            $templates[$repository->id] = [
                'repository_id' => $repository->id,
                'source' => $source,
                'version' => (string) $reference->version,
                'container' => self::containerName(explode('/', $source)[0], (string) $reference->version),
            ];
        }

        return $templates;
    }

    /**
     * @param  array<int|string, Template>  $templates
     * @param  Collection<array-key, SandboxTemplateCopy>  $rows  keyed by container
     */
    private function retire(SandboxTemplateCopy $row, array $templates, Collection $rows): void
    {
        $status = $row->status;

        if ($status === TemplateCopyStatus::Deleting) {
            return;
        }

        // A repository row without a repository belongs to one that is deleted.
        $owner = $row->repository_id ?? (str_starts_with($row->source, 'yak-tpl-') ? null : self::BASE_NAME);
        $template = $owner === null ? null : ($templates[$owner] ?? null);

        if ($template === null) {
            $row->updateIfStatus($status, ['status' => TemplateCopyStatus::Deleting]);

            return;
        }

        if ($template['container'] === $row->container) {
            if ($row->replaced_at !== null) {
                $row->updateIfStatus($status, ['replaced_at' => null]);
            }

            return;
        }

        if ($status === TemplateCopyStatus::Ready) {
            if ($row->replaced_at === null) {
                if ($rows->get($template['container'])?->status === TemplateCopyStatus::Ready) {
                    $row->updateIfStatus($status, ['replaced_at' => now()]);
                }
            } elseif ($row->replaced_at <= now()->subMinutes(self::REPLACED_KEEP_MINUTES)) {
                $row->updateIfStatus($status, ['status' => TemplateCopyStatus::Deleting]);
            }

            return;
        }

        // A copy that is running now is left to end: deleting under it would leave the container behind.
        if ($status !== TemplateCopyStatus::Copying || $this->needsJob($row)) {
            $row->updateIfStatus($status, ['status' => TemplateCopyStatus::Deleting]);
        }
    }

    private function needsJob(SandboxTemplateCopy $row): bool
    {
        return match ($row->status) {
            TemplateCopyStatus::Pending => $this->isOlderThan($row->last_attempt_at, self::STALE_MINUTES),
            TemplateCopyStatus::Copying => $this->isOlderThan($row->started_at, self::STALE_MINUTES),
            TemplateCopyStatus::Failed => $this->isOlderThan($row->last_attempt_at, self::FAILED_RETRY_MINUTES),
            TemplateCopyStatus::Ready, TemplateCopyStatus::Deleting => false,
        };
    }

    private function isOlderThan(?\DateTimeInterface $moment, int $minutes): bool
    {
        return $moment === null || $moment < now()->subMinutes($minutes);
    }

    /** The command runs each minute, so each unreadable value is logged only the first time. */
    private function logUnreadableSnapshot(Repository $repository, string $snapshot): void
    {
        if (Cache::add("sandbox-template-copies:unreadable:{$repository->id}:{$snapshot}", true)) {
            Log::channel('yak')->warning('A template without a version is not copied to other servers', [
                'repository' => $repository->slug,
                'snapshot' => $snapshot,
            ]);
        }
    }
}
