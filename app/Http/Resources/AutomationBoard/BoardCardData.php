<?php

namespace App\Http\Resources\AutomationBoard;

use App\Enums\BuiltInAutomation;
use App\Models\Automation;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\Guardrails;

/**
 * The card of an automation as the board draws and edits it, with its guardrails resolved against the team defaults and ceilings.
 *
 * @phpstan-type CardShape array{
 *     id: string, revision: string, name: string, prompt: string,
 *     builtIn: array{key: string, label: string, description: string, when: string}|null,
 *     isActive: bool, isDraft: bool, isPrivate: bool, isMine: bool, canEdit: bool, pausedReason: string|null,
 *     createdBy: string|null, nextRunAt: string|null,
 *     trigger: string, schedule: array<string, mixed>|null, timezone: string|null,
 *     check: array{connectionName: string|null, tool: string, everyMinutes: int, rule: array<string, mixed>}|null,
 *     eventTrigger: array{kinds: list<string>, batch: string, filters: array<string, mixed>}|null,
 *     repositoryMode: string, repositories: list<string>, repositoryNotes: array<string, string>,
 *     startMode: string, outcomes: array<string, string>, steps: list<array{step: string, settings: array<string, mixed>}>,
 *     tell: list<array{id: int, name: string}>, allowedWrites: list<string>, dailyLimit: int, model: string|null, effort: string|null,
 *     version: array{number: int, count: int}|null,
 *     setupProblem: array{title: string, text: string}|null
 * }
 * @phpstan-type GuardrailsShape array{values: array<string, int|string>, defaults: array<string, int|string>, ceilings: array<string, int>, overrides: array<string, int|string>, repositoryLimits: array<string, array{runs_per_day?: int, open_at_once?: int}>, customized: list<string>, prBudgets: array<string, int>}
 */
final class BoardCardData
{
    /**
     * @return CardShape
     */
    public static function for(Automation $automation, User $viewer): array
    {
        $access = app(AutomationAccess::class);
        $builtIn = $automation->built_in === null ? null : BuiltInAutomation::tryFrom($automation->built_in);
        $check = $automation->check;
        $tell = User::query()->whereIn('id', $automation->tell_user_ids)->orderBy('name')->get(['id', 'name']);
        $current = $automation->currentVersion;
        $problem = is_array($automation->proposal['problem'] ?? null) ? $automation->proposal['problem'] : null;

        return [
            'id' => $automation->public_id,
            'revision' => $automation->revision(),
            'name' => $automation->name,
            'prompt' => $automation->prompt,
            'builtIn' => $builtIn === null ? null : ['key' => $builtIn->value, 'label' => $builtIn->label(), 'description' => $builtIn->description(), 'when' => $builtIn->triggerText()],
            'isActive' => $automation->is_active,
            'isDraft' => $automation->is_draft,
            'isPrivate' => $automation->is_private,
            'isMine' => $automation->created_by_user_id === $viewer->id,
            'canEdit' => $access->canChange($automation, $viewer),
            'pausedReason' => $automation->is_active ? null : $automation->paused_reason,
            'createdBy' => $automation->createdBy?->name,
            'nextRunAt' => $automation->next_run_at?->toIso8601String(),
            'trigger' => $automation->trigger->value,
            'schedule' => $automation->schedule,
            'timezone' => $automation->timezone,
            'check' => $check === null ? null : [
                'connectionName' => Connection::query()->whereKey($check['connectionId'] ?? 0)->value('name'),
                'tool' => (string) ($check['tool'] ?? ''),
                'everyMinutes' => (int) ($check['everyMinutes'] ?? 60),
                'rule' => is_array($check['rule'] ?? null) ? $check['rule'] : [],
            ],
            'eventTrigger' => self::eventTrigger($automation),
            'repositoryMode' => $automation->repository_mode->value,
            'repositories' => self::repositories($automation, $viewer),
            'repositoryNotes' => array_map(strval(...), array_intersect_key($automation->repository_notes ?? [], array_flip($access->openAmong(array_map(strval(...), array_keys($automation->repository_notes ?? [])), $viewer)))),
            'startMode' => $automation->start_mode->value,
            'outcomes' => array_map(strval(...), $automation->outcomes ?? []),
            'steps' => array_map(fn (array $step): array => ['step' => (string) $step['step'], 'settings' => $step['settings'] ?? []], $automation->steps ?? []),
            'tell' => array_values($tell->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])->all()),
            'allowedWrites' => $automation->allowed_writes,
            'dailyLimit' => $automation->daily_limit,
            'model' => $automation->model,
            'effort' => $automation->effort,
            'version' => $current === null ? null : ['number' => $current->number, 'count' => $automation->versions()->count()],
            'setupProblem' => $problem === null ? null : ['title' => (string) ($problem['title'] ?? 'Setup could not finish'), 'text' => (string) ($problem['text'] ?? '')],
        ];
    }

    /**
     * The slugs the automation works in that the viewer can open. One without a list works in the repository it was made for, or in the workspace.
     *
     * @return list<string>
     */
    public static function repositories(Automation $automation, User $viewer): array
    {
        $listed = array_values(array_filter($automation->repositories ?? [], is_string(...)));

        return app(AutomationAccess::class)->openAmong($listed !== [] ? $listed : [$automation->repository ?? Repository::WORKSPACE_SLUG], $viewer);
    }

    /**
     * @return GuardrailsShape
     */
    public static function guardrails(Automation $automation, User $viewer): array
    {
        $access = app(AutomationAccess::class);
        $guardrails = app(Guardrails::class);
        $clamped = $guardrails->clamp($automation->guardrails ?? []);
        /** @var array<string, array{runs_per_day?: int, open_at_once?: int}> $repositoryLimits */
        $repositoryLimits = array_intersect_key($clamped[Guardrails::REPOSITORIES] ?? [], array_flip($access->openAmong(array_map(strval(...), array_keys($clamped[Guardrails::REPOSITORIES] ?? [])), $viewer)));
        /** @var array<string, int|string> $overrides */
        $overrides = array_diff_key($clamped, [Guardrails::REPOSITORIES => 1]);
        $defaults = $guardrails->defaults();
        $customized = array_keys(array_filter($overrides, fn (int|string $value, string $key): bool => $defaults[$key] !== $value, ARRAY_FILTER_USE_BOTH));

        return [
            'values' => $guardrails->for($automation),
            'defaults' => $defaults,
            'ceilings' => $guardrails->ceilings(),
            'overrides' => $overrides,
            'repositoryLimits' => $repositoryLimits,
            'customized' => $customized,
            'prBudgets' => Repository::query()->whereIn('slug', self::repositories($automation, $viewer))->pluck('automation_pr_budget', 'slug')->map(fn (mixed $budget): int => (int) $budget)->all(),
        ];
    }

    /**
     * @return array{kinds: list<string>, batch: string, filters: array<string, mixed>}|null
     */
    private static function eventTrigger(Automation $automation): ?array
    {
        $trigger = $automation->event_trigger;

        if ($trigger === null) {
            return null;
        }

        return [
            'kinds' => array_values(array_filter($trigger['kinds'] ?? [], is_string(...))),
            'batch' => (string) ($trigger['batch'] ?? 'day'),
            'filters' => $trigger['filters'] ?? [],
        ];
    }
}
