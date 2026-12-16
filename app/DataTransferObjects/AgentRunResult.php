<?php

namespace App\DataTransferObjects;

final readonly class AgentRunResult
{
    private const string USAGE_LIMIT_SUBTYPE = 'usage_limit';

    /**
     * @param  list<ClarificationQuestion>  $clarificationQuestions
     * @param  array{why: string, next: string}|null  $ciDiagnosis
     */
    public function __construct(
        public string $sessionId,
        public string $resultSummary,
        public float $costUsd,
        public int $numTurns,
        public int $durationMs,
        public bool $isError,
        public string $rawOutput,
        public ?string $errorSubtype = null,
        public string $stderr = '',
        public ?RunUsage $usage = null,
        public ?RunStats $stats = null,
        public int $permissionDenials = 0,
        public bool $synthesized = false,
        public bool $staleSessionRetry = false,
        public bool $wrongRepository = false,
        public ?string $wrongRepositoryReason = null,
        public ?string $suggestedRepository = null,
        public array $clarificationQuestions = [],
        public ?array $ciDiagnosis = null,
        public ?TaskStop $classifiedStop = null,
    ) {}

    public function needsClarification(): bool
    {
        return $this->clarificationQuestions !== [];
    }

    public function withStderr(string $stderr): self
    {
        return $this->copy(['stderr' => $stderr]);
    }

    public function withStats(RunStats $stats): self
    {
        return $this->copy(['stats' => $stats]);
    }

    public function withResultSummary(string $resultSummary): self
    {
        return $this->copy(['resultSummary' => $resultSummary]);
    }

    /**
     * Marks a result produced by a non-resumed re-run after a stale session.
     */
    public function withStaleSessionRetry(): self
    {
        return $this->copy(['staleSessionRetry' => true]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function copy(array $overrides): self
    {
        /** @var array<string, mixed> $values */
        $values = array_merge(get_object_vars($this), $overrides);

        return new self(...$values);
    }

    /**
     * True when the CLI refused to `--resume` because the transcript for
     * the requested session ID is not present in the sandbox — the session
     * is stale, not the task itself. Callers can retry without resume.
     */
    public function isStaleSessionResume(): bool
    {
        return $this->isError
            && (str_contains($this->stderr, 'No conversation found with session ID')
                || str_contains($this->resultSummary, 'No conversation found with session ID'));
    }

    public static function failure(string $reason, string $rawOutput): self
    {
        return new self(
            sessionId: '',
            resultSummary: $reason,
            costUsd: 0.0,
            numTurns: 0,
            durationMs: 0,
            isError: true,
            rawOutput: $rawOutput,
        );
    }

    /**
     * The unattended Claude account hit its usage limit, so the run never started. This is an account
     * condition the usage page and the account owner already see, not a fault of Yak.
     */
    public static function usageLimit(?\DateTimeInterface $resetsAt): self
    {
        $when = $resetsAt === null ? '' : '; it resets at ' . $resetsAt->format('Y-m-d H:i') . ' UTC';

        return new self(
            sessionId: '',
            resultSummary: "The Claude account has reached its usage limit{$when}",
            costUsd: 0.0,
            numTurns: 0,
            durationMs: 0,
            isError: true,
            rawOutput: '{}',
            errorSubtype: self::USAGE_LIMIT_SUBTYPE,
        );
    }

    public function isUsageLimit(): bool
    {
        return $this->isError && $this->errorSubtype === self::USAGE_LIMIT_SUBTYPE;
    }

    /**
     * A turn whose runner kept dying: the stop and category Yak worked out from the sandbox and the runner's own errors.
     */
    public static function classifiedFailure(TaskStop $stop, string $category): self
    {
        return new self(
            sessionId: '',
            resultSummary: $stop->detail,
            costUsd: 0.0,
            numTurns: 0,
            durationMs: 0,
            isError: true,
            rawOutput: '{}',
            errorSubtype: $category,
            classifiedStop: $stop,
        );
    }

    /**
     * Human-readable failure reason for Task `error_log` and source-channel
     * notifications. Prefers Claude's own result text when non-empty; falls
     * back to a message shaped by `errorSubtype`, number of turns, cost,
     * and per-task budget — so instead of "Agent returned an error or
     * malformed output" we say "Hit per-task budget cap ($5.03 / $5.00
     * after 84 turns)" or "Hit max turns limit (300 turns, $3.21)".
     */
    public function failureMessage(): string
    {
        if ($this->resultSummary !== '') {
            return $this->resultSummary;
        }

        $stderrSuffix = trim($this->stderr) !== ''
            ? ' — ' . substr(trim($this->stderr), 0, 500)
            : '';

        $maxBudget = (float) config('yak.max_budget_per_task', 5);
        $cost = sprintf('%.2f', $this->costUsd);
        $budget = sprintf('%.2f', $maxBudget);

        // Claude's SDK reports subtype=error_during_execution both for hard
        // SDK failures AND for budget exhaustion (the CLI wraps the cap
        // check in a throw). Distinguish by checking cost vs cap.
        if ($this->isBudgetCap()) {
            return "Hit per-task budget cap (\${$cost} / \${$budget} after {$this->numTurns} turns)";
        }

        return match ($this->errorSubtype) {
            'error_max_turns' => "Hit max turns limit ({$this->numTurns} turns, \${$cost})",
            'error_during_execution' => "Agent error during execution after {$this->numTurns} turns (cost \${$cost}){$stderrSuffix}",
            default => "Agent returned an error after {$this->numTurns} turns (cost \${$cost}){$stderrSuffix}",
        };
    }

    /**
     * The SDK reports budget exhaustion as error_during_execution, so a
     * cost at the per-task cap tells the two apart.
     */
    private function isBudgetCap(): bool
    {
        $maxBudget = (float) config('yak.max_budget_per_task', 5);

        return $this->errorSubtype === 'error_during_execution' && $this->costUsd >= $maxBudget * 0.99;
    }

    /**
     * The plain-words stop shown to the person who started the task.
     */
    public function stop(): TaskStop
    {
        if ($this->classifiedStop !== null) {
            return $this->classifiedStop;
        }

        if ($this->resultSummary === '' && ($this->isBudgetCap() || $this->errorSubtype === 'error_max_turns')) {
            return TaskStop::sizeLimit($this->failureMessage());
        }

        return TaskStop::yakSideProblem($this->failureMessage());
    }

    /**
     * Failure category for the run row and the failure-taxonomy chart:
     * the CLI subtype when it gave one, otherwise a stable label derived
     * from the same heuristics failureMessage() uses.
     */
    public function failureCategory(): ?string
    {
        if (! $this->isError) {
            return null;
        }

        if ($this->isBudgetCap()) {
            return 'budget_cap';
        }

        if ($this->isStaleSessionResume()) {
            return 'stale_session';
        }

        return $this->errorSubtype ?? 'agent_error';
    }
}
