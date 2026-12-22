<?php

namespace App\Http\Resources\AutomationBoard;

use App\Enums\AutomationDraftState;
use App\Enums\AutomationRunState;
use App\Enums\ThreadKind;
use App\Enums\ThreadStatus;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationMemoryVersion;
use App\Models\AutomationRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Collection;

/**
 * The runs of an automation, newest first, with the threads they started, the drafts they made and what they did to memory.
 *
 * @phpstan-type StartedThread array{id: string|null, title: string|null, key: string|null, kind: string, isOpen: bool, pullRequest: array{number: int, url: string|null, state: string}|null}
 * @phpstan-type RunDraft array{id: string, kind: string, title: string, state: string, skipReason: string|null}
 * @phpstan-type RunShape array{
 *     id: int, state: string, isAsking: bool, at: string, repository: string|null, headline: string|null, versionNumber: int|null,
 *     threadId: string|null, threads: list<StartedThread>, drafts: list<RunDraft>,
 *     memory: array{seenId: int|null, seenNumber: int|null, savedNumber: int|null, before: string, after: string, note: string|null}|null,
 *     script: array{exitCode: int, output: string|null}|null
 * }
 * @phpstan-type MemoryEdit array{number: int, repository: string, by: string|null, at: string, before: string, beforeId: int|null, after: string}
 */
final class BoardRunsData
{
    public const RUNS_SHOWN = 30;

    /** What a viewer reads in place of a draft made in a private thread they cannot open. */
    public const HIDDEN_DRAFT = 'A draft from a private thread';

    /** Only the newest runs carry their memory text, so the page stays light. */
    public const MEMORY_DIFFS = 10;

    /** Only the newest runs carry what their script printed, up to 16 KB each. */
    public const SCRIPT_OUTPUTS = 10;

    /**
     * @return list<RunShape>
     */
    public static function runs(Automation $automation, User $viewer): array
    {
        $access = app(AutomationAccess::class);
        $runs = $access->openRuns($automation, $viewer)->with(['thread', 'version'])->latest('id')->limit(self::RUNS_SHOWN)->get();
        $ids = $runs->pluck('id')->all();
        $threads = Thread::query()->withoutGlobalScopes()->whereIn('started_by_run_id', $ids)->with('repositories')->orderBy('id')->get()->groupBy('started_by_run_id');
        $drafts = AutomationDraft::query()->with('run')->whereIn('automation_run_id', $ids)->orderBy('id')->get()->groupBy('automation_run_id');
        $changed = $runs->filter(fn (AutomationRun $run): bool => $run->memory_version_saved_id !== null && $run->memory_version_saved_id !== $run->memory_version_seen_id)->take(self::MEMORY_DIFFS);
        $versions = AutomationMemoryVersion::query()->whereIn('id', $changed->flatMap(fn (AutomationRun $run): array => array_filter([$run->memory_version_seen_id, $run->memory_version_saved_id]))->all())->get()->keyBy('id');
        $threadAccess = app(ThreadAccess::class);
        app(RepositoryPeople::class)->readFamilies([...$runs->pluck('thread'), ...$threads->flatten()]);
        $withOutput = $runs->whereNotNull('script_exit_code')->take(self::SCRIPT_OUTPUTS)->pluck('id')->all();

        return array_values($runs->map(fn (AutomationRun $run): array => [
            'id' => $run->id,
            'state' => $run->state->value,
            'isAsking' => $run->asked_at !== null && in_array($run->state, [AutomationRunState::Running, AutomationRunState::Waiting], true),
            'at' => ($run->started_at ?? $run->created_at)?->toIso8601String() ?? '',
            'repository' => $run->repository,
            'headline' => self::headline($run, $viewer, $threadAccess),
            'versionNumber' => $run->version?->number,
            'threadId' => $run->thread !== null && $threadAccess->canSee($viewer, $run->thread) ? $run->thread->public_id : null,
            'threads' => self::started($threads->get($run->id, collect()), $viewer, $threadAccess),
            'drafts' => array_values(($drafts->get($run->id) ?? collect())->filter(fn (AutomationDraft $draft): bool => app(AutomationAccess::class)->mayOpenDraft($viewer, $draft))->map(fn (AutomationDraft $draft): array => ['id' => $draft->public_id, 'kind' => $draft->kind, 'title' => self::mayRead($run, $viewer) ? $draft->title : self::HIDDEN_DRAFT, 'state' => $draft->state->value, 'skipReason' => self::mayRead($run, $viewer) ? $draft->skip_reason : null])->all()),
            'memory' => $changed->contains('id', $run->id) ? [
                'seenId' => $run->memory_version_seen_id,
                'seenNumber' => $versions->get($run->memory_version_seen_id)?->number,
                'savedNumber' => $versions->get($run->memory_version_saved_id)?->number,
                'before' => $versions->get($run->memory_version_seen_id)->content ?? '',
                'after' => $versions->get($run->memory_version_saved_id)->content ?? '',
                'note' => $run->memory_note,
            ] : ($run->memory_note === null ? null : ['seenId' => null, 'seenNumber' => null, 'savedNumber' => null, 'before' => '', 'after' => '', 'note' => $run->memory_note]),
            'script' => $run->script_exit_code === null ? null : [
                'exitCode' => $run->script_exit_code,
                'output' => in_array($run->id, $withOutput, true) && self::mayRead($run, $viewer) ? (string) $run->script_output : null,
            ],
        ])->all());
    }

