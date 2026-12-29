<?php

namespace App\Services\Sandboxes;

use App\DataTransferObjects\SandboxReference;
use App\DataTransferObjects\TemplateSnapshotRef;
use App\Enums\TemplateCopyStatus;
use App\Models\Repository;
use App\Models\SandboxTemplateCopy;
use App\Services\IncusSandboxManager;
use Illuminate\Database\Eloquent\Builder;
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

    public const string BASE_CONTAINER_PREFIX = self::BASE_NAME . '-v';

    /** Exactly the names containerName() gives a copy; the group is the version. */
    private const string COPY_NAME = '/^(?:yak-tpl-[a-z0-9-]+-r\d+-v(?=\d+$)|yak-base-v(?=\d+(?:-[0-9a-f]{12})?$))([0-9a-f-]+)$/D';

    /** A queued or running copy that is silent for this long is lost. */
    private const int STALE_MINUTES = 20;

    public const int FAILED_RETRY_MINUTES = 60;

    /** A sandbox that starts from a replaced copy needs it a little longer. */
    private const int REPLACED_KEEP_MINUTES = 10;

    public function __construct(private readonly IncusSandboxManager $sandbox) {}

    /** The id keeps apart two repositories whose slugs give one template name. */
    public static function containerName(string $templateContainer, string $version, ?int $repositoryId = null): string
    {
        $suffix = ($repositoryId === null ? '' : "-r{$repositoryId}") . "-v{$version}";
        $name = $templateContainer . $suffix;

        if (strlen($name) <= self::NAME_MAX_LENGTH) {
            return $name;
        }

        $hash = '-' . substr(sha1($name), 0, 8);

        return substr($templateContainer, 0, self::NAME_MAX_LENGTH - strlen($hash . $suffix)) . $hash . $suffix;
    }

    public static function isCopyName(string $name): bool
    {
        return strlen($name) <= self::NAME_MAX_LENGTH && preg_match(self::COPY_NAME, $name) === 1;
    }

    /** Gives a copy that has no row a row to delete it by. A row that exists stays as it is. */
    public function retireLeftover(string $server, string $container): void
    {
        if (! self::isCopyName($container) || preg_match(self::COPY_NAME, $container, $matches) !== 1) {
            return;
        }

        SandboxTemplateCopy::query()->firstOrCreate(
            ['server' => $server, 'container' => $container],
            ['source' => '', 'version' => $matches[1], 'status' => TemplateCopyStatus::Deleting],
        );
    }

    /**
     * The copies that wait for a worker or run now.
     *
     * @param  list<string>|null  $servers  only these, or all
     */
    public function queuedCount(?array $servers = null): int
    {
        return SandboxTemplateCopy::query()
            ->when($servers !== null, fn (Builder $query) => $query->whereIn('server', $servers))
            ->whereIn('status', [TemplateCopyStatus::Pending, TemplateCopyStatus::Copying])
            ->where('last_attempt_at', '>=', now()->subMinutes(self::STALE_MINUTES))
            ->count();
    }

    /**
     * Creates the missing rows of a server, retires the rows it no longer needs and returns the
     * rows that need a copy job now.
     *
     * @param  array<int|string, Template>|null  $templates  from {@see self::templates()}, to load them once for many servers
     * @return list<SandboxTemplateCopy>
     */
    public function sync(string $server, ?array $templates = null): array
    {
        if ($server === SandboxReference::LOCAL) {
            return [];
        }

        $templates ??= $this->templates();
        $rows = SandboxTemplateCopy::query()->where('server', $server)->get()->keyBy('container');

        foreach ($rows as $row) {
            $this->retire($row, $templates, $rows);
        }

        $due = [];

        foreach ($templates as $template) {
            $row = $rows->get($template['container']);

            if ($row === null) {
                $row = SandboxTemplateCopy::query()->createOrFirst(
                    ['server' => $server, 'container' => $template['container']],
                    [...$template, 'status' => TemplateCopyStatus::Pending],
                );

                // A revoke that ran while the list was made does not cover a row made after it.
                if ($row->wasRecentlyCreated && ! $this->isStillWanted($row)) {
                    $row->updateIfStatus(TemplateCopyStatus::Pending, ['status' => TemplateCopyStatus::Deleting]);
                }
            }

            // A row that still waits for its delete keeps the name; the next run after that creates it anew.
            if ($this->needsJob($row)) {
                $due[] = $row;
            }
        }

        return $due;
    }

    /**
     * Whether the server should still have this copy, from the repository as it is now. Ask just
     * before a copy counts as ready.
     */
    public function isStillWanted(SandboxTemplateCopy $copy): bool
    {
        if ($this->isBaseImage($copy)) {
            return $this->isCopyOf($copy, $this->baseTemplate());
        }

        $repository = $copy->repository_id === null
            ? null
            : Repository::query()->withoutVisibilityScope()->find($copy->repository_id);
        $template = $repository === null ? null : $this->templateOf($repository);

        return $template !== null
            && $this->isCopyOf($copy, $template)
            && Repository::query()->withoutVisibilityScope()->where('sandbox_snapshot', $template['source'])->count() === 1;
    }

    /**
     * What a sandbox on this server clones from, or null when the server has no usable copy. The
     * repository is read again, because it can change after the caller loaded it.
     */
    public function sourceFor(Repository $repository, string $server): ?string
    {
        $copy = SandboxTemplateCopy::query()
            ->where('server', $server)
            ->where('repository_id', $repository->id)
            ->where('status', TemplateCopyStatus::Ready)
            ->whereNull('replaced_at')
            ->get()
            ->first(fn (SandboxTemplateCopy $copy): bool => $this->isStillWanted($copy));

        return $copy === null ? null : new SandboxReference($server, $copy->container) . '/' . TemplateTransfer::SNAPSHOT;
    }

    /**
     * The same question for many rows, answered from one list of templates().
     *
     * @param  array<int|string, Template>  $templates
     */
    public function isAmong(SandboxTemplateCopy $copy, array $templates): bool
    {
        $owner = $this->isBaseImage($copy) ? self::BASE_NAME : $copy->repository_id;

        return $owner !== null && isset($templates[$owner]) && $this->isCopyOf($copy, $templates[$owner]);
    }

    /** One statement, so no copy of the repository counts as ready on any server after it. */
    public function revoke(Repository $repository): void
    {
        SandboxTemplateCopy::query()
            ->where('repository_id', $repository->id)
            ->update(['status' => TemplateCopyStatus::Deleting]);
    }

    /**
     * Copies of real templates come before leftovers, which have no source.
     *
     * @return Collection<int, SandboxTemplateCopy>
     */
    public function deletable(string $server): Collection
    {
        return SandboxTemplateCopy::query()
            ->where('server', $server)
            ->where('status', TemplateCopyStatus::Deleting)
            ->orderByRaw("source = ''")
            ->orderBy('id')
            ->get();
    }

    /**
     * The templates every runner must have now, keyed by owner: the base image and one per repository.
     *
     * @return array<int|string, Template>
     */
    public function templates(): array
    {
        $templates = [self::BASE_NAME => $this->baseTemplate()];

        $repositories = Repository::query()
            ->withoutVisibilityScope()
            ->whereNotNull('sandbox_snapshot')
            ->where('sandbox_snapshot', '!=', '')
            ->orderBy('id')
            ->get();

        foreach ($repositories->groupBy('sandbox_snapshot') as $source => $sharing) {
            // One local container cannot hold two repositories, so nobody knows whose content it is.
            if ($sharing->count() > 1) {
                $this->logOnce("shared:{$source}", 'A template that several repositories point at is not copied to other servers', [
                    'repositories' => $sharing->pluck('slug')->all(),
                    'snapshot' => $source,
                ]);

                continue;
            }

            $repository = $sharing->sole();
            $template = $this->templateOf($repository);

            if ($template !== null) {
                $templates[$repository->id] = $template;
            }
        }

        return $templates;
    }

    /** @return Template */
    private function baseTemplate(): array
    {
        $version = (string) config('yak.sandbox.base_version', 1);
        $extrasHash = (string) config('yak.sandbox.base_extras_hash', '');

        if ($extrasHash !== '') {
            $version .= "-{$extrasHash}";
        }

        return [
            'repository_id' => null,
            'source' => config('yak.sandbox.base_template', self::BASE_NAME) . '/' . config('yak.sandbox.snapshot_name', 'ready'),
            'version' => $version,
            'container' => self::containerName(self::BASE_NAME, $version),
        ];
    }

    /**
     * The copy a runner must have of this repository, or null when it must have none.
     *
     * @return Template|null
     */
    private function templateOf(Repository $repository): ?array
    {
        $source = (string) $repository->sandbox_snapshot;

        if ($source === '' || $repository->is_workspace || ! $repository->is_active || ! $this->sandbox->isTemplateUpToDate($repository)) {
            return null;
        }

        $reference = TemplateSnapshotRef::parse($source);

        if ($reference === null) {
            $this->logOnce("unreadable:{$repository->id}:{$source}", 'A template without a version is not copied to other servers', [
                'repository' => $repository->slug,
                'snapshot' => $source,
            ]);

            return null;
        }

        return [
            'repository_id' => $repository->id,
            'source' => $source,
            'version' => (string) $reference->version,
            'container' => self::containerName(explode('/', $source)[0], (string) $reference->version, $repository->id),
        ];
    }

    private function isBaseImage(SandboxTemplateCopy $row): bool
    {
        return str_starts_with($row->container, self::BASE_CONTAINER_PREFIX);
    }

    /** @param  Template  $template */
    private function isCopyOf(SandboxTemplateCopy $row, array $template): bool
    {
        return $row->container === $template['container']
            && $row->repository_id === $template['repository_id']
            && $row->source === $template['source'];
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
        $owner = $this->isBaseImage($row) ? self::BASE_NAME : $row->repository_id;
        $template = $owner === null ? null : ($templates[$owner] ?? null);

        // The name alone does not say what is in a container.
        if ($template === null || ($template['container'] === $row->container && ! $this->isCopyOf($row, $template))) {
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
                $current = $rows->get($template['container']);

                if ($current?->status === TemplateCopyStatus::Ready && $this->isCopyOf($current, $template)) {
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
            // Queued again counts too, or a stuck row is offered each minute until a worker takes it.
            TemplateCopyStatus::Copying => $this->isOlderThan($row->started_at, self::STALE_MINUTES)
                && $this->isOlderThan($row->last_attempt_at, self::STALE_MINUTES),
            TemplateCopyStatus::Failed => $this->isOlderThan($row->last_attempt_at, self::FAILED_RETRY_MINUTES),
            TemplateCopyStatus::Ready, TemplateCopyStatus::Deleting => false,
        };
    }

    private function isOlderThan(?\DateTimeInterface $moment, int $minutes): bool
    {
        return $moment === null || $moment < now()->subMinutes($minutes);
    }

    /**
     * The command runs each minute, so each problem is logged only the first time.
     *
     * @param  array<string, mixed>  $context
     */
    private function logOnce(string $key, string $message, array $context): void
    {
        if (Cache::add("sandbox-template-copies:{$key}", true)) {
            Log::channel('yak')->warning($message, $context);
        }
    }
}
