<?php

namespace App\Http\Resources\AutomationBoard;

use App\Enums\AutomationSuggestionState;
use App\Http\Resources\ActionRunData;
use App\Models\ActionRun;
use App\Models\Automation;
use App\Models\AutomationEffect;
use App\Models\AutomationSuggestion;
use App\Models\AutomationVersion;
use App\Models\User;

/**
 * What the automation did outside itself, what it asks to change, and the versions of its card.
 *
 * @phpstan-type EffectShape array{id: int, kind: string, label: string, subject: string, subjectType: string, summary: string|null, at: string, runId: int|null, canUndo: bool, undoneAt: string|null, undoRun: array<string, mixed>|null}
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
    public static function effects(Automation $automation, bool $canChange): array
    {
        $effects = $automation->effects()->latest('id')->limit(self::EFFECTS_SHOWN)->get();
        $runs = ActionRun::query()->where('subject_type', (new AutomationEffect)->getMorphClass())->whereIn('subject_id', $effects->pluck('id'))->where('kind', 'like', '%undo%')->orderBy('id')->get()->keyBy('subject_id');

        return array_values($effects->map(fn (AutomationEffect $effect): array => [
            'id' => $effect->id,
            'kind' => $effect->kind->value,
            'label' => $effect->kind->label(),
            'subject' => $effect->subject_ref,
            'subjectType' => $effect->subject_type,
            'summary' => is_string($effect->detail['summary'] ?? null) ? $effect->detail['summary'] : null,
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
    public static function suggestions(Automation $automation): array
    {
        return array_values($automation->suggestions()->where('state', AutomationSuggestionState::Open)->orderBy('id')->limit(20)->get()->map(fn (AutomationSuggestion $suggestion): array => [
            'id' => $suggestion->public_id,
            'setting' => $suggestion->setting,
            'from' => $suggestion->from,
            'to' => $suggestion->to,
            'why' => $suggestion->why,
            'evidence' => $suggestion->evidence,
            'runId' => $suggestion->automation_run_id,
            'at' => $suggestion->created_at?->toIso8601String() ?? '',
        ])->all());
    }

    /**
     * @return list<VersionShape>
     */
    public static function versions(Automation $automation): array
    {
        $versions = $automation->versions()->latest('number')->limit(self::VERSIONS_SHOWN)->get();
        $people = User::query()->whereIn('id', $versions->pluck('created_by_user_id')->filter())->pluck('name', 'id');

        return array_values($versions->map(fn (AutomationVersion $version): array => [
            'id' => $version->id,
            'number' => $version->number,
            'at' => $version->created_at?->toIso8601String() ?? '',
            'by' => $people->get($version->created_by_user_id),
            'note' => $version->note,
            'parentNumber' => $version->parent_number,
            'sourceRunId' => $version->source_run_id,
            'isCurrent' => $version->id === $automation->current_version_id,
            'card' => $version->card,
        ])->all());
    }
}
