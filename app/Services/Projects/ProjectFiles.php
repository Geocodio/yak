<?php

namespace App\Services\Projects;

use App\Exceptions\ThreadActionRefused;
use App\Models\Artifact;
use App\Models\Connection;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\ProjectFileUse;
use App\Models\ProjectFileVersion;
use App\Models\ProjectMove;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ConnectionAccess;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\Secrets\ThreadSecrets;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The files of a project. Yak keeps its own copy of every version. Two threads can change the same file at the same
 * time: the second one then gets a file of its own beside the first, and nothing is overwritten.
 */
class ProjectFiles
{
    public const int MAX_FILES = 100;

    public const string NAME_PATTERN = '/^[A-Za-z0-9_][A-Za-z0-9._ -]*$/';

    public function __construct(private readonly RepositoryPeople $people, private readonly ThreadActions $actions, private readonly ConnectionAccess $connectionAccess, private readonly ConnectionSensitivity $sensitivity, private readonly ThreadSecrets $secrets) {}

    /**
     * Puts a shared file of the thread into its project, as a new file or as the next version of the one it has there.
     *
     * @param  bool  $knowsLatest  Claude gave the file on purpose, so it knows the version that lies in its sandbox. A file
     *                             that only changed on disk builds on the version the thread gave before.
     * @param  bool  $isQuiet  leaves out the line in the conversation, because the page says it already
     * @return array{file: ProjectFile, outcome: 'added'|'updated'|'unchanged'|'kept_both'}
     *
     * @throws ThreadActionRefused when the thread has no project, the project is full, or the file can hold a key of the thread
     */
    public function give(Thread $thread, Artifact $artifact, bool $knowsLatest = true, ?User $by = null, bool $isQuiet = false): array
    {
        $root = $thread->rootThread();
        $path = Storage::disk('artifacts')->path((string) $artifact->disk_path);
        $hash = is_file($path) ? (string) hash_file('sha256', $path) : throw ThreadActionRefused::because('file_missing', "{$artifact->filename} is not in the shared folder.");

        if (($reason = $this->keyReason($thread, $artifact, $path)) !== null) {
            throw ThreadActionRefused::because('file_holds_key', "{$artifact->filename} stays in this thread: {$reason}.");
        }

        $given = DB::transaction(function () use ($thread, $root, $artifact, $knowsLatest, $by, $path, $hash): array {
            // The lock on the thread comes first, as in a move, so a thread that turns private meanwhile gives nothing.
            $projectId = Thread::query()->withoutGlobalScopes()->lockForUpdate()->whereKey($root->id)->value('project_id');
            $project = Project::query()->lockForUpdate()->whereKey($projectId)->first()
                ?? throw ThreadActionRefused::because(ThreadActionRefused::PROJECT_CHANGED, 'This thread is in no project.');
            $own = ProjectFileUse::query()->where('thread_id', $root->id)->where('artifact_id', $artifact->id)->whereHas('file', fn ($files) => $files->where('project_id', $project->id)->whereNull('removed_at'))->latest('id')->first();
            $file = $own->file ?? $project->files()->where('name', (string) $artifact->filename)->first();

            if ($file === null) {
                $file = $this->create($project, (string) $artifact->filename, $root, $by, $path, $hash, maker: $thread);
                $this->remember($file, $root, $artifact);

                return ['file' => $file, 'outcome' => 'added'];
            }

            $latest = $file->versions()->reorder()->latest('version')->firstOrFail();
            $use = $own ?? ProjectFileUse::query()->where('thread_id', $root->id)->where('project_file_id', $file->id)->first();

            if ($latest->hash === $hash) {
                $this->remember($file, $root, $artifact);

                return ['file' => $file, 'outcome' => 'unchanged'];
            }

            $base = max((int) $use?->given_version, $knowsLatest ? (int) $use?->delivered_version : 0);

            if ($base < $latest->version && $latest->thread_id !== $root->id) {
                $other = $this->create($project, $this->freeName($project, $file->name), $root, $by, $path, $hash, $file, $thread);
                ProjectFileUse::query()->where('thread_id', $root->id)->where('project_file_id', $file->id)->update(['artifact_id' => null]);
                $this->remember($other, $root, $artifact);

                return ['file' => $other, 'outcome' => 'kept_both'];
            }

            $this->addVersion($file, $latest->version + 1, $root, $by, $path, $hash, $thread);
            $this->remember($file, $root, $artifact);

            return ['file' => $file, 'outcome' => 'updated'];
        });

        if (! $isQuiet) {
            $this->say($thread, $given['file'], $given['outcome']);
        }

        return $given;
    }

