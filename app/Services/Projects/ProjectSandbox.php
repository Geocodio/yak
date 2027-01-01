<?php

namespace App\Services\Projects;

use App\Contracts\SandboxShell;
use App\Exceptions\SandboxServerUnreachable;
use App\Models\ProjectFile;
use App\Models\ProjectFileUse;
use App\Models\ProjectFileVersion;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadShell;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

/**
 * Keeps the files of the project in the sandbox of a thread, outside its checkout, so they are never committed. The
 * folder holds a list of what lies there, so a sandbox that was restored or copied puts itself right.
 */
class ProjectSandbox
{
    public const string DIRECTORY = '/home/yak/project';

    private const string LIST = self::DIRECTORY . '/.yak-versions.json';

    public function __construct(private readonly ProjectFiles $files, private readonly ThreadActions $actions, private readonly ConnectionSensitivity $sensitivity) {}

    /**
     * Brings the folder up to date before a turn.
     *
     * @param  bool  $isForMessage  the result goes out with a message; else the next message says which files have a new version
     * @return string|null what Claude must know: which files have a new version, which opened after all, and which did not open
     */
    public function bringUpToDate(Thread $thread, bool $isForMessage = true): ?string
    {
        $root = $thread->rootThread();

        // A thread that never got a project file has no folder. One that left its project still has the old files in it.
        if ($root->project_id === null && ! ProjectFileUse::query()->where('thread_id', $root->id)->whereNotNull('delivered_version')->exists()) {
            return null;
        }

        try {
            return $this->sync($thread, $root, $isForMessage);
        } catch (SandboxServerUnreachable $unreachable) {
            // The turn waits for the server, and its next try brings the files.
            throw $unreachable;
        } catch (Throwable $exception) {
            // The turn goes on without the files; the thread page says which did not open.
            report($exception);

            return 'The files of the project could not be put into your sandbox this time. Go on without them, and say so when you need one.';
        }
    }

