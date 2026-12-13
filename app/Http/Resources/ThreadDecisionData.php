<?php

namespace App\Http\Resources;

use App\Models\Artifact;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\User;
use App\Services\Threads\Decisions\DecisionText;

/**
 * One decision as the thread shows it and as its `decision` event carries it: the whole record, which a client
 * replaces by id. Built only when an event is published or an answer is returned, never while a page is built.
 * Mirrored by `Decision` in resources/js/types/decisions.ts.
 *
 * @phpstan-type PersonRef array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}
 * @phpstan-type DecisionPayload array{id: int, state: 'open'|'variants'|'settled'|'withdrawn', raisedBy: ?PersonRef, first: array{person: PersonRef, text: string, isDone: bool, version: ?int}, second: array{person: PersonRef, text: string}, reason: string, outputKind: 'code'|'shared_file', file: ?array{artifactId: string, fileName: string}, variants: ?array{a: string, b: string}, choice: 'first'|'second'|'both'|null, decidedBy: ?PersonRef, decidedAt: ?string, preferences: list<array{person: PersonRef, variant: 'a'|'b'}>, pick: 'a'|'b'|'mix'|null, mixText: ?string, pickedBy: ?PersonRef, pickedAt: ?string, withdrawnBy: ?PersonRef, withdrawnAt: ?string, kind: 'conflict'|'choice', titles: ?array{a: string, b: string}}
 */
final class ThreadDecisionData
{
    /**
     * @return DecisionPayload
     */
    public static function for(Thread $thread, ThreadDecision $decision): array
    {
        $preferences = $decision->preferences ?? [];
        $ids = array_filter([$decision->raised_by_user_id, $decision->first_user_id, $decision->second_user_id, $decision->decided_by_user_id, $decision->picked_by_user_id, $decision->withdrawn_by_user_id, ...array_map('intval', array_keys($preferences))]);
        $users = $ids === [] ? collect() : User::query()->whereKey($ids)->get()->keyBy('id');
        $resolve = PersonRefData::resolver($thread);
        $person = fn (?int $userId, ?string $name): ?array => $resolve($userId === null ? null : $users->get($userId), $name, $userId);
        $file = $decision->artifact_id === null ? null : Artifact::query()->whereKey($decision->artifact_id)->first(['public_id', 'filename']);
        $fileName = $file === null ? null : (string) $file->filename;
        $options = ($decision->kind ?? 'conflict') === 'choice' ? $decision->choice_options : null;
        $hasVariants = $fileName !== null;

        /** @var array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int} $first */
        $first = $person($decision->first_user_id, $decision->first_name);
        /** @var array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int} $second */
        $second = $person($decision->second_user_id, $decision->second_name);

        return [
            'id' => $decision->id,
            'state' => $decision->state->value,
            'raisedBy' => $person($decision->raised_by_user_id, $decision->raised_by_name),
            'first' => ['person' => $first, 'text' => DecisionText::firstLine($decision->first_text), 'isDone' => $decision->first_is_done, 'version' => $decision->artifact_version],
            'second' => ['person' => $second, 'text' => DecisionText::firstLine($decision->second_text)],
            'reason' => $decision->reason,
            'outputKind' => $decision->output_kind,
            'file' => $file === null ? null : ['artifactId' => (string) $file->public_id, 'fileName' => (string) $file->filename],
            'variants' => $options !== null ? ['a' => $options['a']['path'], 'b' => $options['b']['path']] : ($hasVariants ? ['a' => DecisionText::variantName((string) $fileName, 'a'), 'b' => DecisionText::variantName((string) $fileName, 'b')] : null),
            'choice' => $decision->choice?->value,
            'decidedBy' => $person($decision->decided_by_user_id, null),
            'decidedAt' => $decision->decided_at?->toIso8601String(),
            'preferences' => array_values(array_filter(array_map(
                fn (int|string $userId, string $variant): ?array => ($ref = $person((int) $userId, null)) === null ? null : ['person' => $ref, 'variant' => $variant === 'b' ? 'b' : 'a'],
                array_keys($preferences),
                array_values($preferences),
            ))),
            'pick' => $decision->pick?->value,
            'mixText' => $decision->mix_text,
            'pickedBy' => $person($decision->picked_by_user_id, null),
            'pickedAt' => $decision->picked_at?->toIso8601String(),
            'withdrawnBy' => $person($decision->withdrawn_by_user_id, null),
            'withdrawnAt' => $decision->withdrawn_at?->toIso8601String(),
            'kind' => $decision->kind ?? 'conflict',
            'titles' => $options === null ? null : ['a' => $options['a']['title'], 'b' => $options['b']['title']],
        ];
    }
}
