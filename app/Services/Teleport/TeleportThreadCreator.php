<?php

namespace App\Services\Teleport;

use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\ThreadKind;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSessionKind;
use App\Enums\ThreadSource;
use App\Enums\ThreadVisibility;
use App\Exceptions\TeleportError;
use App\Mcp\ThreadReadAccess;
use App\Models\Device;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadSession;
use App\Models\YakTask;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\YakPromptBuilder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Creates the private, device-owned thread a first teleport up lands on.
 */
class TeleportThreadCreator
{
    public function __construct(private readonly BranchNamer $namer) {}

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<int, Repository>  $repositories  keyed like $validated['repos']
     */
    public function create(Device $device, array $validated, array $repositories, ?Thread $continuedFrom = null): Thread
    {
        $user = $device->user ?? throw new \LogicException('A device always has a user.');
        $title = trim((string) ($validated['title_hint'] ?? ''));
        $primary = $repositories[0];

        $thread = Thread::query()->create([
            'name' => $this->uniqueName($this->namer->slug($title)),
            'title' => mb_substr($title === '' ? 'Teleported session' : $title, 0, 200),
            'repo' => $primary->slug,
            'visibility' => ThreadVisibility::Private,
            'owner_user_id' => $user->id,
            'created_by_user_id' => $user->id,
            'continued_from_thread_id' => $continuedFrom?->id,
            'holds_text_of_another_thread' => $continuedFrom !== null && ThreadReadAccess::passesOnPrivateText($continuedFrom),
            'kind' => ThreadKind::General,
            'source' => ThreadSource::Teleport,
            'owner_side' => ThreadOwnerSide::Device,
            'owner_device_id' => $device->id,
            'owner_changed_at' => now(),
            'git_author_name' => $validated['git_name'] ?? null,
            'git_author_email' => $validated['git_email'] ?? null,
            'local_repo_path' => $validated['local_path'] ?? null,
        ]);

        // The session on the computer holds what the first thread read.
        if ($continuedFrom !== null) {
            app(ConnectionSensitivity::class)->copyUses($continuedFrom, $thread);
        }

        ThreadSession::query()->create([
            'thread_id' => $thread->id,
            'session_id' => $validated['session_id'],
            'kind' => ThreadSessionKind::Main,
        ]);

        $task = YakTask::query()->create([
            'source' => YakTask::SOURCE_TELEPORT,
            'repo' => $primary->slug,
            'external_id' => 'TELEPORT-' . Str::upper(Str::random(8)),
            'description' => '',
            'mode' => TaskMode::Fix,
            'thread_id' => $thread->id,
            'author_name' => $user->name,
            'started_by_user_id' => $user->id,
        ]);

        $this->syncRepositories($thread, $validated['repos'], $repositories);

        // Appending to the system prompt leaves the restored session's history untouched.
        $thread->forceFill(['append_system_prompt' => YakPromptBuilder::threadSystemPrompt($task, $thread)])->save();

        return $thread;
    }

    /**
     * Puts the requested directories in the order a thread can hold them: the first private repository is the primary
     * and a public one joins as context. The entries keep what the computer reported for them.
     *
     * @param  list<array<string, mixed>>  $requested
     * @param  array<int, Repository>  $repositories  keyed like $requested
     * @return array{requested: list<array<string, mixed>>, repositories: array<int, Repository>}
     *
     * @throws TeleportError when two public repositories are requested
     */
    public function arrange(array $requested, array $repositories): array
    {
        $indexBySlug = [];
        $extras = [];

        foreach ($requested as $index => $entry) {
            $indexBySlug[$repositories[$index]->slug] = $index;

            if ($index > 0) {
                $extras[] = ['repo' => $repositories[$index]->slug, 'role' => $entry['role']];
            }
        }

        try {
            $arranged = app(RepositoryMix::class)->arrange($repositories[0]->slug, $extras);
        } catch (ValidationException $refusal) {
            throw new TeleportError('validation_failed', (string) collect($refusal->errors())->flatten()->first(), 422);
        }

        $order = [['repo' => $arranged['primary'], 'role' => RepositoryRole::Primary->value], ...$arranged['extras']];
        $orderedEntries = [];
        $orderedRepositories = [];

        foreach ($order as $slot) {
            $index = $indexBySlug[$slot['repo']];
            $orderedEntries[] = [...$requested[$index], 'role' => $slot['role']];
            $orderedRepositories[] = $repositories[$index];
        }

        return ['requested' => $orderedEntries, 'repositories' => $orderedRepositories];
    }