    /**
     * After a turn: which project files Claude opened in it, so the thread page says what the thread uses.
     */
    public function recordReads(Thread $thread, TaskRun $run): void
    {
        $root = $thread->rootThread();

        if ($root->project_id === null) {
            return;
        }

        // A path in the stored JSON has escaped slashes, and `_` stands for any one character.
        $said = ThreadEvent::query()
            ->where('thread_id', $thread->id)
            ->where('created_at', '>=', $run->started_at)
            ->where(fn ($events) => $events->where('payload', 'like', '%home_/yak_/project_/%')->orWhere('payload', 'like', '%/home/yak/project/%'))
            ->limit(500)
            ->get()
            ->map(fn (ThreadEvent $event): string => (string) json_encode($event->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            ->implode("\n");

        if ($said === '') {
            return;
        }

        foreach ($this->files->readableIn($thread) as $file) {
            if (! str_contains($said, self::DIRECTORY . "/{$file->name}")) {
                continue;
            }

            $use = ProjectFileUse::query()->where('project_file_id', $file->id)->where('thread_id', $root->id)->first();

            if ($use?->delivered_version !== null && $use->read_version !== $use->delivered_version) {
                $use->update(['read_version' => $use->delivered_version]);
                $this->actions->recordByYak($thread, 'project.file-read', $file->name);
                ThreadPageRevision::bump($thread->id);
            }
        }
    }

    private function sync(Thread $thread, Thread $root, bool $isForMessage): ?string
    {
        $shell = ThreadShell::for($thread);
        $container = (string) $thread->sandbox_container;
        $present = $this->present($shell, $container);
        $uses = ProjectFileUse::query()->with('artifact.task')->where('thread_id', $root->id)->get()->keyBy('project_file_id');
        $wanted = $this->files->readableIn($thread)->keyBy('public_id');
        $outdated = [];
        $failed = [];
        $isChanged = false;
        // A research sub-thread runs in the sandbox of its parent, and each of the two must hear of a new version.
        $runners = $thread->sharesParentSandbox() ? [$thread->id, (int) $thread->parent_thread_id] : [$thread->id];
        // By thread and file, the newest version that the thread made.
        $made = ProjectFileVersion::query()->whereIn('maker_thread_id', $runners)->whereIn('project_file_id', $wanted->modelKeys())->orderBy('version')->get()
            ->mapWithKeys(fn (ProjectFileVersion $version): array => ["{$version->maker_thread_id}:{$version->project_file_id}" => $version->version]);

        foreach ($present as $publicId => $entry) {
            $file = $wanted->get($publicId);

            if ($file === null || $file->name !== $entry['name']) {
                $this->asRoot($shell, $container, 'rm -f -- ' . escapeshellarg(self::DIRECTORY . '/' . basename($entry['name'])));
                unset($present[$publicId]);
                $isChanged = true;
            }
        }

        // From here on the thread can hold what these files hold, also when only some of them arrive or their project goes away.
        $this->sensitivity->recordReceived($root, $wanted->flatMap(fn (ProjectFile $file): array => $file->connection_ids)->unique());

        foreach ($wanted as $publicId => $file) {
            $use = $uses->get($file->id);

            // The thread that gave this version has it in its own shared folder. The rest of its family can have another sandbox.
            if ($use?->given_version === $file->current_version && $use->artifact?->task?->thread_id === $thread->id && ! isset($present[$publicId])) {
                continue;
            }

            if (($present[$publicId]['version'] ?? null) === $file->current_version) {
                $this->remember($file, $root, $use, true);

                continue;
            }

            $outdated[$publicId] = $file;
        }

        $delivered = $this->push($shell, $container, $outdated);

        foreach ($outdated as $publicId => $file) {
            $use = $uses->get($file->id);
            // `remember` moves the delivered version, so what each runner of this sandbox had is written down before it.
            $told = $present[$publicId]['told'] ?? [];

            foreach ($runners as $runnerId) {
                $told[$runnerId] = $this->knownVersion($told[$runnerId] ?? null, $runnerId, $root, $use, $made->get("{$runnerId}:{$file->id}"));
            }

            $isDelivered = in_array($publicId, $delivered, true);
            $this->remember($file, $root, $use, $isDelivered);

            if (! $isDelivered) {
                $failed[$publicId] = $file->name;

                if ($isForMessage) {
                    $entry = ['name' => $file->name, 'version' => $present[$publicId]['version'] ?? 0, 'told' => array_filter($told, is_int(...)) + [$thread->id => 0]];
                    $isChanged = $isChanged || $entry !== ($present[$publicId] ?? null);
                    $present[$publicId] = $entry;
                }

                continue;
            }

            $present[$publicId] = ['name' => $file->name, 'version' => $file->current_version, 'told' => array_filter($told, is_int(...))];
            $isChanged = true;
        }

        $new = [];
        $arrived = [];

        foreach ($isForMessage ? $present : [] as $publicId => $entry) {
            if (isset($failed[$publicId]) || ($entry['told'][$thread->id] ?? null) === $entry['version']) {
                continue;
            }

            // Another runner can have put the version here that this one made.
            $fileId = $wanted->get($publicId)?->id;
            $toldVersion = $this->knownVersion($entry['told'][$thread->id] ?? null, $thread->id, $root, $uses->get($fileId), $made->get("{$thread->id}:{$fileId}"));

            // A runner that never had the file reads it like any other: it is not new to it.
            if ($toldVersion === 0) {
                $arrived[] = $entry['name'];
            } elseif ($toldVersion !== null && $toldVersion < $entry['version']) {
                $new[] = $entry['name'];
            }

            $present[$publicId]['told'][$thread->id] = $entry['version'];
            $isChanged = true;
        }

        if ($isChanged) {
            $shell->run($container, 'mkdir -p ' . self::DIRECTORY . ' && cat > ' . self::LIST, timeout: 10, asRoot: true, input: (string) json_encode($present));
        }

        $notes = [
            ...$new === [] ? [] : ['These files of the project have a new version since you last had them. Read them again before you go on: ' . implode(', ', $new) . '.'],
            ...$arrived === [] ? [] : ['These files of the project did not open before and are in the folder now. Read them when you need them: ' . implode(', ', $arrived) . '.'],
            ...$failed === [] ? [] : ['These files of the project did not open this time. The project still has them. Go on without them, and say so when you need one: ' . implode(', ', $failed) . '.'],
        ];

        return $notes === [] ? null : implode(' ', $notes);
    }

    /**
     * The newest version a runner had: the one it was told of or, when the list does not say, the one its sandbox got,
     * and the ones it made or gave itself. The uses are kept for the whole family, so a delivery counts only for the main thread.
     */
    private function knownVersion(?int $toldVersion, int $threadId, Thread $root, ?ProjectFileUse $use, ?int $madeVersion): ?int
    {
        $toldVersion ??= $threadId === $root->id ? $use?->delivered_version : null;
        $isGiver = ($use->artifact->task->thread_id ?? $root->id) === $threadId;

        $versions = array_filter([$toldVersion, $madeVersion, $isGiver ? $use?->given_version : null], is_int(...));

        return $versions === [] ? null : max($versions);
    }

    /**
     * @return array<string, array{name: string, version: int, told: array<int, int>}> by public id; `version` is 0 for a file that never arrived; `told` is the version that each thread of this sandbox knows of, by thread id, and 0 when it heard that the file did not open
     */
    private function present(SandboxShell $shell, string $container): array
    {
        $listed = json_decode($shell->run($container, 'cat ' . self::LIST . ' 2>/dev/null || true', timeout: 10, asRoot: true)->output(), true);
        $entries = array_filter(is_array($listed) ? $listed : [], fn (mixed $entry): bool => is_array($entry) && is_string($entry['name'] ?? null) && is_int($entry['version'] ?? null));

        return array_map(fn (array $entry): array => ['name' => $entry['name'], 'version' => $entry['version'], 'told' => is_array($entry['told'] ?? null) ? $entry['told'] : []], $entries);
    }

    /**
     * Puts the files into the folder in one archive, so many of them take no longer than one.
     *
     * @param  array<string, ProjectFile>  $files  by public id
     * @return list<string> the public ids of the ones that arrived
     */
    private function push(SandboxShell $shell, string $container, array $files): array
    {
        $paths = array_filter(array_map(fn (ProjectFile $file): ?string => ProjectFiles::pathOf($file, $file->current_version), $files));

        if (count($paths) < count($files)) {
            Log::channel('yak')->warning('Project files are missing from the artifacts disk', ['container' => $container, 'public_ids' => array_keys(array_diff_key($files, $paths))]);
        }

        if ($paths === []) {
            return [];
        }

        $names = array_map(fn (string $publicId): string => "./{$files[$publicId]->name}", array_keys($paths));
        $stage = (string) tempnam(sys_get_temp_dir(), 'project-files');
        $archive = "{$stage}.tar";
        $remote = self::DIRECTORY . '/.yak-files.tar';

        try {
            File::delete($stage);
            File::makeDirectory($stage, 0700);

            foreach ($paths as $publicId => $path) {
                symlink($path, "{$stage}/{$files[$publicId]->name}");
            }

            Process::run(['tar', '--dereference', '-cf', $archive, '-C', $stage, ...$names])->throw();
            $shell->pushFile($container, $archive, $remote);
            $this->asRoot($shell, $container, "tar --no-same-owner --no-same-permissions -xf {$remote} -C " . self::DIRECTORY . "; code=\$?; rm -f {$remote}; exit \$code", 120);

            return array_keys($paths);
        } catch (SandboxServerUnreachable $unreachable) {
            throw $unreachable;
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('Could not put project files into the sandbox', ['container' => $container, 'error' => $exception->getMessage()]);
            // Some can lie there without a place on the list, and nothing would take them away.
            rescue(fn () => $this->asRoot($shell, $container, 'cd ' . self::DIRECTORY . ' && rm -f -- ' . implode(' ', array_map(escapeshellarg(...), $names))), report: false);

            return [];
        } finally {
            File::deleteDirectory($stage);
            File::delete($archive);
        }
    }

    private function remember(ProjectFile $file, Thread $root, ?ProjectFileUse $use, bool $isDelivered): void
    {
        $state = $isDelivered ? ['delivered_version' => $file->current_version, 'failed_at' => null] : ['failed_at' => now()];

        if ($use === null || $use->failed_at !== null || ! $isDelivered || $use->delivered_version !== $file->current_version) {
            ProjectFileUse::query()->updateOrCreate(['project_file_id' => $file->id, 'thread_id' => $root->id], $state);
            ThreadPageRevision::bump($root->id);
        }
    }

    private function asRoot(SandboxShell $shell, string $container, string $command, int $timeout = 10): void
    {
        $result = $shell->run($container, $command, timeout: $timeout, asRoot: true);

        if ($result->failed()) {
            throw new RuntimeException("`{$command}` failed: " . trim($result->errorOutput()));
        }
    }
}