    /**
     * After a turn: the project files that this thread gave and changed since get their next version.
     */
    public function followThread(Thread $thread): void
    {
        $root = $thread->rootThread();
        $projectId = $root->project_id;

        if ($projectId === null) {
            return;
        }

        $uses = ProjectFileUse::query()
            ->where('thread_id', $root->id)
            ->whereHas('artifact', fn ($artifacts) => $artifacts->whereIn('yak_task_id', YakTask::query()->withoutGlobalScopes()->where('thread_id', $thread->id)->select('id')))
            ->whereHas('file', fn ($files) => $files->where('project_id', $projectId)->whereNull('removed_at'))
            ->with(['artifact', 'file.versions'])
            ->get();

        foreach ($uses as $use) {
            $given = $use->file?->versions->firstWhere('version', $use->given_version);
            $path = Storage::disk('artifacts')->path((string) $use->artifact?->disk_path);

            if ($use->artifact === null || ! is_file($path)) {
                continue;
            }

            $hash = hash_file('sha256', $path);

            // `withdraw` can have brought the given version back under a new number. The thread did not change it, and must still hear of that number.
            $isUnchanged = $given === null ? $use->file?->versions->where('version', '>', $use->given_version)->contains('hash', $hash) : $given->hash === $hash;

            if (! $isUnchanged && $this->keyReason($thread, $use->artifact, $path) === null) {
                $this->give($thread, $use->artifact, knowsLatest: false);
            }
        }
    }

    /**
     * Why the file must not leave the thread. The other threads of the project do not know its keys, so they would neither
     * hide one nor stop a push of it. The name counts too: it is in the prompt of each of those threads.
     */
    private function keyReason(Thread $thread, Artifact $artifact, string $path): ?string
    {
        // A file can be large, so it is read only when there is a key to look for.
        if ($this->secrets->seenValues($thread) === []) {
            return null;
        }

        $content = (string) file_get_contents($path);

        return match (true) {
            $this->secrets->bringsUnknownKey("{$artifact->filename}\n{$content}", $thread, null) => 'it holds a key that a person shared with this thread',
            $this->secrets->mayHideUnknownKey($content, $thread, null) => 'it is neither text nor a picture, so Yak cannot check it for the keys of this thread',
            default => null,
        };
    }

    /**
     * A person adds files on the project page. A name that is taken gets a number, so nothing is overwritten.
     *
     * @param  array<UploadedFile>  $uploads
     * @return list<ProjectFile>
     *
     * @throws ThreadActionRefused when the project is full
     */
    public function upload(Project $project, array $uploads, User $user): array
    {
        try {
            return array_values(array_map(fn (UploadedFile $upload): ProjectFile => $this->uploadOne($project, $upload, $user), $uploads));
        } finally {
            // Also when the project got full on the way: the files before that are in.
            $this->reloadThreads($project);
        }
    }

    private function uploadOne(Project $project, UploadedFile $upload, User $user): ProjectFile
    {
        $path = (string) $upload->getRealPath();
        $name = self::cleanName($upload->getClientOriginalName());

        return DB::transaction(function () use ($project, $name, $user, $path): ProjectFile {
            $locked = Project::query()->lockForUpdate()->findOrFail($project->id);

            return $this->create($locked, $this->freeName($locked, $name), null, $user, $path, (string) hash_file('sha256', $path));
        });
    }

    public function remove(ProjectFile $file): void
    {
        $file->update(['removed_at' => now()]);
        $this->reloadThreads($file->project()->firstOrFail());
    }

