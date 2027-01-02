<?php

namespace App\Http\Resources;

use App\Enums\AutomationDraftState;
use App\Enums\AutomationRunState;
use App\Enums\AutomationSuggestionState;
use App\Http\Resources\AutomationBoard\BoardRunsData;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Collection;

/**
 * What waits for the viewer across their automations: questions, work drafted for them, suggestions and pauses.
 * The array shape is the source of truth for `NeedsYouItem` in `resources/js/types/automations.ts`.
 *
 * @phpstan-type NeedsYouItem array{id: string, kind: 'question'|'drafts'|'suggestions'|'paused', automationId: string, automationName: string, text: string, count: int, at: string, threadId: string|null}
 */
final class AutomationNeedsYouData
{
    public const int SHOWN = 12;

    /**
     * Newest first inside each kind; questions come before drafts, drafts before suggestions, suggestions before pauses.
     *
     * @param  Collection<int, Automation>  $automations  what the viewer sees in the list
     * @return list<NeedsYouItem>
     */
    public static function for(Collection $automations, User $viewer): array
    {
        $access = app(AutomationAccess::class);
        $readable = $automations->filter(fn (Automation $automation): bool => ! $automation->is_draft && $access->mayReadDetails($automation, $viewer))->keyBy('id');

        if ($readable->isEmpty()) {
            return [];
        }

        $ids = $readable->keys()->all();
        $items = [];

        $openRuns = $access->onlyOpen(AutomationRun::query(), 'automation_runs.repository', $viewer)->select('id');
        $ofOpenRuns = fn ($rows) => $rows->where(fn ($open) => $open->whereNull('automation_run_id')->orWhereIn('automation_run_id', $openRuns));

        $questions = $access->onlyOpen(AutomationRun::query(), 'automation_runs.repository', $viewer)->whereIn('automation_id', $ids)->where('state', AutomationRunState::Running)->whereNotNull('asked_at')->with('thread')->orderByDesc('asked_at')->get()->unique('automation_id');

        foreach ($questions as $run) {
            $mayOpen = $run->thread !== null && app(ThreadAccess::class)->canSee($viewer, $run->thread);
            $items[] = self::item('question', $readable->firstOrFail('id', $run->automation_id), $run->headline ?? 'It waits for your answer.', 1, $run->asked_at?->toIso8601String() ?? '', $mayOpen ? $run->thread->public_id : null);
        }

        $drafts = AutomationDraft::query()->whereIn('automation_id', $ids)->where('state', AutomationDraftState::Waiting)->with('run.thread')->orderByDesc('id')->get()->filter(fn (AutomationDraft $draft): bool => $access->mayOpenDraft($viewer, $draft))->groupBy('automation_id');

        foreach ($drafts as $automationId => $group) {
            $titles = $group->take(2)->map(fn (AutomationDraft $draft): string => BoardRunsData::mayRead($draft->run, $viewer) ? $draft->title : BoardRunsData::HIDDEN_DRAFT)->implode(', ');
            $items[] = self::item('drafts', $readable->firstOrFail('id', $automationId), $group->count() === 1 ? "drafted a thread for you to start: {$titles}" : "drafted {$group->count()} threads for you to start: {$titles}" . ($group->count() > 2 ? ' and more' : ''), $group->count(), $group->firstOrFail()->created_at?->toIso8601String() ?? '');
        }

        $suggestions = $ofOpenRuns(AutomationSuggestion::query())->with('run.thread')->whereIn('automation_id', $ids)->where('state', AutomationSuggestionState::Open)->orderByDesc('id')->get()->groupBy('automation_id');

        foreach ($suggestions as $automationId => $group) {
            $first = $group->firstOrFail();
            $why = BoardRunsData::mayRead($first->run, $viewer) ? "suggests a change: {$first->why}" : 'suggests a change, from a private thread you cannot open';
            $items[] = self::item('suggestions', $readable->firstOrFail('id', $automationId), $group->count() === 1 ? $why : "suggests {$group->count()} changes to how it works", $group->count(), $group->firstOrFail()->created_at?->toIso8601String() ?? '');
        }

        foreach ($readable->filter(fn (Automation $automation): bool => ! $automation->is_active && $automation->paused_reason !== null && ! $automation->hasFinishedItself()) as $automation) {
            $items[] = self::item('paused', $automation, $automation->paused_reason ?? '', 1, $automation->updated_at?->toIso8601String() ?? '');
        }

        return array_slice($items, 0, self::SHOWN);
    }

    /**
     * @param  'question'|'drafts'|'suggestions'|'paused'  $kind
     * @return NeedsYouItem
     */
    private static function item(string $kind, Automation $automation, string $text, int $count, string $at, ?string $threadId = null): array
    {
        return ['id' => "{$kind}-{$automation->public_id}", 'kind' => $kind, 'automationId' => $automation->public_id, 'automationName' => $automation->name, 'text' => $text, 'count' => $count, 'at' => $at, 'threadId' => $threadId];
    }
}
