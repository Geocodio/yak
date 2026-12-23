<?php

namespace App\Http\Resources;

use App\Http\Resources\AutomationBoard\BoardCardData;
use App\Http\Resources\AutomationBoard\BoardLedgerData;
use App\Http\Resources\AutomationBoard\BoardMemoryData;
use App\Http\Resources\AutomationBoard\BoardRunsData;
use App\Models\Automation;
use App\Models\Repository;
use App\Models\User;

/**
 * The props of the automation page that are cheap to read. Counts, the chart and the cost come after them, as deferred props
 * ({@see Http\Resources\AutomationBoard\BoardValueData}). The array shape is the source of truth for `resources/js/types/automationBoard.ts`.
 *
 * @phpstan-import-type CardShape from BoardCardData
 * @phpstan-import-type GuardrailsShape from BoardCardData
 * @phpstan-import-type MemoryShape from BoardMemoryData
 * @phpstan-import-type RunShape from BoardRunsData
 * @phpstan-import-type MemoryEdit from BoardRunsData
 * @phpstan-import-type EffectShape from BoardLedgerData
 * @phpstan-import-type SuggestionShape from BoardLedgerData
 * @phpstan-import-type VersionShape from BoardLedgerData
 *
 * @phpstan-type PageShape array{
 *     automation: CardShape,
 *     guardrails: GuardrailsShape,
 *     memory: MemoryShape,
 *     memoryEdits: list<MemoryEdit>,
 *     runs: list<RunShape>,
 *     drafts: list<array{id: string, kind: string, title: string, why: string|null, key: string|null, expiresAt: string, runId: int|null}>,
 *     suggestions: list<SuggestionShape>,
 *     effects: list<EffectShape>,
 *     versions: list<VersionShape>,
 *     options: array{repositories: list<string>, people: list<array{id: int, name: string}>}
 * }
 */
final class AutomationPageData
{
    /**
     * @return PageShape
     */
    public static function for(Automation $automation, User $viewer): array
    {
        $card = BoardCardData::for($automation, $viewer);

        return [
            'automation' => $card,
            'guardrails' => BoardCardData::guardrails($automation, $viewer),
            'memory' => BoardMemoryData::for($automation, $viewer),
            'memoryEdits' => BoardRunsData::memoryEdits($automation, $viewer),
            'runs' => BoardRunsData::runs($automation, $viewer),
            'drafts' => BoardRunsData::waitingDrafts($automation, $viewer),
            'suggestions' => BoardLedgerData::suggestions($automation, $viewer),
            'effects' => BoardLedgerData::effects($automation, $card['canEdit'], $viewer),
            'versions' => BoardLedgerData::versions($automation, $viewer),
            'options' => $card['canEdit'] ? [
                'repositories' => array_values(Repository::query()->where('is_active', true)->where('is_workspace', false)->orderBy('slug')->limit(300)->pluck('slug')->map(strval(...))->all()),
                'people' => array_values(User::query()->orderBy('name')->limit(300)->get(['id', 'name'])->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])->all()),
            ] : ['repositories' => [], 'people' => []],
        ];
    }
}