    public function restore(ProjectFile $file): void
    {
        DB::transaction(function () use ($file): void {
            $project = Project::query()->lockForUpdate()->findOrFail($file->project_id);

            // Another file can have taken the name since.
            if ($file->removed_at !== null) {
                $file->update(['removed_at' => null, 'name' => $this->freeName($project, $file->name)]);
            }
        });
        $this->reloadThreads($file->project()->firstOrFail());
    }

    /**
     * The thread is private again: what it gave to any project since the move goes out for good, also the versions of a
     * file that others gave. It was for the team only because the thread was. The thread keeps its own files.
     */
    public function withdraw(Thread $root, ProjectMove $move): void
    {
        $versions = ProjectFileVersion::query()
            ->where('thread_id', $root->id)
            ->where('created_at', '>=', $move->created_at)
            ->get();
        ProjectFileVersion::query()->whereKey($versions->modelKeys())->delete();

        foreach (ProjectFile::query()->whereKey($versions->pluck('project_file_id')->unique())->get() as $file) {
            $latest = $file->versions()->reorder()->latest('version')->first();

            if ($latest === null) {
                $file->delete();
            } elseif ($latest->version < $file->current_version) {
                // The version before comes back under a new number, so a sandbox that holds the withdrawn one gets it. Nobody made
                // it under that number: its maker, which can have read the withdrawn one, must hear of it like the others.
                $latest->update(['version' => $file->current_version + 1, 'maker_thread_id' => null]);
                $file->update(['current_version' => $latest->version, 'repositories' => $latest->repositories, 'connection_ids' => $latest->connection_ids]);
            }
        }

        DB::afterCommit(fn () => Storage::disk('artifacts')->delete($versions->pluck('path')->all()));
    }

    /**
     * The files that the person may open. One from a repository that they cannot open stays closed to them, and so does one
     * of a thread that read a sensitive connection which they may not use.
     *
     * @param  Collection<int, ProjectFile>  $files
     * @return Collection<int, ProjectFile>
     */
    public function openableBy(User $user, Collection $files): Collection
    {
        $closed = $this->idsWithConnection($files, fn (Connection $connection): bool => ! $this->connectionAccess->isFor($user, $connection));

        return $files->filter(fn (ProjectFile $file): bool => ! isset($closed[$file->id]) && array_all($file->repositories, fn (string $slug): bool => $this->people->canSeeSlug($user, $slug)));
    }

    /**
     * The files that can hold data of a sensitive connection for which the check says yes.
     *
     * @param  Collection<int, ProjectFile>  $files
     * @param  callable(Connection): bool  $isClosed
     * @return array<int, true> by file id
     */
    private function idsWithConnection(Collection $files, callable $isClosed): array
    {
        $ids = $files->flatMap(fn (ProjectFile $file): array => $file->connection_ids)->unique();
        $closed = $ids->isEmpty() ? [] : Connection::withTrashed()->with('users')->where('is_sensitive', true)->whereKey($ids)->get()->filter($isClosed)->modelKeys();

        return array_fill_keys($files->filter(fn (ProjectFile $file): bool => array_intersect($file->connection_ids, $closed) !== [])->modelKeys(), true);
    }

    /**
     * The files that Claude may read in the thread: only what everyone who sees the thread can open too.
     *
     * @return Collection<int, ProjectFile>
     */
    public function readableIn(Thread $thread): Collection
    {
        $project = $thread->currentProject();

        if ($project === null) {
            return new Collection;
        }

        $files = $project->files()->get();

        $root = $thread->rootThread();
        $closed = $this->idsWithConnection($files, fn (Connection $connection): bool => ! $this->sensitivity->mayAllUse($root, $connection));
        $files = $files->reject(fn (ProjectFile $file): bool => isset($closed[$file->id]))->values();

        if ($files->every(fn (ProjectFile $file): bool => $file->repositories === [])) {
            return $files;
        }

        $open = [...$this->people->openToReadersOf($thread), ...$this->people->repositoriesOfFamily($thread)];

        return $files->filter(fn (ProjectFile $file): bool => array_diff($file->repositories, $open) === [])->values();
    }

    public static function pathOf(ProjectFile $file, int $version): ?string
    {
        $path = ProjectFileVersion::query()->where('project_file_id', $file->id)->where('version', $version)->value('path');
        $disk = Storage::disk('artifacts');

        return is_string($path) && $disk->exists($path) ? $disk->path($path) : null;
    }

