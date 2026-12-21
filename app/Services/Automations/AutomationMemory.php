<?php

namespace App\Services\Automations;

use App\Enums\AutomationRunState;
use App\Enums\GitHubVisibility;
use App\Exceptions\AutomationMemoryConflict;
use App\Models\Automation;
use App\Models\AutomationMemoryVersion;
use App\Models\AutomationRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What an automation wrote down for one repository. The versions in the database are the truth; the file in the
 * sandbox of a run is only the way the agent reads and edits it.
 */
class AutomationMemory
{
    /** Seconds a read of the file may take when a turn ends: a slow sandbox must never hold up settling the run. */
    private const READ_TIMEOUT_SECONDS = 20;

    public function __construct(
        private readonly AutomationMemoryFile $file,
        private readonly AutomationNotice $notice,
    ) {}

    public function current(Automation $automation, string $repository): ?AutomationMemoryVersion
    {
        return AutomationMemoryVersion::query()->where('automation_id', $automation->id)->where('repository', $repository)->orderByDesc('number')->first();
    }

    /**
     * @return Collection<int, AutomationMemoryVersion> the newest first
     */
    public function history(Automation $automation, string $repository, int $limit = 30): Collection
    {
        return AutomationMemoryVersion::query()->where('automation_id', $automation->id)->where('repository', $repository)->with('createdBy')->orderByDesc('number')->limit($limit)->get();
    }

    /**
     * The repository whose memory a run keeps.
     */
    public function repositoryOf(AutomationRun $run): string
    {
        return $run->repository ?? $run->automation->repository ?? Repository::workspace()->slug;
    }

    /**
     * Whether the repository is public now but its memory was last saved while it was not. Nothing of it reaches a run
     * and no run changes it until a person saves it, which counts as the review.
     */
    public function isFrozen(Automation $automation, string $repository): bool
    {
        $current = $this->current($automation, $repository);

        return $current !== null && ! $current->is_public && $this->isPublic($repository);
    }

    /**
     * Saves a new version. A run saves only a change; a person always saves, and a version saved on a frozen memory is
     * the review that thaws it. Returns null when nothing changed.
     *
     * @param  int|null  $baseNumber  the version a person edited from; a moved current version is a conflict
     *
     * @throws AutomationMemoryConflict
     */
    public function save(Automation $automation, string $repository, string $content, ?AutomationRun $run = null, ?User $user = null, ?string $note = null, ?int $baseNumber = null): ?AutomationMemoryVersion
    {
        $isPerson = $user !== null;

        return DB::transaction(function () use ($automation, $repository, $content, $run, $user, $note, $baseNumber, $isPerson): ?AutomationMemoryVersion {
            Automation::query()->lockForUpdate()->findOrFail($automation->id);

            // A person editing memory is looking after the automation.
            if ($isPerson) {
                Automation::query()->whereKey($automation->id)->update(['last_attended_at' => now()]);
            }
            $current = $this->current($automation, $repository);

            if ($isPerson && ($current->number ?? 0) !== ($baseNumber ?? 0)) {
                throw new AutomationMemoryConflict($current);
            }

            $sha = hash('sha256', $content);

            if ($current?->sha256 === $sha && (! $isPerson || ! $this->isFrozen($automation, $repository))) {
                return null;
            }

            if ($current === null && $content === '' && ! $isPerson) {
                return null;
            }

            return AutomationMemoryVersion::query()->create([
                'automation_id' => $automation->id,
                'repository' => $repository,
                'number' => ($current->number ?? 0) + 1,
                'content' => $content,
                'sha256' => $sha,
                'automation_run_id' => $run?->id,
                'created_by_user_id' => $user?->id,
                'note' => $note,
                'is_public' => $this->isPublic($repository),
            ]);
        });
    }

    /**
     * Makes an older version the current one, as a new version.
     */
    public function restore(Automation $automation, string $repository, AutomationMemoryVersion $version, User $user): AutomationMemoryVersion
    {
        $current = $this->current($automation, $repository);

        return $this->save($automation, $repository, $version->content, user: $user, note: "Restored version {$version->number}", baseNumber: $current?->number)
            ?? $current
            ?? throw new \LogicException('A restore of an existing version always has a version.');
    }