    /**
     * Puts the repository that the thread already works in first and the rest in the order the computer gave. Nothing
     * changes when the upload does not hold it.
     *
     * @param  list<array<string, mixed>>  $requested
     * @param  array<int, Repository>  $repositories  keyed like $requested
     * @return array{requested: list<array<string, mixed>>, repositories: array<int, Repository>}
     */
    public function primaryFirst(Thread $thread, array $requested, array $repositories): array
    {
        $at = array_find_key($repositories, fn (Repository $repository): bool => $repository->slug === $thread->repo);

        if ($at === null || $at === 0) {
            return ['requested' => $requested, 'repositories' => $repositories];
        }

        $order = [$at, ...array_values(array_filter(array_keys($repositories), fn (int $index): bool => $index !== $at))];
        $orderedEntries = [];
        $orderedRepositories = [];

        foreach ($order as $position => $index) {
            $orderedEntries[] = [...$requested[$index], 'role' => $position === 0 ? RepositoryRole::Primary->value : ($requested[$index]['role'] === RepositoryRole::Primary->value ? RepositoryRole::Changes->value : $requested[$index]['role'])];
            $orderedRepositories[] = $repositories[$index];
        }

        return ['requested' => $orderedEntries, 'repositories' => $orderedRepositories];
    }

    /**
     * The rules of one thread that exists already, applied to an upload that went through {@see primaryFirst()}. A
     * thread keeps its repository and its GitHub account; a public repository is never added to a thread beside another
     * repository.
     *
     * @param  list<array<string, mixed>>  $requested
     * @param  array<int, Repository>  $repositories
     * @return array{requested: list<array<string, mixed>>, repositories: array<int, Repository>}
     *
     * @throws TeleportError when a public repository or another GitHub account would share the thread
     */
    public function arrangeForThread(Thread $thread, array $requested, array $repositories): array
    {
        $mix = app(RepositoryMix::class);
        $isHeld = $repositories[0]->slug === $thread->repo;
        $otherAccount = $mix->otherAccountInThread($thread, ...array_map(fn (Repository $repository): string => $repository->slug, array_values($repositories)));

        if ($otherAccount !== null) {
            throw new TeleportError('validation_failed', $otherAccount, 422);
        }

        if (! $isHeld) {
            if ($thread->hasPublicRepoLimits() || array_filter($repositories, fn (Repository $repository): bool => $mix->isPublic($repository->slug)) !== []) {
                throw new TeleportError('validation_failed', "This thread works in {$thread->repo}, which is not in this upload. " . RepositoryMix::ONE_THREAD_EACH, 422);
            }

            return ['requested' => $requested, 'repositories' => $repositories];
        }

        if ($thread->hasPublicRepoLimits()) {
            if (count($requested) > 1) {
                throw new TeleportError('validation_failed', RepositoryMix::LIMITED_THREAD_HAS_NO_EXTRAS, 422);
            }

            return ['requested' => $requested, 'repositories' => $repositories];
        }

        $arranged = $this->arrange($requested, $repositories);

        if ($arranged['repositories'][0]->slug !== $thread->repo) {
            throw new TeleportError('validation_failed', "This thread works in {$thread->repo}. " . RepositoryMix::ONE_THREAD_EACH, 422);
        }

        return $arranged;
    }

    /**
     * @param  list<array<string, mixed>>  $requested
     * @param  array<int, Repository>  $repositories
     */
    public function syncRepositories(Thread $thread, array $requested, array $repositories): void
    {
        $takenPaths = [];

        foreach ($requested as $index => $entry) {
            $role = RepositoryRole::from($entry['role']);
            $slug = $repositories[$index]->slug;
            $takenPaths[] = $sandboxPath = ThreadRepository::sandboxPathFor($slug, $role, $takenPaths);

            ThreadRepository::query()->updateOrCreate(
                ['thread_id' => $thread->id, 'repo' => $slug],
                ['role' => $role, 'sandbox_path' => $sandboxPath],
            );
        }
    }

    private function uniqueName(string $slug): string
    {
        $name = $slug;

        for ($suffix = 2; Thread::withoutGlobalScopes()->where('name', $name)->exists(); $suffix++) {
            $name = "{$slug}-{$suffix}";
        }

        return $name;
    }
}
