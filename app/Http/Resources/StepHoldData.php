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
 * The held steps of a thread, oldest first, as the conversation shows them: every open one and the latest answered
 * ones. Mirrored by `StepHold` in
 * resources/js/types/threads.ts.
 *
 * @phpstan-type HoldPerson array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}
 * @phpstan-type StepHoldProp array{id: string, toolUseId: string, kind: value-of<StepHoldKind>, title: string, command: string, reason: ?string, resultSaid: ?string, source: ?string, similarScope: ?string, answer: value-of<StepHoldAnswer>|null, answeredBy: HoldPerson|null, answeredAt: ?string, createdAt: ?string, canAnswer: bool, isCheckingAccess: bool, answerers: list<HoldPerson>, notified: array{originLabel: string, ownerName: ?string}|null}
 */
final class StepHoldData
{
    /** How many answered steps the page carries; older ones stay in the database. */
    public const int ANSWERED_SHOWN = 20;

    /** The Bash flags that change what a command does, shown under it when set. */
    private const array BASH_FLAGS = ['run_in_background', 'timeout', 'dangerouslyDisableSandbox'];

    /**
     * @return list<StepHoldProp>
     */
    public static function for(Thread $thread, User $viewer): array
    {
        $holds = $thread->holds()->whereNull('answer')->get()
            ->concat($thread->holds()->whereNotNull('answer')->latest('id')->limit(self::ANSWERED_SHOWN)->get())
            ->sortBy('id')->values();

        if ($holds->isEmpty()) {
            return [];
        }

        $person = PersonRefData::resolver($thread);
        $isOpen = $holds->contains(fn (StepHold $hold): bool => $hold->answer === null);
        $canAnswer = $isOpen && HoldAnswerers::canAnswer($thread, $viewer);
        $isCheckingAccess = $isOpen && HoldAnswerers::isCheckingAccess($thread);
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
                'isCheckingAccess' => $hold->answer === null && $isCheckingAccess,
                'answerers' => $hold->answer === null ? $answerers : [],
                'notified' => $hold->answer === null ? $notified : null,
            ];
        }

        return $rows;
    }

    /**
     * Exactly what a person approves, as stored: a shell command in full with any flag set on it; for any other tool its
     * name and every input field, the field itself when it is the only one.
     */
    private static function command(StepHold $hold): string
    {
        $input = $hold->tool_input;
        $command = $input['command'] ?? null;

        if ($hold->tool_name === 'Bash' && is_string($command)) {
            $flags = array_filter(array_intersect_key($input, array_flip(self::BASH_FLAGS)), fn (mixed $value): bool => $value !== null && $value !== false);

            return $command . implode('', array_map(fn (string $name, mixed $value): string => "\n{$name}: " . json_encode($value), array_keys($flags), $flags));
        }

        $only = count($input) === 1 ? reset($input) : null;

        return $hold->tool_name . "\n" . (is_string($only) ? $only : (string) json_encode($input, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