    /**
     * Whether a turn of a run for this repository works or waits to start. A person may not edit meanwhile: the agent
     * has the file, and a run that asks for an answer is not working.
     */
    public function isLocked(Automation $automation, string $repository): bool
    {
        return $automation->runs()
            ->whereIn('state', [AutomationRunState::Waiting, AutomationRunState::Running])
            ->whereNotNull('thread_id')
            ->whereNull('asked_at')
            ->with('thread')
            ->get()
            ->contains(fn (AutomationRun $run): bool => $this->repositoryOf($run->setRelation('automation', $automation)) === $repository
                && $run->thread !== null && ThreadTurns::activeTurn($run->thread) !== null);
    }

    /**
     * Puts the current memory into the sandbox before a turn of the run, and remembers which version the run saw. A
     * thread that is not the root of its run gets nothing: research children read the file of the root, and only the
     * root saves it.
     */
    public function seed(Thread $thread, AutomationRun $run): void
    {
        if (! $thread->isRoot()) {
            return;
        }

        $repository = $this->repositoryOf($run);

        if ($this->isFrozen($run->automation, $repository)) {
            return;
        }

        $current = $this->current($run->automation, $repository);
        $this->file->seed($thread, $repository, $current->content ?? '');

        if ($run->memory_version_seen_id === null && $current !== null) {
            $run->forceFill(['memory_version_seen_id' => $current->id])->save();
        }
    }

    /**
     * Reads the file back as the agent left it and saves it when it changed. It never throws: a sandbox that cannot be read
     * keeps the last version, and the run settles all the same.
     */
    public function readBack(Thread $thread, AutomationRun $run): void
    {
        try {
            // A team automation runs in a private thread only when its check reads sensitive data, and its memory is
            // read by the whole team, so what that thread learned stays in the thread.
            if (! $thread->isRoot() || ($thread->isPrivate() && ! $run->automation->is_private)) {
                return;
            }

            $repository = $this->repositoryOf($run);

            if ($this->isFrozen($run->automation, $repository)) {
                return;
            }

            $content = $this->file->read($thread, $repository, self::READ_TIMEOUT_SECONDS);

            if ($content === null) {
                return;
            }

            if ($this->file->isTooLong($content)) {
                $this->rememberNotSaved($run, $thread, mb_strlen($content));

                return;
            }

            $content = $this->withLinesSavedDuringTheRun($run, $repository, $content);
            $version = $this->save($run->automation, $repository, $content, run: $run);

            if ($version !== null) {
                $run->forceFill(['memory_version_saved_id' => $version->id, 'memory_note' => null])->save();
            }
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('Automation memory could not be read back', ['run' => $run->id, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * The agent edited the version it was given. A version saved meanwhile (a draft decided, a suggestion dismissed, a
     * person's edit) keeps what it added: those lines follow the agent's file, unless the agent wrote them too.
     */
    private function withLinesSavedDuringTheRun(AutomationRun $run, string $repository, string $content): string
    {
        $current = $this->current($run->automation, $repository);
        // A later turn of the run edited what its own earlier turn saved, so that save is the base, not the version it first read.
        $baseId = $run->memory_version_saved_id ?? $run->memory_version_seen_id;

        if ($current === null || $current->id === $baseId) {
            return $content;
        }

        $seen = $baseId === null ? '' : (string) AutomationMemoryVersion::query()->whereKey($baseId)->value('content');
        $seenLines = array_map('trim', explode("\n", $seen));
        $agentLines = array_map('trim', explode("\n", $content));
        $added = array_values(array_filter(
            explode("\n", $current->content),
            fn (string $line): bool => trim($line) !== '' && ! in_array(trim($line), $seenLines, true) && ! in_array(trim($line), $agentLines, true),
        ));

        return $added === [] ? $content : rtrim($content) . "\n" . implode("\n", $added) . "\n";
    }

    private function rememberNotSaved(AutomationRun $run, Thread $thread, int $characters): void
    {
        $limit = number_format(AutomationMemoryFile::MAX_CHARACTERS);
        $note = "Memory not saved: {$characters} characters, limit {$limit}.";
        $run->forceFill(['memory_note' => $note])->save();
        $this->notice->tellCreator($run->automation, $note, $thread);
    }

    /**
     * The public mark of a note Yak appends for a person (a draft decided, a suggestion dismissed): public in a public
     * repository, unless the memory before it was frozen, since a note is not a review of it.
     */
    public function isPublicNote(string $repository, ?AutomationMemoryVersion $last): bool
    {
        return $this->isPublic($repository) && ($last === null || $last->is_public);
    }

    private function isPublic(string $repository): bool
    {
        return Repository::query()->where('slug', $repository)->first()?->github_visibility === GitHubVisibility::Public;
    }
}
