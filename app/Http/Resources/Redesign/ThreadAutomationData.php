<?php

namespace App\Http\Resources\Redesign;

use App\Enums\RepositoryMode;
use App\Http\Resources\AutomationRowData;
use App\Models\Automation;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\ConnectionToolKind;
use App\Services\Automations\Guardrails;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Connections\ConnectionAccess;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * The automation that this thread proposed. The array shape is the source of truth for `AutomationCard` in `resources/js/types/redesign.ts`.
 *
 * @phpstan-type AutomationCard array{id: string, revision: string, name: string, trigger: string, triggerText: string|null, schedule: array<string, mixed>|null, timezone: string|null, what: string, isDraft: bool, isPrivate: bool, hasTeamAccount: bool, tellsOthers: list<string>, isActive: bool, canTurnOn: bool, writeTools: list<array{name: string, label: string, connection: string, isAllowed: bool}>, url: string, proposal: array<string, mixed>|null, currentRules: array<string, mixed>|null, repositories: list<string>}|array{id: string, name: string, isActive: true, url: string}
 */
final class ThreadAutomationData
{
    /**
     * Null while the thread proposed no automation. A viewer who may not read its details learns only that it is on.
     *
     * @return AutomationCard|null
     */
    public static function for(Thread $thread, User $viewer): ?array
    {
        $automation = Automation::query()->where('thread_id', $thread->id)->latest('id')->first();

        if ($automation === null) {
            return null;
        }

        $access = app(AutomationAccess::class);
        $canChange = $access->canChange($automation, $viewer);

        // The card shows what the Automations page would show this person; a draft of this thread is theirs to see.
        if (! $canChange && ! $access->visibleTo(Automation::query()->whereKey($automation->id), $viewer)->exists()) {
            return null;
        }

        if (! $access->mayReadDetails($automation, $viewer)) {
            return $automation->is_active ? ['id' => $automation->public_id, 'name' => $automation->name, 'isActive' => true, 'url' => route('automations.index')] : null;
        }

        $canTurnOn = $canChange && ! $automation->is_active && ($automation->is_draft || $automation->paused_reason !== null);

        return [
            'id' => $automation->public_id,
            'revision' => $automation->revision(),
            'name' => $automation->name,
            'trigger' => $automation->trigger->value,
            'triggerText' => AutomationRowData::triggerText($automation),
            'schedule' => $automation->schedule,
            'timezone' => $automation->timezone,
            'what' => $automation->prompt,
            'isDraft' => $automation->is_draft,
            'isPrivate' => $automation->is_private,
            'hasTeamAccount' => app(ClaudeAccountResolver::class)->sharedAccountFor($automation->repository ?? Repository::WORKSPACE_SLUG) !== null,
            'tellsOthers' => array_values(User::query()->whereIn('id', $automation->tell_user_ids)->whereKeyNot($viewer->id)->orderBy('name')->pluck('name')->all()),
            'isActive' => $automation->is_active,
            'canTurnOn' => $canTurnOn,
            'writeTools' => $canTurnOn ? self::writeTools($automation, $viewer) : [],
            'url' => route('automations.show', $automation),
            // Only a draft is turned on from its proposal; a paused automation may have changed since.
            'proposal' => $canTurnOn && $automation->is_draft ? $automation->proposal : null,
            'currentRules' => $canTurnOn && ! $automation->is_draft ? self::currentRules($automation) : null,
            'repositories' => $access->openAmong($automation->repositories ?? ($automation->repository === null ? [] : [$automation->repository]), $viewer),
        ];
    }

    /**
     * What a paused automation does now, in the shape of a proposal so the card shows both the same way. It names no
     * repository, because the viewer may not be able to open each one.
     *
     * @return array<string, array{value: mixed, reason: null}>
     */
    private static function currentRules(Automation $automation): array
    {
        $guardrails = app(Guardrails::class);
        $limits = [
            ...Arr::except($guardrails->clamp($automation->guardrails ?? []), [Guardrails::REPOSITORIES]),
            'runs_per_day' => $guardrails->dailyLimit($automation),
            'start_mode' => $automation->threadStartMode()->value,
        ];

        return [
            ...($automation->repository_mode === RepositoryMode::All ? ['repos' => ['value' => ['mode' => 'all', 'slugs' => []], 'reason' => null]] : []),
            'steps' => ['value' => array_map(fn (array $step): array => ['step' => $step['step'], 'reason' => null], $automation->steps ?? []), 'reason' => null],
            'outcomes' => ['value' => array_map(fn (string $kind, string $mode): array => ['level' => null, 'kind' => $kind, 'mode' => $mode, 'reason' => null], array_keys($automation->outcomes ?? []), array_values($automation->outcomes ?? [])), 'reason' => null],
            'guardrails' => ['value' => $limits, 'reason' => null],
        ];
    }

    /**
     * The tools of the connections the viewer may use that change something, so the card can let the person allow them by name.
     *
     * @return list<array{name: string, label: string, connection: string, isAllowed: bool}>
     */
    private static function writeTools(Automation $automation, User $viewer): array
    {
        $access = app(ConnectionAccess::class);
        $toolKind = app(ConnectionToolKind::class);
        $tools = [];

        foreach (Connection::query()->where('is_active', true)->orderBy('name')->get() as $connection) {
            if (! $access->mayUse($viewer, $connection)) {
                continue;
            }

            foreach ($connection->tools ?? [] as $tool) {
                if ($toolKind->isRead($connection, $tool['name'])) {
                    continue;
                }

                $name = ConnectionToolKind::writeName($connection, $tool['name']);
                $tools[] = ['name' => $name, 'label' => Str::ucfirst(Str::lower(Str::headline($tool['name']))), 'connection' => $connection->name, 'isAllowed' => in_array($name, $automation->allowed_writes, true)];
            }
        }

        return $tools;
    }
}