    /**
     * Waiting drafts of the automation, oldest first.
     *
     * @return list<array{id: string, kind: string, title: string, why: string|null, key: string|null, expiresAt: string, runId: int|null}>
     */
    public static function waitingDrafts(Automation $automation, User $viewer): array
    {
        $access = app(AutomationAccess::class);

        return array_values($automation->drafts()->where('state', AutomationDraftState::Waiting)->with('run.thread')->orderBy('id')->get()->filter(fn (AutomationDraft $draft): bool => $access->mayOpenDraft($viewer, $draft))->take(20)->map(fn (AutomationDraft $draft): array => [
            'id' => $draft->public_id,
            'kind' => $draft->kind,
            'title' => self::mayRead($draft->run, $viewer) ? $draft->title : self::HIDDEN_DRAFT,
            'why' => self::mayRead($draft->run, $viewer) && is_string($draft->payload['what'] ?? null) ? $draft->payload['what'] : null,
            'key' => self::mayRead($draft->run, $viewer) ? $draft->key : null,
            'expiresAt' => $draft->expires_at->toIso8601String(),
            'runId' => $draft->automation_run_id,
        ])->all());
    }

    /**
     * Saves of the memory that people made, newest first, with the text before and after.
     *
     * @return list<MemoryEdit>
     */
    public static function memoryEdits(Automation $automation, User $viewer): array
    {
        $edits = app(AutomationAccess::class)->onlyOpen($automation->memoryVersions()->getQuery(), 'repository', $viewer)->whereNull('automation_run_id')->whereNotNull('created_by_user_id')->with('createdBy')->latest('id')->limit(self::MEMORY_DIFFS)->get();

        return array_values($edits->map(function (AutomationMemoryVersion $edit) use ($automation): array {
            $before = $automation->memoryVersions()->where('repository', $edit->repository)->where('number', $edit->number - 1)->first();

            return [
                'number' => $edit->number,
                'repository' => $edit->repository,
                'by' => $edit->createdBy?->name,
                'at' => $edit->created_at?->toIso8601String() ?? '',
                'before' => (string) $before?->content,
                'beforeId' => $before?->id,
                'after' => $edit->content,
            ];
        })->all());
    }

    /**
     * Whether the viewer may read what the run wrote: its drafts and suggestions. A team automation runs in a private
     * thread only when its check reads sensitive data, and what that run wrote stays with the people who may open it.
     */
    public static function mayRead(?AutomationRun $run, User $viewer): bool
    {
        $thread = $run?->thread;

        return $thread === null || ! $thread->isPrivate() || app(ThreadAccess::class)->canSee($viewer, $thread);
    }

    /**
     * A run settles with a headline. A person who may not open its thread still reads why a run did not happen, a sentence of Yak itself.
     */
    private static function headline(AutomationRun $run, User $viewer, ThreadAccess $access): ?string
    {
        $isOpen = $run->thread !== null && $access->canSee($viewer, $run->thread);

        return $isOpen || in_array($run->state, [AutomationRunState::Skipped, AutomationRunState::Failed], true) ? $run->headline : null;
    }

    /**
     * @param  Collection<int, Thread>  $threads
     * @return list<StartedThread>
     */
    private static function started(Collection $threads, User $viewer, ThreadAccess $access): array
    {
        return array_values($threads->map(function (Thread $thread) use ($viewer, $access): array {
            $mayOpen = $access->canSee($viewer, $thread);
            $row = $thread->repositories->first(fn (ThreadRepository $repository): bool => $repository->pull_request_number !== null);
            $state = $row?->pull_request_state;

            return [
                'id' => $mayOpen ? $thread->public_id : null,
                'title' => $mayOpen ? $thread->title : null,
                'key' => $mayOpen ? $thread->automation_key : null,
                'kind' => $thread->kind === ThreadKind::Research ? 'research' : 'fix',
                'isOpen' => $thread->status === ThreadStatus::Open,
                'pullRequest' => $row === null || ! $mayOpen ? null : ['number' => (int) $row->pull_request_number, 'url' => $row->pull_request_url, 'state' => $state === 'merged' || $state === 'closed' ? $state : 'open'],
            ];
        })->all());
    }
}
