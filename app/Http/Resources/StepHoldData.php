<?php

namespace App\Http\Resources;

use App\Enums\StepHoldAnswer;
use App\Enums\StepHoldKind;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\TurnOrigin;

/**
 * The held steps of a thread, oldest first, as the conversation shows them. Mirrored by `StepHold` in
 * resources/js/types/threads.ts.
 *
 * @phpstan-type HoldPerson array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}
 * @phpstan-type StepHoldProp array{id: string, toolUseId: string, kind: value-of<StepHoldKind>, title: string, command: string, reason: ?string, resultSaid: ?string, source: ?string, similarScope: ?string, answer: value-of<StepHoldAnswer>|null, answeredBy: HoldPerson|null, answeredAt: ?string, createdAt: ?string, canAnswer: bool, answerers: list<HoldPerson>, notified: array{originLabel: string, ownerName: ?string}|null}
 */
final class StepHoldData
{
    /**
     * @return list<StepHoldProp>
     */
    public static function for(Thread $thread, User $viewer): array
    {
        $holds = $thread->holds()->orderBy('id')->get();

        if ($holds->isEmpty()) {
            return [];
        }

        $person = PersonRefData::resolver($thread);
        $isOpen = $holds->contains(fn (StepHold $hold): bool => $hold->answer === null);
        $canAnswer = $isOpen && HoldAnswerers::canAnswer($thread, $viewer);
        $answerers = $isOpen ? array_values(array_filter(array_map(fn (User $user): ?array => $person($user), HoldAnswerers::people($thread)))) : [];
        $notified = $isOpen ? TurnOrigin::notified($thread) : null;
        $answeredBy = User::query()->whereIn('id', $holds->pluck('answered_by_user_id')->filter()->unique()->all())->get()->keyBy('id');

        $rows = [];

        foreach ($holds as $hold) {
            $rows[] = [
                'id' => $hold->public_id,
                'toolUseId' => $hold->tool_use_id,
                'kind' => $hold->kind->value,
                'title' => (string) ($hold->title ?? $hold->tool_name),
                'command' => self::command($hold),
                'reason' => $hold->reason,
                'resultSaid' => $hold->result_said,
                'source' => $hold->source,
                'similarScope' => $hold->similar_scope,
                'answer' => $hold->answer?->value,
                'answeredBy' => $hold->answered_by_user_id === null ? null : $person($answeredBy->get($hold->answered_by_user_id)),
                'answeredAt' => $hold->answered_at?->toIso8601String(),
                'createdAt' => $hold->created_at?->toIso8601String(),
                'canAnswer' => $hold->answer === null && $canAnswer && $hold->kind->canBeAnswered(),
                'answerers' => $hold->answer === null ? $answerers : [],
                'notified' => $hold->answer === null ? $notified : null,
            ];
        }

        return $rows;
    }

    /**
     * Exactly what a person approves, as stored: a shell command in full; for any other tool its name and every input
     * field, the field itself when it is the only one.
     */
    private static function command(StepHold $hold): string
    {
        $input = $hold->tool_input;
        $command = $input['command'] ?? null;

        if ($hold->tool_name === 'Bash' && is_string($command)) {
            return $command;
        }

        $only = count($input) === 1 ? reset($input) : null;

        return $hold->tool_name . "\n" . (is_string($only) ? $only : (string) json_encode($input, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
