<?php

namespace App\DataTransferObjects;

use App\Exceptions\InvalidDeepReviewResult;
use App\Support\ModelText;

final readonly class DeepReviewCandidate
{
    /**
     * @param  list<string>  $raisedBy
     */
    public function __construct(
        public string $source,
        public ?int $fastFinding,
        public array $raisedBy,
        public string $file,
        public int $line,
        public string $severity,
        public string $category,
        public string $claim,
        public string $failureScenario,
        public string $outcome,
        public string $evidence,
        public ?string $proofCommand,
        public ?string $proofOutput,
        public ?string $proofScriptPath,
        public ?string $proofScript,
        public ?string $suggestion,
        public ?string $question,
    ) {}

    public const array OUTCOMES = ['reproduced', 'traced', 'refuted', 'unproven'];

    private const array SEVERITIES = ['must_fix', 'should_fix', 'consider'];

    private const array CATEGORIES = ['Correctness', 'Security', 'Data', 'Compatibility', 'Tests', 'Performance', 'Conventions', 'Ticket Alignment'];

    private const int MAX_PROOF_OUTPUT = 4000;

    private const int MAX_PROOF_SCRIPT = 20000;

    /**
     * @param  array<string, mixed>  $raw
     *
     * @throws InvalidDeepReviewResult
     */
    public static function fromArray(array $raw, int $index): self
    {
        $source = $raw['source'] ?? null;
        if (! in_array($source, ['specialist', 'fast'], true)) {
            throw new InvalidDeepReviewResult("Candidate {$index}: unknown source.");
        }

        $fastFinding = null;
        if ($source === 'fast') {
            $fastFinding = self::integer($raw['fast_finding'] ?? null);
            if ($fastFinding === null) {
                throw new InvalidDeepReviewResult("Candidate {$index}: a fast candidate needs an integer fast_finding.");
            }
        }

        $severity = $raw['severity'] ?? null;
        if (! in_array($severity, self::SEVERITIES, true)) {
            throw new InvalidDeepReviewResult("Candidate {$index}: unknown severity.");
        }

        $outcome = $raw['outcome'] ?? null;
        if (! in_array($outcome, self::OUTCOMES, true)) {
            throw new InvalidDeepReviewResult("Candidate {$index}: unknown outcome.");
        }

        $file = self::text($raw['file'] ?? null);
        if ($file === null) {
            throw new InvalidDeepReviewResult("Candidate {$index}: file must be a non-empty string.");
        }

        $segments = explode('/', str_replace('\\', '/', $file));
        if (preg_match('/[\x00-\x1F\x7F`]/', $file) === 1 || str_starts_with($file, '/') || in_array('..', $segments, true)) {
            throw new InvalidDeepReviewResult("Candidate {$index}: file must be a plain relative path.");
        }

        // The prompt lets a claim about a whole file go without a line. 0 stands for that, and one odd line never voids the other candidates.
        $rawLine = $raw['line'] ?? null;
        if (is_string($rawLine) && preg_match('/^\s*(\d+)\s*[-–]\s*\d+\s*$/u', $rawLine, $range) === 1) {
            $rawLine = $range[1];
        }
        $line = max(0, self::integer($rawLine) ?? 0);

        $claim = self::text($raw['claim'] ?? null);
        if ($claim === null) {
            throw new InvalidDeepReviewResult("Candidate {$index}: claim must be a non-empty string.");
        }

        $evidence = self::text($raw['evidence'] ?? null);
        if ($outcome === 'refuted' && $evidence === null) {
            throw new InvalidDeepReviewResult("Candidate {$index}: a refuted candidate needs evidence.");
        }

        $question = self::text($raw['question'] ?? null);
        if ($outcome === 'unproven' && $question === null) {
            throw new InvalidDeepReviewResult("Candidate {$index}: an unproven candidate needs a question.");
        }

        $proofCommand = self::text($raw['proof_command'] ?? null);
        $proofOutput = self::text($raw['proof_output'] ?? null);

        // A candidate is only as proven as its proof: it never posts as proven with an empty Proof block.
        if ($outcome === 'reproduced' && ($proofCommand === null || $proofOutput === null)) {
            $outcome = 'traced';
        }
        if ($outcome === 'traced' && $evidence === null) {
            $outcome = 'unproven';
            $question ??= 'Is this a real problem? ' . $claim;
        }

        $category = $raw['category'] ?? null;
        $proofScript = is_array($raw['proof_script'] ?? null) ? $raw['proof_script'] : [];
        $raisedBy = is_array($raw['raised_by'] ?? null) ? $raw['raised_by'] : [];

        return new self(
            source: $source,
            fastFinding: $fastFinding,
            raisedBy: array_values(array_filter($raisedBy, is_string(...))),
            file: $file,
            line: $line,
            severity: $severity,
            category: in_array($category, self::CATEGORIES, true) ? $category : 'Correctness',
            claim: $claim,
            failureScenario: self::text($raw['failure_scenario'] ?? null) ?? '',
            outcome: $outcome,
            evidence: $evidence ?? '',
            proofCommand: $proofCommand,
            proofOutput: self::cut($proofOutput, self::MAX_PROOF_OUTPUT),
            proofScriptPath: self::text($proofScript['path'] ?? null),
            proofScript: self::cut(self::text($proofScript['content'] ?? null), self::MAX_PROOF_SCRIPT),
            suggestion: self::suggestion($raw['suggestion'] ?? null),
            question: $question,
        );
    }

    private static function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && preg_match('/^\s*-?\d+\s*$/', $value) === 1 ? (int) $value : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * A suggestion is kept only as exactly one ```original block followed by
     * one ```suggestion block, the form `ReviewSuggestion` resolves. Anything
     * else, including prose around the fences, becomes null.
     */
    private static function suggestion(mixed $value): ?string
    {
        $text = self::text($value);
        if ($text === null) {
            return null;
        }

        $text = trim(ModelText::clean($text));
        // A content line may not open or close a fence: up to three spaces of indentation still count as a fence line.
        $content = '(?:(?! {0,3}(?:`{3,}|~{3,}))[^\n]*\n)*';
        $isPair = preg_match('/\A```original[ \t]*\n' . $content . '```[ \t]*\n(?:[ \t]*\n)*```suggestion[ \t]*\n' . $content . '```\z/', $text) === 1;

        return $isPair ? $text : null;
    }

    private static function cut(?string $value, int $limit): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $limit);
    }

    public function isSerious(): bool
    {
        return in_array($this->severity, ['must_fix', 'should_fix'], true);
    }

    public function raisedCount(): int
    {
        return count($this->raisedBy);
    }
}