    private static function cleanName(string $name): string
    {
        $extension = Str::lower((string) preg_replace('/[^A-Za-z0-9]/', '', pathinfo($name, PATHINFO_EXTENSION)));
        $base = trim((string) preg_replace('/[^A-Za-z0-9._ -]+/', '-', Str::ascii(pathinfo($name, PATHINFO_FILENAME))), ' .-');

        return Str::limit($base === '' ? 'file' : $base, 150, '') . ($extension === '' ? '' : ".{$extension}");
    }

    private function freeName(Project $project, string $name): string
    {
        $taken = array_map(mb_strtolower(...), $project->files()->pluck('name')->all());
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $base = pathinfo($name, PATHINFO_FILENAME);
        $free = $name;

        for ($number = 2; in_array(mb_strtolower($free), $taken, true); $number++) {
            $free = "{$base} {$number}" . ($extension === '' ? '' : ".{$extension}");
        }

        return $free;
    }

    private function create(Project $project, string $name, ?Thread $root, ?User $by, string $path, string $hash, ?ProjectFile $beside = null, ?Thread $maker = null): ProjectFile
    {
        if ($project->files()->count() >= self::MAX_FILES) {
            throw ThreadActionRefused::because('project_full', 'A project holds up to ' . self::MAX_FILES . ' files. Remove one first.');
        }

        $file = ProjectFile::query()->create(['project_id' => $project->id, 'name' => $name, 'thread_id' => $root?->id, 'user_id' => $by?->id, 'repositories' => [], 'kept_beside_file_id' => $beside?->id]);
        $this->addVersion($file, 1, $root, $by, $path, $hash, $maker);

        return $file;
    }

    private function addVersion(ProjectFile $file, int $version, ?Thread $root, ?User $by, string $path, string $hash, ?Thread $maker): void
    {
        $copy = "projects/{$file->project_id}/{$file->public_id}/{$version}";
        $stream = fopen($path, 'rb');

        if ($stream === false || ! Storage::disk('artifacts')->put($copy, $stream)) {
            throw ThreadActionRefused::because('file_not_saved', "Yak could not save {$file->name}. Try again.");
        }

        $repositories = $root === null ? $file->repositories : array_values(array_unique([...$file->repositories, ...$this->people->repositoriesOfFamily($root)]));
        $connectionIds = $root === null ? $file->connection_ids : array_values(array_unique([...$file->connection_ids, ...ThreadConnectionUse::query()->where('root_thread_id', $root->id)->pluck('connection_id')->map(fn (mixed $id): int => (int) $id)->all()]));
        $file->versions()->create(['version' => $version, 'path' => $copy, 'hash' => $hash, 'bytes' => (int) filesize($path), 'thread_id' => $root?->id, 'maker_thread_id' => $maker?->id, 'user_id' => $by?->id, 'repositories' => $repositories, 'connection_ids' => $connectionIds]);
        $file->update(['current_version' => $version, 'repositories' => $repositories, 'connection_ids' => $connectionIds]);
    }

    private function remember(ProjectFile $file, Thread $root, Artifact $artifact): void
    {
        ProjectFileUse::query()->updateOrCreate(['project_file_id' => $file->id, 'thread_id' => $root->id], ['artifact_id' => $artifact->id, 'given_version' => $file->current_version]);
    }

    private function say(Thread $thread, ProjectFile $file, string $outcome): void
    {
        if ($outcome === 'unchanged') {
            return;
        }

        $this->actions->recordByYak($thread, match ($outcome) {
            'added' => 'project.file-added',
            'updated' => 'project.file-updated',
            default => 'project.file-kept-both',
        }, $file->name, $file->project->name ?? null);
        $this->reloadThreads($file->project()->firstOrFail());
    }

    private function reloadThreads(Project $project): void
    {
        DB::afterCommit(fn () => rescue(function () use ($project): void {
            foreach (Thread::query()->withoutGlobalScopes()->where('project_id', $project->id)->where('status', 'open')->pluck('id') as $threadId) {
                ThreadPageRevision::bump((int) $threadId);
            }
        }));
    }
}
