<?php

namespace App\Services\DeepReview;

use App\DataTransferObjects\DeepReviewCandidate;
use App\DataTransferObjects\DeepReviewPlan;
use App\DataTransferObjects\DeepReviewResult;
use App\Support\ModelText;

/**
 * Every piece of text the deep review puts on GitHub, so the look of a
 * comment or a review body changes in this one class.
 */
final class DeepReviewBody
{
    /**
     * The text of an inline comment after its label: the claim, the optional
     * suggestion fences and the collapsed proof.
     */
    public static function comment(DeepReviewCandidate $candidate, ?DeepReviewPlan $plan = null, bool $withSuggestion = true): string
    {
        $parts = [ModelText::prose($candidate->claim)];

        if ($withSuggestion && $candidate->suggestion !== null) {
            $parts[] = trim($candidate->suggestion);
        }

        $parts[] = self::proofBlock($candidate, self::raisedBy($candidate, $plan));

        return implode("\n\n", $parts);
    }

    public static function label(DeepReviewCandidate $candidate): string
    {
        $severity = $candidate->severity === 'consider' ? 'NITPICK' : strtoupper($candidate->severity);

        return "{$candidate->category} · {$severity} · {$candidate->outcome}";
    }

    /**
     * Names the specialists that raised a candidate, with run counts for the
     * ones that ran more than once: `logic (3 of 3 runs), security`.
     */
    public static function raisedBy(DeepReviewCandidate $candidate, ?DeepReviewPlan $plan = null): string
    {
        $runsRaised = [];
        foreach ($candidate->raisedBy as $entry) {
            $name = ModelText::plain(explode('#', $entry)[0]);
            $runsRaised[$name] = ($runsRaised[$name] ?? 0) + 1;
        }

        $plannedRuns = [];
        foreach ($plan->specialists ?? [] as $specialist) {
            $plannedRuns[ModelText::plain($specialist['name'])] = $specialist['runs'];
        }

        $names = [];
        foreach ($runsRaised as $name => $raised) {
            $planned = $plannedRuns[$name] ?? 1;
            $names[] = $planned > 1 ? "{$name} ({$raised} of {$planned} runs)" : $name;
        }

        return implode(', ', $names);
    }

    /**
     * @param  list<DeepReviewCandidate>  $postedFindings  findings posted as line comments
     * @param  list<DeepReviewCandidate>  $bodyFindings  findings that could not be line comments
     * @param  list<DeepReviewCandidate>  $fastOutcomesWithoutComment  first-pass findings that have no thread to reply on
     */
    public static function review(
        DeepReviewPlan $plan,
        DeepReviewResult $result,
        array $postedFindings,
        array $bodyFindings,
        int $leftOut,
        array $fastOutcomesWithoutComment,
        ?string $policyNote,
        ?string $staleCommit,
        string $footer,
        bool $withdrewBlockingReview = false,
    ): string {
        $questions = array_values(array_filter(
            $result->questions(),
            fn (DeepReviewCandidate $candidate): bool => $candidate->source === 'specialist',
        ));
        $hasNothingToSay = $postedFindings === [] && $bodyFindings === [] && $questions === [];

        $parts = ["**Deep review.** It ran because {$plan->reasonSentence()}."];

        if ($withdrewBlockingReview) {
            $parts[] = 'The first review requested changes for a finding that this review withdrew. A person should confirm and dismiss that review.';
        }

        if ($staleCommit !== null) {
            $parts[] = "New commits arrived while this review ran, so Yak posted it as a comment on `{$staleCommit}`. Request a re-review for the latest changes.";
        }

        if ($hasNothingToSay) {
            $parts[] = trim('No further findings. ' . self::firstReviewSentence($result));
        }

        if ($result->specialists !== []) {
            $parts[] = self::specialistsLine($result);
        }

        if ($result->candidates !== []) {
            $counts = $result->counts();
            $findingCount = count($postedFindings) + count($bodyFindings);
            $parts[] = 'Checked ' . count($result->candidates) . ' candidates: '
                . "{$counts['reproduced']} reproduced, {$counts['traced']} traced, {$counts['refuted']} refuted, {$counts['unproven']} unproven. "
                . "{$findingCount} findings, " . count($postedFindings) . ' as line comments.';
        }

        if ($bodyFindings !== []) {
            $parts[] = "#### Findings\n\n" . implode("\n\n", array_map(
                fn (DeepReviewCandidate $candidate): string => '**[' . self::label($candidate) . ']** ' . ModelText::span("{$candidate->file}:{$candidate->line}") . "\n\n"
                    . self::comment($candidate, $plan, withSuggestion: false),
                $bodyFindings,
            ));
        }

        if ($questions !== []) {
            $parts[] = "#### Questions\n\n" . implode("\n", array_map(
                fn (DeepReviewCandidate $candidate): string => '- ' . ModelText::span("{$candidate->file}:{$candidate->line}") . ': ' . ModelText::prose((string) $candidate->question),
                $questions,
            ));
        }

        if ($fastOutcomesWithoutComment !== []) {
            $parts[] = "#### Earlier findings\n\n" . implode("\n", array_map(
                fn (DeepReviewCandidate $candidate): string => '- ' . ModelText::span("{$candidate->file}:{$candidate->line}") . ' ' . ModelText::prose($candidate->claim) . ' ' . self::fastOutcomeSentence($candidate),
                $fastOutcomesWithoutComment,
            ));
        }

        if ($leftOut > 0) {
            $parts[] = $leftOut === 1
                ? '1 more finding was left out to keep this review short. It is stored with the review.'
                : "{$leftOut} more findings were left out to keep this review short. They are stored with the review.";
        }

        $parts[] = "<details>\n<summary>For the reviewer</summary>\n\n" . ModelText::prose($result->summary) . "\n</details>";

        if ($policyNote !== null && $policyNote !== '') {
            $parts[] = $policyNote;
        }

        if ($footer !== '') {
            $parts[] = $footer;
        }

        return implode("\n\n", $parts);
    }

