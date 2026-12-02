<?php

namespace App\DataTransferObjects;

use App\Models\ClaudeAccount;
use App\Models\TaskAttachment;
use App\Models\YakTask;

final readonly class AgentRunRequest
{
    /**
     * @param  array<int, TaskAttachment>  $attachments  Files the person attached to the message this run answers
     * @param  array<string, array{description: string, prompt: string, model: string, tools: list<string>, maxTurns: int}>  $agents  Claude Agent SDK subagent definitions, keyed by agent name
     */
    public function __construct(
        public string $prompt,
        public string $systemPrompt,
        public string $containerName,
        public int $timeoutSeconds,
        public float $maxBudgetUsd,
        public int $maxTurns,
        public string $model,
        public ?string $resumeSessionId = null,
        public ?string $mcpConfigPath = null,
        public ?YakTask $task = null,
        public array $attachments = [],
        public ?ClaudeAccount $account = null,
        public ?string $effort = null,
        public array $agents = [],
    ) {}

    public function isResume(): bool
    {
        return $this->resumeSessionId !== null && $this->resumeSessionId !== '';
    }

    /**
     * Copy of this request with the resume session stripped, for retrying
     * a run whose `--resume` failed because the transcript is gone.
     */
    public function withoutResume(?string $prompt = null): self
    {
        return new self(
            prompt: $prompt ?? $this->prompt,
            systemPrompt: $this->systemPrompt,
            containerName: $this->containerName,
            timeoutSeconds: $this->timeoutSeconds,
            maxBudgetUsd: $this->maxBudgetUsd,
            maxTurns: $this->maxTurns,
            model: $this->model,
            effort: $this->effort,
            resumeSessionId: null,
            mcpConfigPath: $this->mcpConfigPath,
            task: $this->task,
            attachments: $this->attachments,
            account: $this->account,
            agents: $this->agents,
        );
    }

    /**
     * Copy of this request with a different prompt and no attachments,
     * once the attachments have been staged and described in the prompt.
     */
    public function withStagedAttachments(string $prompt): self
    {
        return new self(
            prompt: $prompt,
            systemPrompt: $this->systemPrompt,
            containerName: $this->containerName,
            timeoutSeconds: $this->timeoutSeconds,
            maxBudgetUsd: $this->maxBudgetUsd,
            maxTurns: $this->maxTurns,
            model: $this->model,
            effort: $this->effort,
            resumeSessionId: $this->resumeSessionId,
            mcpConfigPath: $this->mcpConfigPath,
            task: $this->task,
            account: $this->account,
            agents: $this->agents,
        );
    }
}
