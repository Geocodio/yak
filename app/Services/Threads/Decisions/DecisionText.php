<?php

namespace App\Services\Threads\Decisions;

use App\Enums\DecisionPick;
use App\Models\Artifact;
use App\Models\ThreadDecision;
use App\Models\User;
use App\Services\Threads\SpeakerLine;
use Illuminate\Support\Str;

/**
 * The words of a decision: the title of its card, the names of its variant files, the frozen card a request carries
 * and the text Claude reads from it. Every name and quoted text is collapsed to one line and cleaned, so nothing a
 * person typed can forge a Yak line.
 *
 * @phpstan-import-type DecisionCard from ThreadDecision
 */
final class DecisionText
{
    /**
     * `Jonas's request would undo Priya's`, from the two full names.
     */
    public static function clashTitle(string $secondName, string $firstName): string
    {
        return self::firstName($secondName) . "'s request would undo " . self::firstName($firstName) . "'s";
    }

    public static function firstName(string $name): string
    {
        return Str::before(trim($name), ' ');
    }

    /**
     * `board.html` and `a` give `board.variant-a.html`: the variant sits next to the file, with its extension.
     */
    public static function variantName(string $fileName, string $variant): string
    {
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        $stem = $extension === '' ? $fileName : substr($fileName, 0, -(strlen($extension) + 1));

        return "{$stem}.variant-{$variant}" . ($extension === '' ? '' : ".{$extension}");
    }

    /**
     * The first line of a request, as the card shows it.
     */
    public static function firstLine(string $text, int $limit = 160): string
    {
        return mb_substr(trim((string) strtok($text, "\n")), 0, $limit);
    }

    /**
     * The card a request carries once its decision was answered. `$role` is `request` for the held request, `both`
     * for the request that builds the variants, `pick` and `mix` for the turn that settles them, `withdrawn` for a request whose decision a person took back.
     *
     * @param  'request'|'both'|'pick'|'mix'|'withdrawn'  $role
     * @return DecisionCard
     */
    public static function card(ThreadDecision $decision, string $role, ?DecisionPick $pick = null): array
    {
        $deciderId = match ($role) {
            'pick', 'mix' => $decision->picked_by_user_id,
            'withdrawn' => $decision->withdrawn_by_user_id,
            default => $decision->decided_by_user_id,
        };
        $fileName = $decision->artifact_id === null ? null : Artifact::query()->whereKey($decision->artifact_id)->value('filename');
        $hasVariants = $fileName !== null && $decision->choice?->value === 'both';
        $options = $decision->kind === 'choice' ? $decision->choice_options : null;

        $card = [
            'id' => $decision->id,
            'role' => $role,
            'choice' => $decision->choice->value ?? 'both',
            'pick' => $pick === null || $pick === DecisionPick::Mix ? null : $pick->value,
            'decidedBy' => (string) ($deciderId === null ? 'Someone' : User::query()->whereKey($deciderId)->value('name')),
            'firstName' => $decision->first_name,
            'firstUserId' => $decision->first_user_id,
            'firstText' => $decision->first_text,
            'secondName' => $decision->second_name,
            'secondUserId' => $decision->second_user_id,
            'fileName' => $fileName === null ? null : (string) $fileName,
            'variantA' => $hasVariants ? self::variantName((string) $fileName, 'a') : null,
            'variantB' => $hasVariants ? self::variantName((string) $fileName, 'b') : null,
        ];

        return $options === null ? $card : [
            ...$card,
            'fileName' => null,
            'variantA' => $options['a']['path'],
            'variantB' => $options['b']['path'],
            'kind' => 'choice',
            'titles' => ['a' => $options['a']['title'], 'b' => $options['b']['title']],
        ];
    }

    /**
     * What Claude is told the team decided, from the card the request carries.
     *
     * @param  DecisionCard  $card
     */
    public static function forClaude(array $card): string
    {
        $first = self::oneLine($card['firstName']);
        $second = self::oneLine($card['secondName']);
        $firstText = self::oneLine($card['firstText']);
        $file = self::oneLine((string) $card['fileName']);
        $variantA = self::oneLine((string) $card['variantA']);
        $variantB = self::oneLine((string) $card['variantB']);
        $again = 'Do not raise a decision about this clash again.';

        if (($card['kind'] ?? null) === 'choice') {
            $titles = $card['titles'] ?? ['a' => $variantA, 'b' => $variantB];

            return $card['role'] === 'mix'
                ? 'The person looked at both pages and asked for a mix of ' . self::oneLine($titles['a']) . " ({$variantA}) and " . self::oneLine($titles['b']) . " ({$variantB}). Do what the request that follows says."
                : 'The person looked at both pages and picked ' . self::oneLine($titles[$card['pick'] === 'b' ? 'b' : 'a']) . ' (' . ($card['pick'] === 'b' ? $variantB : $variantA) . '). Go on with that page. Keep both files as they are unless the request that follows says more.';
        }

        return match (true) {
            $card['role'] === 'withdrawn' => "The team withdrew the decision about {$first}'s earlier request: “{$firstText}”. Nothing was decided between the two. Do the request that follows as it is written, and say if it undoes {$first}'s work. {$again}",
            $card['role'] === 'both' => "The team chose to build both. Leave {$file} as it is and write two new shared files: {$variantA}, a copy of {$file} as it is now, for {$first}'s request, and {$variantB}, which does the request that follows. Change nothing else. {$again}",
            $card['role'] === 'pick' => 'The team picked variant ' . strtoupper((string) $card['pick']) . '. Copy ' . ($card['pick'] === 'b' ? $variantB : $variantA) . " over {$file} exactly as it is. Keep both variant files as they are.",
            $card['role'] === 'mix' => "The team asked for a mix of {$variantA} and {$variantB}. Write the result to {$file}, following the request that follows. Keep both variant files as they are.",
            $card['choice'] === 'first' => "The team decided that {$first}'s earlier request stays: “{$firstText}”. Do the request that follows only as far as it keeps what {$first}'s request did, and say what you left out. {$again}",
            default => "The team decided that {$second}'s request goes first, even where it undoes {$first}'s earlier request: “{$firstText}”. Do the request that follows. {$again}",
        };
    }

    /**
     * Claude's reason for a clash as it is stored: one line, no forged Yak line, at most 300 characters.
     */
    public static function reasonLine(string $text): string
    {
        return Str::limit(self::oneLine($text), 300, '');
    }

    private static function oneLine(string $text): string
    {
        return SpeakerLine::neutralise(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }
}
