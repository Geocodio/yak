<?php

namespace App\Models\Concerns;

use App\DataTransferObjects\ClarificationQuestion;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\ResearchFollowUpJob;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;

/**
 * Each time a run stops to ask, a round is appended to `clarification_rounds`:
 * the questions, the run's prose summary, and later the answers. The last
 * round is the current one. Answers stay "awaiting resume" until the resumed
 * run has received them, so a resume interrupted by a deploy gets them again.
 */
trait HasClarificationRounds
{
    /**
     * @return list<array{questions: list<array<string, mixed>>, summary: string, asked_at: string, answers: array<string, array{choices: list<string>, other: string|null}>|null, note: string|null, answered_by: string|null, answered_by_user_id?: int|null, answered_at: string|null, consumed_at: string|null, live?: bool, runner_question_id?: string, tool_use_id?: string|null, park_pending?: bool, declined_at?: string, recording_intent?: string|null}>
     */
    public function clarificationRounds(): array
    {
        return $this->clarification_rounds ?? [];
    }

    public function clarificationRoundCount(): int
    {
        return count($this->clarificationRounds());
    }

    /**
     * @param  list<ClarificationQuestion>  $questions
     * @param  array<string, mixed>  $extra  Keys merged into the round, such as the live question's runner id.
     */
    public function recordClarificationRound(array $questions, string $summary, array $extra = []): void
    {
        $rounds = $this->clarificationRounds();
        $rounds[] = [
            'questions' => array_map(fn (ClarificationQuestion $question): array => $question->toArray(), $questions),
            'summary' => $summary,
            'asked_at' => now()->toIso8601String(),
            'answers' => null,
            'note' => null,
            'answered_by' => null,
            'answered_at' => null,
            'consumed_at' => null,
            ...$extra,
        ];

        $this->update(['clarification_rounds' => $rounds]);
    }

    /**
     * The round Claude's AskUserQuestion tool opened and is still waiting on: the turn is running and
     * the runner holds the tool call open until the person answers.
     *
     * @return array<string, mixed>|null
     */
    public function liveClarificationRound(): ?array
    {
        $current = $this->clarificationRounds()[$this->clarificationRoundCount() - 1] ?? null;

        return $current !== null && ($current['live'] ?? false) === true && $current['answers'] === null ? $current : null;
    }

    /**
     * Whether a question waits on the person: a parked one, or a live one the running turn holds open.
     */
    public function hasOpenQuestion(): bool
    {
        if ($this->liveClarificationRound() !== null) {
            return $this->pendingClarificationQuestions() !== [];
        }

        $current = $this->clarificationRounds()[$this->clarificationRoundCount() - 1] ?? null;

        // A question Claude was told to stop waiting for stays visible until its turn ends and parks it.
        if ($current !== null && ($current['park_pending'] ?? false) === true) {
            return $this->pendingClarificationQuestions() !== [];
        }

        return $this->status === TaskStatus::AwaitingClarification && $this->pendingClarificationQuestions() !== [];
    }

    /**
     * Merges keys into the current round.
     *
     * @param  array<string, mixed>  $changes
     */
    public function updateCurrentClarificationRound(array $changes): void
    {
        $rounds = $this->clarificationRounds();
        $last = count($rounds) - 1;

        if ($last < 0) {
            return;
        }

        $rounds[$last] = [...$rounds[$last], ...$changes];
        $this->update(['clarification_rounds' => $rounds]);
    }

    /**
     * @return list<ClarificationQuestion>
     */
    public function pendingClarificationQuestions(): array
    {
        $current = $this->clarificationRounds()[$this->clarificationRoundCount() - 1] ?? null;

        if ($current === null || $current['answers'] !== null) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (array $question): ?ClarificationQuestion => ClarificationQuestion::fromArray($question),
            $current['questions'],
        )));
    }

    /**
     * @param  array<string, array{choices: list<string>, other: string|null}>  $answers
     */
    public function recordClarificationAnswers(array $answers, ?string $note, string $answeredBy, ?int $answeredByUserId = null, ?string $via = null): void
    {
        $rounds = $this->clarificationRounds();
        $last = count($rounds) - 1;

        if ($last < 0) {
            return;
        }

        $rounds[$last]['answers'] = $answers;
        $rounds[$last]['note'] = $note !== null && trim($note) !== '' ? trim($note) : null;
        $rounds[$last]['answered_by'] = $answeredBy;
        $rounds[$last]['answered_by_user_id'] = $answeredByUserId;
        $rounds[$last]['answered_at'] = now()->toIso8601String();

        // An answer from Slack or Linear, or one that Claude gave for the person, keeps where it came from in the turn that
        // resumes with it. The web page, the apps and the person's own local session are the person typing in Yak.
        if (! in_array($via, [null, 'thread', 'dashboard', 'app', 'mcp'], true)) {
            $rounds[$last]['answered_via'] = $via;
        }

        $this->update(['clarification_rounds' => $rounds]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function clarificationAnswersAwaitingResume(): ?array
    {
        $current = $this->clarificationRounds()[$this->clarificationRoundCount() - 1] ?? null;

        if ($current === null || $current['answers'] === null || $current['consumed_at'] !== null) {
            return null;
        }

        return $current;
    }

    public function markClarificationAnswersConsumed(): void
    {
        $rounds = $this->clarificationRounds();
        $last = count($rounds) - 1;

        if ($last < 0 || $rounds[$last]['answers'] === null || $rounds[$last]['consumed_at'] !== null) {
            return;
        }

        $rounds[$last]['consumed_at'] = now()->toIso8601String();
        $this->update(['clarification_rounds' => $rounds]);
    }

    /**
     * The job that runs this task, and so the one that resumes it after answers.
     *
     * @return class-string<RunYakJob|RunFollowUpJob|ResearchYakJob|ResearchFollowUpJob>
     */
    public function agentJobClass(): string
    {
        return $this->claimingJobClass() ?? RunFollowUpJob::class;
    }

    /**
     * Same as agentJobClass(), or null for a code follow-up, whose job does
     * not claim the task and so is not sent through AgentJobDispatcher. A
     * summon on a person's pull request runs as a follow-up from its first
     * task: RunYakJob would start a new branch instead of the pull request's.
     *
     * @return class-string<RunYakJob|ResearchYakJob|ResearchFollowUpJob>|null
     */
    public function claimingJobClass(): ?string
    {
        $isFollowUp = $this->parent_task_id !== null || $this->targets_external_pr;

        if ($this->mode === TaskMode::Research) {
            return $isFollowUp ? ResearchFollowUpJob::class : ResearchYakJob::class;
        }

        return $isFollowUp ? null : RunYakJob::class;
    }
}
