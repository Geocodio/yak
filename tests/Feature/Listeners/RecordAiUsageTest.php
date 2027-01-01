<?php

use App\Ai\Agents\PersonalityAgent;
use App\Listeners\RecordAiUsage;
use App\Models\AiUsage;
use App\Models\YakTask;
use App\Support\TaskContext;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;

function makeAgentPromptedEvent(?YakTask $task = null, string $model = 'claude-haiku-4-5-20251001'): AgentPrompted
{
    $agent = new PersonalityAgent('acknowledgment', 'hi');
    $provider = Mockery::mock(TextProvider::class);

    $prompt = new AgentPrompt(
        agent: $agent,
        prompt: 'Generate the notification message.',
        attachments: new Collection,
        provider: $provider,
        model: $model,
    );

    $usage = new TextUsage(
        inputTokens: 1000,
        outputTokens: 500,
    );

    $response = new AgentResponse(
        invocationId: 'inv_test_123',
        text: 'On it!',
        usage: $usage,
        meta: new Meta(provider: 'anthropic', model: $model),
    );

    return new AgentPrompted('inv_test_123', $prompt, $response);
}

afterEach(function () {
    TaskContext::clear();
});

it('records one row for a prompt event, with the task, the tokens and the cost', function () {
    $task = YakTask::factory()->create();
    TaskContext::set($task);

    event(makeAgentPromptedEvent());

    expect(AiUsage::query()->count())->toBe(1)
        ->and(AiUsage::query()->first())
        ->yak_task_id->toBe($task->id)
        ->model->toBe('claude-haiku-4-5-20251001')
        ->provider->toBe('anthropic')
        ->agent_class->toBe(PersonalityAgent::class)
        ->prompt_tokens->toBe(1000)
        ->completion_tokens->toBe(500)
        ->invocation_id->toBe('inv_test_123')
        // 1000 tokens in at $1 and 500 out at $5 per million.
        ->and((float) AiUsage::query()->value('cost_usd'))->toBe(0.0035);
});

it('records a call of an unknown model outside a task, without a cost', function () {
    app(RecordAiUsage::class)->handle(makeAgentPromptedEvent(model: 'claude-not-a-model'));

    $row = AiUsage::query()->sole();

    expect($row->yak_task_id)->toBeNull()
        ->and($row->model)->toBe('claude-not-a-model')
        ->and($row->prompt_tokens)->toBe(1000)
        ->and((float) $row->cost_usd)->toBe(0.0);
});
