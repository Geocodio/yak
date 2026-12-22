<?php

namespace App\Http\Resources\AutomationBoard;

use App\Enums\AutomationSuggestionState;
use App\Http\Resources\ActionRunData;
use App\Models\ActionRun;
use App\Models\Automation;
use App\Models\AutomationEffect;
use App\Models\AutomationSuggestion;
use App\Models\AutomationVersion;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadAccess;

/**
 * What the automation did outside itself, what it asks to change, and the versions of its card.
 *
 * @phpstan-type EffectShape array{id: int, kind: string, label: string, subject: string|null, subjectType: string, summary: string|null, at: string, runId: int|null, canUndo: bool, undoneAt: string|null, undoRun: array<string, mixed>|null}
 * @phpstan-type SuggestionShape array{id: string, setting: string, from: mixed, to: mixed, why: string, evidence: string|null, runId: int|null, at: string}
 * @phpstan-type VersionShape array{id: int, number: int, at: string, by: string|null, note: string|null, parentNumber: int|null, sourceRunId: int|null, isCurrent: bool, card: array<string, mixed>}
 */
final class BoardLedgerData
{
    public const EFFECTS_SHOWN = 25;

    public const VERSIONS_SHOWN = 30;

    /**
     * @return list<EffectShape>
     */
    public static function effects(Automation $automation, bool $canChange, User $viewer): array
    {
        $access = app(AutomationAccess::class);
        $effects = $automation->effects()->where(fn ($open) => $open->whereNull('automation_run_id')->orWhereIn('automation_run_id', $access->openRuns($automation, $viewer)->select('id')))->with('run')->latest('id')->limit(self::EFFECTS_SHOWN)->get();
        $threadAccess = app(ThreadAccess::class);
        $threads = Thread::query()->withoutGlobalScopes()->whereIn('public_id', $effects->where('subject_type', 'thread')->pluck('subject_ref'))->get()->keyBy('public_id');
        app(RepositoryPeople::class)->readFamilies($threads);
        $effects = $effects->filter(fn (AutomationEffect $effect): bool => $access->mayOpenEffect($viewer, $effect, $threads->get($effect->subject_ref)))->values();
        // The subject of an effect on a thread only shows to a person who may open that thread.
        $hidden = $threads->reject(fn (Thread $thread): bool => $threadAccess->canSee($viewer, $thread))->keys()->all();
        $runs = ActionRun::query()->where('subject_type', (new AutomationEffect)->getMorphClass())->whereIn('subject_id', $effects->pluck('id'))->where('kind', 'like', '%undo%')->orderBy('id')->get()->keyBy('subject_id');

        return array_values($effects->map(fn (AutomationEffect $effect): array => [
            'id' => $effect->id,
            'kind' => $effect->kind->value,
            'label' => $effect->kind->label(),
            'subject' => in_array($effect->subject_ref, $hidden, true) ? null : $effect->subject_ref,
            'subjectType' => $effect->subject_type,
            'summary' => ! in_array($effect->subject_ref, $hidden, true) && is_string($effect->detail['summary'] ?? null) ? $effect->detail['summary'] : null,
            'at' => $effect->created_at?->toIso8601String() ?? '',
            'runId' => $effect->automation_run_id,
            'canUndo' => $canChange && $effect->can_undo && $effect->undone_at === null,
            'undoneAt' => $effect->undone_at?->toIso8601String(),
            'undoRun' => ($run = $runs->get($effect->id)) === null ? null : ActionRunData::for($run),
        ])->all());
    }

    /**
     * @return list<SuggestionShape>
     */
    public static function suggestions(Automation $automation, User $viewer): array
    {
        $access = app(AutomationAccess::class);
        $openRuns = $access->openRuns($automation, $viewer)->select('id');
        // A suggested list of repositories leaves out the closed ones, as the card does.
        $open = fn (AutomationSuggestion $suggestion, mixed $value): mixed => $suggestion->setting === 'repositories' && is_array($value)
            ? $access->openAmong(array_values(array_filter($value, is_string(...))), $viewer)
            : $value;

        return array_values($automation->suggestions()->where('state', AutomationSuggestionState::Open)->where(fn ($open) => $open->whereNull('automation_run_id')->orWhereIn('automation_run_id', $openRuns))->with('run.thread')->orderBy('id')->limit(20)->get()->map(fn (AutomationSuggestion $suggestion): array => [
            'id' => $suggestion->public_id,
            'setting' => $suggestion->setting,
            'from' => $open($suggestion, $suggestion->from),
            'to' => $open($suggestion, $suggestion->to),
            'why' => BoardRunsData::mayRead($suggestion->run, $viewer) ? $suggestion->why : 'It came from a private thread you cannot open.',
            'evidence' => BoardRunsData::mayRead($suggestion->run, $viewer) ? $suggestion->evidence : null,
            'runId' => $suggestion->automation_run_id,
            'at' => $suggestion->created_at?->toIso8601String() ?? '',
        ])->all());
    }

    /**
     * @return list<VersionShape>
     */
    public static function versions(Automation $automation, User $viewer): array
    {
        $access = app(AutomationAccess::class);

        $versions = $automation->versions()->with('sourceRun.thread')->latest('number')->limit(self::VERSIONS_SHOWN)->get();
        $people = User::query()->whereIn('id', $versions->pluck('created_by_user_id')->filter())->pluck('name', 'id');

        return array_values($versions->map(fn (AutomationVersion $version): array => [
            'id' => $version->id,
            'number' => $version->number,
            'at' => $version->created_at?->toIso8601String() ?? '',
            'by' => $people->get($version->created_by_user_id),
            'note' => $access->openNote($version, $viewer),
            'parentNumber' => $version->parent_number,
            'sourceRunId' => $version->source_run_id,
            'isCurrent' => $version->id === $automation->current_version_id,
            'card' => $access->openCard($version->card, $viewer),
        ])->all());
    }
}
