<?php

namespace Tests\Support;

use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunRequest;
use App\DataTransferObjects\AgentRunResult;
use RuntimeException;

class FakeAgentRunner implements AgentRunner
{
    /** @var array<int, AgentRunRequest> */
    public array $calls = [];

    /** @var array<int, AgentRunResult|\Throwable> */
    private array $queue = [];

    /** @var array<int, list<array<string, mixed>>> */
    private array $streamLines = [];

    /**
     * @param  list<array<string, mixed>>  $streamLines  Lines handed to the request's stream observer before the result returns
     */
    public function queueResult(AgentRunResult $result, array $streamLines = []): self
    {
        $this->streamLines[] = $streamLines;
        $this->queue[] = $result;

        return $this;
    }

    public function queueException(\Throwable $exception): self
    {
        $this->streamLines[] = [];
        $this->queue[] = $exception;

        return $this;
    }

    public function run(AgentRunRequest $request): AgentRunResult
    {
        $this->calls[] = $request;

        if ($this->queue === []) {
            throw new RuntimeException('FakeAgentRunner has no queued result. Call queueResult() before run().');
        }

        $next = array_shift($this->queue);

        foreach (array_shift($this->streamLines) ?? [] as $line) {
            $request->onStreamLine?->__invoke($line);
        }

        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    public function lastCall(): ?AgentRunRequest
    {
        return $this->calls === [] ? null : $this->calls[array_key_last($this->calls)];
    }
}
