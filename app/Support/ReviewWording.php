<?php

namespace App\Support;

use App\DataTransferObjects\ReviewFinding;
use App\DataTransferObjects\TaskStop;

/**
 * The words of the `plain` comment style: how serious a comment is, in
 * words, the verdict sentence of a review, and the titles of the "Yak
 * check" check. Pure text, so a wording change happens in this one class.
 */
final class ReviewWording
{
    public const QUESTION_LEAD = '**Question.**';

    private const QUESTION_FOOTER = 'the code alone does not answer this';

    public const CHECK_NAME = 'Yak check';

    /** The name the check had before; pull requests that are still open and stored rows carry it. */
    public const FORMER_CHECK_NAME = 'Yak review';

    public const CHECK_REVIEWING = ['Yak is checking it', 'The first check is running.'];

    public const CHECK_DEEP_RUNNING = ['First check posted. Deep check running.', 'The first check is posted. The deeper check tests its findings by running code.'];

    public const CHECK_DEEP_FAILED = ['First check posted. The deep check did not finish.', 'The first check stands alone.'];

    public const CHECK_REVIEW_FAILED = ['Yak could not finish its check', 'Open the details to see what happened.'];

    public const CHECK_SUPERSEDED = ['Superseded by a newer check', 'A newer check of this pull request replaced this one before its deep check started.'];

    public const CHECK_DONE_SUMMARY = 'Yak checked this pull request. Its findings are in the comments.';

    public static function isCheckName(mixed $name): bool
    {
        return in_array($name, [self::CHECK_NAME, self::FORMER_CHECK_NAME], true);
    }

    /**
     * The check of a review that its Claude account stopped. It names no account: the pull request can be public.
     *
     * @param  string  $title  what is on the pull request already
     * @return array{string, string}
     */
    public static function checkAccountStopped(string $title, TaskStop $stop): array
    {
        $reason = TaskStop::isUsageLimitStop($stop) ? 'Stopped at a usage limit' : 'Stopped: the Claude account needs a new secret';
        $day = TaskStop::usageLimitResetDay($stop->summary);
        $time = TaskStop::usageLimitResetTime($stop->summary);
        $resets = $time === null ? '' : ", resets {$time} UTC" . ($day === null ? '' : " on {$day}");

        return ["{$reason}{$resets}", "{$title} {$stop->summary} Yak does not start it again by itself: comment `/yak check` to check again."];
    }

    private const PROOF_LABELS = [
        'unproven' => 'What Yak checked',
        'reproduced' => 'Reproduced in the sandbox',
        'traced' => 'Traced through the code',
    ];

    /**
     * The bold lead that opens a comment of the given severity.
     */
    public static function lead(string $severity): string
    {
        return match ($severity) {
            'must_fix' => '**Blocks merge.**',
            'should_fix' => '**Should fix.**',
            default => '**Nit.**',
        };
    }

    /**
     * The summary line of the fold that holds a finding's proof.
     */
    public static function proofLabel(string $outcome): string
    {
        return self::PROOF_LABELS[$outcome] ?? 'Proof';
    }

