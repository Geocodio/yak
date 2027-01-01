<?php

use App\DataTransferObjects\AgentRunRequest;
use App\Models\ClaudeAccount;
use App\Models\TaskAttachment;
use App\Models\YakTask;

/** @param array<string, mixed> $overrides */
function fullAgentRunRequest(array $overrides = []): AgentRunRequest
{
    static $shared;
    $shared ??= ['task' => new YakTask, 'attachments' => [new TaskAttachment], 'account' => new ClaudeAccount, 'onStreamLine' => fn (array $line) => null];

    return new AgentRunRequest(...[
        'prompt' => 'do the thing',
        'systemPrompt' => 'system',
        'containerName' => 'task-1',
        'timeoutSeconds' => 600,
        'maxBudgetUsd' => 5.0,
        'maxTurns' => 300,
        'model' => 'opus',
        'resumeSessionId' => 'sess-abc',
        'mcpConfigPath' => '/home/yak/mcp-config.json',
        'effort' => 'high',
        'agents' => ['scout' => ['description' => 'd', 'prompt' => 'p', 'model' => 'haiku', 'tools' => [], 'maxTurns' => 3]],
        ...$shared,
        ...$overrides,
    ]);
}

it('resumes only with a session id', function (?string $sessionId, bool $isResume) {
    expect(fullAgentRunRequest(['resumeSessionId' => $sessionId])->isResume())->toBe($isResume);
})->with([[null, false], ['', false], ['sess_abc', true]]);

it('drops only the resume session for a fresh retry, with a new prompt when one is given', function () {
    $request = fullAgentRunRequest();

    expect($request->withoutResume())->toEqual(fullAgentRunRequest(['resumeSessionId' => null]))
        ->and($request->withoutResume('again'))->toEqual(fullAgentRunRequest(['resumeSessionId' => null, 'prompt' => 'again']))
        ->and($request->resumeSessionId)->toBe('sess-abc');
});

it('drops only the attachments once they are staged in a new prompt', function () {
    expect(fullAgentRunRequest()->withStagedAttachments('see the files'))->toEqual(fullAgentRunRequest(['prompt' => 'see the files', 'attachments' => []]));
});
