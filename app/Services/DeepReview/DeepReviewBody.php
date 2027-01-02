<?php

namespace App\Services\DeepReview;

use App\DataTransferObjects\DeepReviewCandidate;
use App\DataTransferObjects\DeepReviewPlan;
use App\DataTransferObjects\DeepReviewResult;
use App\Services\ReviewGraphics\ReviewBodyParts;
use App\Support\ModelText;
use App\Support\ReviewWording;
use Illuminate\Support\Str;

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
    public static function comment(DeepReviewCandidate $candidate, ?DeepReviewPlan $plan = null, bool $withSuggestion = true, string $style = 'labels'): string
    {
        if ($style === 'plain') {
            return self::plainComment($candidate, $plan, $withSuggestion);
        }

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
        return implode(', ', self::raisedByNames($candidate, $plan));
    }

    /**
     * @return list<string>
     */
    private static function raisedByNames(DeepReviewCandidate $candidate, ?DeepReviewPlan $plan): array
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

        return $names;
    }

    /**
     * A comment in plain style: the lead and the claim in one paragraph, the
     * suggestion fences, the fold with the proof, and the footer. A question
     * has the question, a fold with what Yak checked when there is evidence,
     * and a footer.
     */
    private static function plainComment(DeepReviewCandidate $candidate, ?DeepReviewPlan $plan, bool $withSuggestion): string
    {
        if ($candidate->outcome === 'unproven') {
            $parts = [ReviewWording::QUESTION_LEAD . ' ' . ModelText::prose((string) $candidate->question), self::plainFold($candidate)];
            $parts[] = ReviewWording::questionFooter($candidate->category, ReviewWording::joinNames(self::raisedByNames($candidate, $plan)));

            return implode("\n\n", array_filter($parts, fn (string $part): bool => $part !== ''));
        }

        $claim = ModelText::prose($candidate->claim);
        $parts = [ReviewWording::lead($candidate->severity) . ' ' . ($candidate->severity === 'consider' ? ReviewWording::withoutNitPrefix($claim) : $claim)];

        if ($withSuggestion && $candidate->suggestion !== null) {
            $parts[] = trim($candidate->suggestion);
        }

        $parts[] = self::plainFold($candidate);
        $parts[] = ReviewWording::footer($candidate->category, ReviewWording::joinNames(self::raisedByNames($candidate, $plan)));

        return implode("\n\n", array_filter($parts, fn (string $part): bool => $part !== ''));
    }

    /**
     * The collapsed proof: the command and its output for a reproduced
     * finding, the evidence for a traced one. A question's fold holds the
     * evidence and, when something was run, the command and its output.
     */
    private static function plainFold(DeepReviewCandidate $candidate): string
    {
        $lines = [];

        if ($candidate->outcome === 'unproven') {
            if (trim($candidate->evidence) === '') {
                return '';
            }
            $lines[] = ModelText::prose($candidate->evidence);
            if ($candidate->proofCommand !== null) {
                $lines[] = ModelText::fenced(trim($candidate->proofCommand));
            }
            if ($candidate->proofOutput !== null) {
                $lines[] = ModelText::fenced(trim($candidate->proofOutput));
            }
        } elseif ($candidate->outcome === 'reproduced') {
            $lines[] = ModelText::fenced(trim((string) $candidate->proofCommand));
            if ($candidate->proofOutput !== null) {
                $lines[] = ModelText::fenced(trim($candidate->proofOutput));
            }
        } elseif (trim($candidate->evidence) !== '') {
            $lines[] = ModelText::prose($candidate->evidence);
        }

        if ($lines === []) {
            return '';
        }

        return '<details><summary>' . ReviewWording::proofLabel($candidate->outcome) . "</summary>\n\n" . implode("\n\n", $lines) . "\n\n</details>";
    }

    /**
     * @param  list<DeepReviewCandidate>  $postedFindings  findings posted as line comments
     * @param  list<DeepReviewCandidate>  $bodyFindings  findings that could not be line comments
     * @param  list<DeepReviewCandidate>  $fastOutcomesWithoutComment  first-pass findings that have no thread to reply on
     * @param  array{blocking: int, should_fix: int, questions: int, nits: int}|null  $tally  the counts of the whole review, for the plain style's verdict sentence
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
        string $style = 'labels',
        ?array $tally = null,
        bool $hasInlineComments = false,
    ): string {
        return self::reviewParts($plan, $result, $postedFindings, $bodyFindings, $leftOut, $fastOutcomesWithoutComment, $policyNote, $staleCommit, $footer, $withdrewBlockingReview, $style, $tally, $hasInlineComments)->text();
    }

    /**
     * The review body in parts. A plain review has its verdict sentence as a part of its own;
     * a labels review is all in `after`.
     *
     * @param  list<DeepReviewCandidate>  $postedFindings  findings posted as line comments
     * @param  list<DeepReviewCandidate>  $bodyFindings  findings that could not be line comments
     * @param  list<DeepReviewCandidate>  $fastOutcomesWithoutComment  first-pass findings that have no thread to reply on
     * @param  array{blocking: int, should_fix: int, questions: int, nits: int}|null  $tally  the counts of the whole review, for the plain style's verdict sentence
     */
    public static function reviewParts(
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
        string $style = 'labels',
        ?array $tally = null,
        bool $hasInlineComments = false,
    ): ReviewBodyParts {
        if ($style === 'plain') {
            return self::plainReview($plan, $result, $bodyFindings, $leftOut, $fastOutcomesWithoutComment, $policyNote, $staleCommit, $footer, $withdrewBlockingReview, $tally ?? ['blocking' => 0, 'should_fix' => 0, 'questions' => 0, 'nits' => 0], $hasInlineComments);
        }

        $questions = array_values(array_filter(
            $result->questions(),
            fn (DeepReviewCandidate $candidate): bool => $candidate->source === 'specialist',
        ));
        $hasNothingToSay = $postedFindings === [] && $bodyFindings === [] && $questions === [];

        $parts = ["**Deep check.** It ran because {$plan->reasonSentence()}."];

        if ($withdrewBlockingReview) {
            $parts[] = 'The first check requested changes for a finding that this check withdrew. A person should confirm and dismiss that request.';
        }

        if ($staleCommit !== null) {
            $parts[] = "New commits arrived while this check ran, so Yak posted it as a comment on `{$staleCommit}`. Comment `/yak check` for the latest changes.";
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
                . $findingCount . ' ' . Str::plural('finding', $findingCount) . ', ' . count($postedFindings) . ' as line comments.';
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
                ? '1 more finding was left out to keep this comment short. It is stored with the check.'
                : "{$leftOut} more findings were left out to keep this comment short. They are stored with the check.";
        }

        $parts[] = "<details>\n<summary>For the reviewer</summary>\n\n" . ModelText::prose($result->summary) . "\n</details>";

        if ($policyNote !== null && $policyNote !== '') {
            $parts[] = $policyNote;
        }

        if ($footer !== '') {
            $parts[] = $footer;
        }

        return new ReviewBodyParts('', '', '', implode("\n\n", $parts));
    }

    /**
     * @param  list<DeepReviewCandidate>  $bodyFindings
     * @param  list<DeepReviewCandidate>  $fastOutcomesWithoutComment
     * @param  array{blocking: int, should_fix: int, questions: int, nits: int}  $tally
     */
    private static function plainReview(
        DeepReviewPlan $plan,
        DeepReviewResult $result,
        array $bodyFindings,
        int $leftOut,
        array $fastOutcomesWithoutComment,
        ?string $policyNote,
        ?string $staleCommit,
        string $footer,
        bool $withdrewBlockingReview,
        array $tally,
        bool $hasInlineComments,
    ): ReviewBodyParts {
        $questions = array_values(array_filter(
            $result->questions(),
            fn (DeepReviewCandidate $candidate): bool => $candidate->source === 'specialist',
        ));

        $verdict = ReviewWording::verdict($tally['blocking'], $tally['should_fix'], $tally['questions'], $tally['nits'], $hasInlineComments);
        $parts = [];

        if ($questions !== []) {
            $items = [];
            foreach ($questions as $position => $candidate) {
                $items[] = ($position + 1) . '. ' . ModelText::span("{$candidate->file}:{$candidate->line}") . ' ' . ModelText::prose((string) $candidate->question);
            }
            $parts[] = "**Questions**\n\n" . implode("\n", $items);
        }

        [$confirmed, $withdrawn] = self::firstReviewCounts($result);
        if (($firstReview = ReviewWording::firstReviewSentence($confirmed, $withdrawn)) !== '') {
            $parts[] = $firstReview;
        }

        if ($bodyFindings !== []) {
            $parts[] = "**Findings outside the diff**\n\n" . implode("\n\n", array_map(
                fn (DeepReviewCandidate $candidate): string => ModelText::span("{$candidate->file}:{$candidate->line}") . "\n\n" . self::comment($candidate, $plan, withSuggestion: false, style: 'plain'),
                $bodyFindings,
            ));
        }

        if ($fastOutcomesWithoutComment !== []) {
            $parts[] = "**Earlier findings**\n\n" . implode("\n", array_map(
                fn (DeepReviewCandidate $candidate): string => '- ' . ModelText::span("{$candidate->file}:{$candidate->line}") . ' ' . ModelText::prose($candidate->claim) . ' ' . self::fastOutcomeSentence($candidate),
                $fastOutcomesWithoutComment,
            ));
        }

        if ($leftOut > 0) {
            $parts[] = $leftOut === 1
                ? '1 more finding was left out to keep this comment short. It is stored with the check.'
                : "{$leftOut} more findings were left out to keep this comment short. They are stored with the check.";
        }

        if ($withdrewBlockingReview) {
            $parts[] = 'The first check requested changes for a finding that this check withdrew. A person should confirm and dismiss that request.';
        }

        if ($staleCommit !== null) {
            $parts[] = "New commits arrived while this check ran, so Yak posted it as a comment on `{$staleCommit}`. Comment `/yak check` for the latest changes.";
        }

        $howItWasDone = ["The deep check ran because {$plan->reasonSentence()}."];
        if ($plan->fastPassReason !== '') {
            $howItWasDone[] = 'The first check said: ' . ModelText::plain($plan->fastPassReason);
        }
        if ($result->specialists !== []) {
            $howItWasDone[] = self::specialistsLine($result);
        }
        if ($result->candidates !== []) {
            $counts = $result->counts();
            $howItWasDone[] = 'It checked ' . count($result->candidates) . ' candidates: '
                . "{$counts['reproduced']} reproduced, {$counts['traced']} traced, {$counts['refuted']} refuted, {$counts['unproven']} unproven.";
        }
        $parts[] = "<details><summary>How this check was done</summary>\n\n" . implode("\n\n", $howItWasDone) . "\n</details>";

        $parts[] = "<details><summary>For the reviewer</summary>\n\n" . ModelText::prose($result->summary) . "\n</details>";

        if ($policyNote !== null && $policyNote !== '') {
            $parts[] = $policyNote;
        }

        if ($footer !== '') {
            $parts[] = $footer;
        }

        return new ReviewBodyParts('', $verdict, '', implode("\n\n", $parts));
    }

    /**
     * What the deep pass did with the first review's findings.
     *
     * @return array{0: int, 1: int} the confirmed and the withdrawn count
     */
    private static function firstReviewCounts(DeepReviewResult $result): array
    {
        $confirmed = $withdrawn = 0;
        foreach ($result->candidates as $candidate) {
            if ($candidate->source !== 'fast') {
                continue;
            }
            $confirmed += in_array($candidate->outcome, ['reproduced', 'traced'], true) ? 1 : 0;
            $withdrawn += $candidate->outcome === 'refuted' ? 1 : 0;
        }

        return [$confirmed, $withdrawn];
    }

    /**
     * The reply on a first-pass finding's thread, or null when there is nothing to say.
     */
    public static function fastReply(DeepReviewCandidate $candidate, string $style = 'labels'): ?string
    {
        if ($style === 'plain' && in_array($candidate->outcome, ['reproduced', 'traced'], true)) {
            $sentence = $candidate->outcome === 'reproduced' ? 'Yak reproduced this in the sandbox.' : 'Yak traced this through the code.';

            return trim("**Confirmed.** {$sentence}\n\n" . self::plainFold($candidate));
        }

        return match ($candidate->outcome) {
            'reproduced' => "**Reproduced.** The deep check confirmed this finding by running it.\n\n" . self::proofBlock($candidate),
            'traced' => "**Confirmed by tracing.** The deep check followed the code path and this finding holds.\n\n" . self::proofBlock($candidate),
            'refuted' => '**Withdrawn.** ' . ModelText::prose($candidate->evidence) . "\n\nThis finding does not hold, so Yak is withdrawing it. Please resolve this thread.",
            default => null,
        };
    }

    public static function failureComment(string $reason): string
    {
        return "**The deep check did not finish.** {$reason} The first check above stands.";
    }

    /**
     * Counts what the deep pass did with the first review's findings, for a review that adds nothing new.
     */
    private static function firstReviewSentence(DeepReviewResult $result): string
    {
        [$confirmed, $withdrawn] = self::firstReviewCounts($result);

        $noun = fn (int $count): string => $count === 1 ? '1 finding' : "{$count} findings";

        return match (true) {
            $confirmed > 0 && $withdrawn > 0 => "It confirmed {$noun($confirmed)} from the first check and withdrew {$withdrawn}.",
            $confirmed > 0 => "It confirmed {$noun($confirmed)} from the first check.",
            $withdrawn > 0 => "It withdrew {$noun($withdrawn)} from the first check.",
            default => '',
        };
    }

    private static function fastOutcomeSentence(DeepReviewCandidate $candidate): string
    {
        return match ($candidate->outcome) {
            'reproduced' => 'The deep check reproduced this.',
            'traced' => 'The deep check confirmed this by tracing.',
            default => 'The deep check withdrew this: ' . ModelText::prose($candidate->evidence),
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