    /**
     * Names in running text: `a`, `a and b`, `a, b and c`.
     *
     * @param  list<string>  $names
     */
    public static function joinNames(array $names): string
    {
        if (count($names) < 2) {
            return implode('', $names);
        }

        return implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names);
    }

    /**
     * The small line that closes a comment: the category, then who found it.
     */
    public static function footer(string $category, string $foundBy = ''): string
    {
        return '<sub>' . $category . ($foundBy === '' ? '' : " · found by {$foundBy}") . '</sub>';
    }

    public static function questionFooter(string $category, string $foundBy = ''): string
    {
        return '<sub>' . $category . ($foundBy === '' ? '' : " · found by {$foundBy}") . ' · ' . self::QUESTION_FOOTER . '</sub>';
    }

    /**
     * A `nit:` prefix would read "Nit. nit: ..." after the lead, so it goes and the sentence starts with a capital.
     */
    public static function withoutNitPrefix(string $text): string
    {
        if (preg_match('/^\s*nit:\s*(\S.*)$/is', $text, $match) !== 1) {
            return $text;
        }

        return mb_strtoupper(mb_substr($match[1], 0, 1)) . mb_substr($match[1], 1);
    }

    /**
     * A first review's comment in plain style: lead and text in one paragraph, then the category.
     */
    public static function fastComment(ReviewFinding $finding, string $body): string
    {
        $text = $finding->severity === 'consider' ? self::withoutNitPrefix($body) : $body;

        return self::lead($finding->severity) . ' ' . $text . "\n\n" . self::footer($finding->category);
    }

    /**
     * The lead sentence of a verdict without its bold marks and full stop.
     */
    public static function plainVerdict(int $blocking, int $shouldFix, int $questions = 0): string
    {
        return match (true) {
            $blocking === 1 => '1 problem blocks this merge',
            $blocking > 1 => "{$blocking} problems block this merge",
            $shouldFix > 0 => 'Nothing blocks this merge',
            $questions > 0 => 'No problems found',
            default => 'LGTM',
        };
    }

    /**
     * The sentence that opens a review: how many problems block the merge, what else needs doing,
     * the nits, and, when something needs doing and there are inline comments, where to find them.
     */
    public static function verdict(int $blocking, int $shouldFix, int $questions, int $nits, bool $hasInlineComments): string
    {
        $lead = self::plainVerdict($blocking, $shouldFix, $questions);
        $rest = self::verdictRest($blocking, $shouldFix, $questions, $nits, $hasInlineComments);

        // A review with nothing to say reads `LGTM` and nothing else, in both comment styles.
        return $lead === 'LGTM' && $rest === '' ? $lead : implode(' ', array_filter(["**{$lead}.**", $rest]));
    }

    /**
     * The verdict without its bold lead sentence, for a card that shows the lead as its headline.
     */
    public static function restSentence(int $blocking, int $shouldFix, int $questions, int $nits, bool $hasInlineComments): string
    {
        $rest = (string) preg_replace('/(\d+) more should be fixed/', '$1 more ' . ($shouldFix === 1 ? 'thing' : 'things') . ' should be fixed', self::verdictRest($blocking, $shouldFix, $questions, $nits, $hasInlineComments));

        return ucfirst($rest);
    }

    private static function verdictRest(int $blocking, int $shouldFix, int $questions, int $nits, bool $hasInlineComments): string
    {
        if ($blocking > 0) {
            $fixes = $shouldFix > 0 ? "{$shouldFix} more should be fixed" : '';
        } elseif ($shouldFix > 0) {
            $fixes = $shouldFix === 1 ? '1 thing should be fixed' : "{$shouldFix} things should be fixed";
        } else {
            $fixes = '';
        }

        $asks = match (true) {
            $questions === 0 => '',
            $questions === 1 => '1 question needs an answer from a person',
            default => "{$questions} questions need an answer from a person",
        };

        $rest = implode(', and ', array_filter([$fixes, $asks]));
        $hasItems = $blocking + $shouldFix + $questions > 0;
        $nounNits = $nits === 1 ? '1 nit' : "{$nits} nits";

        $nitSentence = match (true) {
            $nits === 0 => '',
            ! $hasItems => $nounNits . ($hasInlineComments ? ', inline below.' : '.'),
            default => ($nits === 1 ? 'There is also 1 nit.' : "There are also {$nits} nits."),
        };

        return implode(' ', array_filter([
            $rest === '' ? '' : "{$rest}.",
            $nitSentence,
            $hasItems && $hasInlineComments ? 'The details are inline below, and each proven one shows how it was checked.' : '',
        ]));
    }

    /**
     * What the first review's findings came to, for the deep review's summary.
     */
    public static function firstReviewSentence(int $confirmed, int $withdrawn): string
    {
        $noun = fn (int $count): string => $count === 1 ? '1 finding' : "{$count} findings";
        $parts = [];
        if ($confirmed > 0) {
            $parts[] = "{$noun($confirmed)} confirmed";
        }
        if ($withdrawn > 0) {
            // Only the first part carries the noun: "1 finding confirmed, 1 withdrawn".
            $parts[] = ($confirmed > 0 ? (string) $withdrawn : $noun($withdrawn)) . ' withdrawn';
        }

        return $parts === [] ? '' : 'From the first check: ' . implode(', ', $parts) . '.';
    }

    /**
     * The first line of a review that has a deep review behind it: `running` while it
     * runs, then `posted` or `failed`.
     */
    public static function statusLine(string $state, string $style, string $reasons = '', bool $hasCheck = true): string
    {
        $isPlain = $style === 'plain';

        return match ($state) {
            'running' => $isPlain
                ? "**First check done. A deep check is still running** because {$reasons}. It checks its findings by running code, so it can take ten minutes or more." . ($hasCheck ? ' Watch *Yak check* on this pull request.' : '')
                : "**A deep check is running.** It runs because {$reasons}. Yak will add a second comment with findings it tried in the sandbox.",
            'posted' => $isPlain
                ? '**First check.** The deep check is finished. See its result below.'
                : '**The deep check is finished.** See the next comment.',
            default => $isPlain
                ? '**First check.** The deep check did not finish, so this check stands alone.'
                : '**The deep check did not finish.** This check stands alone.',
        };
    }

    /**
     * The blocking, should-fix and question counts of a review.
     *
     * @param  array<int, string>  $severities  the severity of each finding
     * @return array{blocking: int, should_fix: int, questions: int, nits: int}
     */
    public static function tally(array $severities, int $questions = 0): array
    {
        $counts = array_count_values($severities);

        return ['blocking' => $counts['must_fix'] ?? 0, 'should_fix' => $counts['should_fix'] ?? 0, 'questions' => $questions, 'nits' => $counts['consider'] ?? 0];
    }

    /**
     * The title of a completed check: only the counts that are not zero.
     */
    public static function checkTitle(int $blocking, int $shouldFix, int $questions, int $nits = 0): string
    {
        $parts = array_filter([
            $blocking === 0 ? '' : ($blocking === 1 ? '1 blocks merge' : "{$blocking} block merge"),
            $shouldFix === 0 ? '' : "{$shouldFix} should fix",
            $questions === 0 ? '' : ($questions === 1 ? '1 question' : "{$questions} questions"),
            $nits === 0 ? '' : ($nits === 1 ? '1 nit' : "{$nits} nits"),
        ]);

        return 'Done · ' . ($parts === [] ? 'no problems found' : implode(', ', $parts));
    }

    /**
     * Statuses that leave the check as it is: with no review of the head there is no check, so a required one stays
     * pending until a review starts, and a pull request that has ended needs none.
     */
    public const CHECK_SILENT = ['merged', 'closed', 'off', 'skipped', 'not_reviewed', 'unreviewed_commits'];

    /**
     * The check for a review status key: the same status as every other surface, with no counts, times or "you". The
     * conclusion is `success` only for a clean review (`$isClean`: no finding or question open, the deep review did not fail), else `neutral`, never a failure, so Yak's open findings do not block a merge.
     *
     * @return array{status: 'in_progress'|'completed', conclusion: ?string, title: string, summary: string}
     */
    public static function checkFor(string $key, bool $isClean = true): array
    {
        [$status, $conclusion, $title] = match ($key) {
            'reviewing' => ['in_progress', null, 'Yak is checking it'],
            'resolving' => ['in_progress', null, 'Fixing a merge conflict'],
            'fixing' => ['in_progress', null, 'Fixing feedback'],
            'checking' => ['in_progress', null, 'Checking the fixes'],
            'deep_waiting' => ['in_progress', null, 'Deep check waits'],
            'ready' => ['completed', $isClean ? 'success' : 'neutral', 'Ready to merge'],
            'reviewed' => ['completed', $isClean ? 'success' : 'neutral', 'Checked'],
            'paused' => ['completed', 'neutral', 'Paused at the usage limit'],
            'failed' => ['completed', 'neutral', 'Yak could not finish its check'],
            'needs_you', 'reply', 'blocked' => ['completed', 'neutral', 'Waiting for a person'],
            default => ['completed', 'neutral', 'Not checked yet'],
        };

        return ['status' => $status, 'conclusion' => $conclusion, 'title' => $title, 'summary' => $status === 'in_progress' ? 'Yak is working on this pull request.' : 'Open the details to see where this pull request stands.'];
    }

    /**
     * Never a failing conclusion: the check informs and does not fail a build.
     */
    public static function checkConclusion(int $blocking, int $shouldFix, int $questions): string
    {
        return $blocking + $shouldFix + $questions === 0 ? 'success' : 'neutral';
    }
}
