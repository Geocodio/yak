<?php

namespace App\Services\Projects;

use App\Contracts\SandboxShell;
use App\Models\ProjectFile;
use App\Models\ProjectFileUse;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadShell;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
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

    public function __construct(private readonly ProjectFiles $files, private readonly ThreadActions $actions) {}

    /**
     * Brings the folder up to date before a turn.
     *
     * @return string|null what Claude must know: which files have a new version, and which did not open
     */
    public function bringUpToDate(Thread $thread): ?string
    {
        $root = $thread->rootThread();

        // A thread that never knew a project has no folder.
        if ($root->project_id === null && blank($thread->runner_project_fingerprint)) {
            return null;
        }

        try {
            return $this->sync($thread, $root);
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

    private function sync(Thread $thread, Thread $root): ?string
    {
        $shell = ThreadShell::for($thread);
        $container = (string) $thread->sandbox_container;
        $present = $this->present($shell, $container);
        $uses = ProjectFileUse::query()->where('thread_id', $root->id)->get()->keyBy('project_file_id');
        $wanted = $this->files->readableIn($thread)->keyBy('public_id');
        $new = [];
        $failed = [];
        $isChanged = false;

        foreach ($present as $publicId => $entry) {
            $file = $wanted->get($publicId);

            if ($file === null || $file->name !== $entry['name']) {
                $this->asRoot($shell, $container, 'rm -f -- ' . escapeshellarg(self::DIRECTORY . '/' . basename($entry['name'])));
                unset($present[$publicId]);
                $isChanged = true;
            }
        }

        foreach ($wanted as $publicId => $file) {
            $use = $uses->get($file->id);

            // The thread that gave this version has it in its own shared folder.
            if ($use?->given_version === $file->current_version && ! isset($present[$publicId])) {
                continue;
            }

            if (($present[$publicId]['version'] ?? null) === $file->current_version) {
                $this->remember($file, $root, $use, true);

                continue;
            }

            $isDelivered = $this->push($shell, $container, $file);
            $isKnown = $use?->delivered_version !== null || $use?->given_version !== null;
            $this->remember($file, $root, $use, $isDelivered);

            if (! $isDelivered) {
                $failed[] = $file->name;

                continue;
            }

            $present[$publicId] = ['name' => $file->name, 'version' => $file->current_version];
            $isChanged = true;

            if ($isKnown && $use?->given_version !== $file->current_version) {
                $new[] = $file->name;
            }
        }

        if ($isChanged) {
            $shell->run($container, 'mkdir -p ' . self::DIRECTORY . ' && cat > ' . self::LIST, timeout: 10, asRoot: true, input: (string) json_encode($present));
        }

        $notes = [
            ...$new === [] ? [] : ['These files of the project have a new version since you last had them. Read them again before you go on: ' . implode(', ', $new) . '.'],
            ...$failed === [] ? [] : ['These files of the project did not open this time. The project still has them. Go on without them, and say so when you need one: ' . implode(', ', $failed) . '.'],
        ];

        return $notes === [] ? null : implode(' ', $notes);
    }

    /**
     * @return array<string, array{name: string, version: int}> by public id
     */
    private function present(SandboxShell $shell, string $container): array
    {
        $listed = json_decode($shell->run($container, 'cat ' . self::LIST . ' 2>/dev/null || true', timeout: 10, asRoot: true)->output(), true);

        return array_filter(is_array($listed) ? $listed : [], fn (mixed $entry): bool => is_array($entry) && is_string($entry['name'] ?? null) && is_int($entry['version'] ?? null));
    }

    private function push(SandboxShell $shell, string $container, ProjectFile $file): bool
    {
        $path = ProjectFiles::pathOf($file, $file->current_version);

        try {
            if ($path === null || ! File::exists($path)) {
                throw new RuntimeException('The file is missing from the artifacts disk.');
            }

            $remote = self::DIRECTORY . '/' . $file->name;
            $this->asRoot($shell, $container, 'mkdir -p ' . self::DIRECTORY);
            $shell->pushFile($container, $path, $remote);
            $this->asRoot($shell, $container, 'chown yak:yak ' . self::DIRECTORY . ' ' . escapeshellarg($remote));

            return true;
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('Could not put a project file into the sandbox', ['container' => $container, 'project_file_id' => $file->id, 'error' => $exception->getMessage()]);

            return false;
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

    private function asRoot(SandboxShell $shell, string $container, string $command): void
    {
        $result = $shell->run($container, $command, timeout: 10, asRoot: true);

        if ($result->failed()) {
            throw new RuntimeException("`{$command}` failed: " . trim($result->errorOutput()));
        }
    }
}