    /**
     * The reply on a first-pass finding's thread, or null when there is nothing to say.
     */
    public static function fastReply(DeepReviewCandidate $candidate): ?string
    {
        return match ($candidate->outcome) {
            'reproduced' => "**Reproduced.** The deep review confirmed this finding by running it.\n\n" . self::proofBlock($candidate),
            'traced' => "**Confirmed by tracing.** The deep review followed the code path and this finding holds.\n\n" . self::proofBlock($candidate),
            'refuted' => '**Withdrawn.** ' . ModelText::prose($candidate->evidence) . "\n\nThis finding does not hold, so Yak is withdrawing it. Please resolve this thread.",
            default => null,
        };
    }

    public static function failureComment(string $reason): string
    {
        return "**The deep review did not finish.** {$reason} The first review above stands.";
    }

    /**
     * Counts what the deep pass did with the first review's findings, for a review that adds nothing new.
     */
    private static function firstReviewSentence(DeepReviewResult $result): string
    {
        $confirmed = $withdrawn = 0;
        foreach ($result->candidates as $candidate) {
            if ($candidate->source !== 'fast') {
                continue;
            }
            $confirmed += in_array($candidate->outcome, ['reproduced', 'traced'], true) ? 1 : 0;
            $withdrawn += $candidate->outcome === 'refuted' ? 1 : 0;
        }

        $noun = fn (int $count): string => $count === 1 ? '1 finding' : "{$count} findings";

        return match (true) {
            $confirmed > 0 && $withdrawn > 0 => "It confirmed {$noun($confirmed)} from the first review and withdrew {$withdrawn}.",
            $confirmed > 0 => "It confirmed {$noun($confirmed)} from the first review.",
            $withdrawn > 0 => "It withdrew {$noun($withdrawn)} from the first review.",
            default => '',
        };
    }

    private static function fastOutcomeSentence(DeepReviewCandidate $candidate): string
    {
        return match ($candidate->outcome) {
            'reproduced' => 'The deep review reproduced this.',
            'traced' => 'The deep review confirmed this by tracing.',
            default => 'The deep review withdrew this: ' . ModelText::prose($candidate->evidence),
        };
    }

    private static function specialistsLine(DeepReviewResult $result): string
    {
        $runs = [];
        foreach ($result->specialists as $specialist) {
            $name = ModelText::plain($specialist['name']);
            $runs[$name] = ($runs[$name] ?? 0) + 1;
        }

        $names = [];
        foreach ($runs as $name => $count) {
            $names[] = $count > 1 ? "{$name} ({$count} runs)" : (string) $name;
        }

        return 'Specialists: ' . implode(', ', $names) . '.';
    }

    private static function proofBlock(DeepReviewCandidate $candidate, string $foundBy = ''): string
    {
        $lines = [];

        if ($candidate->proofCommand !== null) {
            $lines[] = ModelText::fenced(trim($candidate->proofCommand));
        } elseif (trim($candidate->evidence) !== '') {
            $lines[] = ModelText::prose($candidate->evidence);
        }

        if ($candidate->proofOutput !== null) {
            $lines[] = ModelText::fenced(trim($candidate->proofOutput));
        }

        if ($foundBy !== '') {
            $lines[] = "Found by: {$foundBy}.";
        }

        return "<details><summary>Proof</summary>\n\n" . implode("\n\n", $lines) . "\n</details>";
    }
}
