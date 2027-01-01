<?php

use App\Services\SessionStore\SessionStore;
use App\Services\Teleport\LocalTurns;

it('groups a transcript into turns with their tool steps', function () {
    $lines = [
        ['type' => 'summary', 'summary' => 'ignored'],
        ['type' => 'user', 'isMeta' => true, 'message' => ['content' => 'meta caveat']],
        ['type' => 'user', 'timestamp' => '2026-11-13T16:12:00Z', 'message' => ['content' => 'Find the **duplicate** plan']],
        ['type' => 'assistant', 'message' => ['model' => 'claude-sonnet-5-5', 'content' => [
            ['type' => 'thinking', 'thinking' => 'hmm'],
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'Bash', 'input' => ['command' => 'grep Unlimited -r app']],
            ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'Read', 'input' => ['file_path' => 'app/Plan.php']],
            ['type' => 'tool_use', 'id' => 'toolu_3', 'name' => 'Task', 'input' => ['description' => 'Explore pricing', 'subagent_type' => 'Explore']],
        ]]],
        ['type' => 'user', 'message' => ['content' => [
            ['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => 'found with key sk-ant-abcdefgh12345678'],
            ['type' => 'tool_result', 'tool_use_id' => 'toolu_2', 'is_error' => true, 'content' => [['type' => 'text', 'text' => 'No such file']]],
        ]]],
        ['type' => 'assistant', 'isSidechain' => true, 'message' => ['content' => [['type' => 'text', 'text' => 'subagent chatter']]]],
        ['type' => 'assistant', 'message' => ['model' => 'claude-sonnet-5-5', 'content' => [['type' => 'text', 'text' => 'It is `PlanCatalog`.']]]],
        ['type' => 'user', 'timestamp' => '2026-11-14T09:00:00Z', 'message' => ['content' => [['type' => 'text', 'text' => 'Fix it']]]],
    ];
    $parser = new LocalTurns(Mockery::mock(SessionStore::class));

    $turns = $parser->parse(implode("\n", array_map('json_encode', $lines)) . "\n");

    expect($turns)->toHaveCount(2)
        ->and($turns[0]['html'])->toBe("<p>Find the <strong>duplicate</strong> plan</p>\n")
        ->and($turns[0]['items'])->toHaveCount(2)
        ->and($turns[0]['items'][0]['kind'])->toBe('tools')
        ->and($turns[0]['items'][0]['steps'])->toHaveCount(3)
        ->and($turns[0]['items'][0]['steps'][0]['category'])->toBe('command')
        ->and($turns[0]['items'][0]['steps'][0]['content']['output'])->toBe('found with key [redacted]')
        ->and($turns[0]['items'][0]['steps'][1]['failed'])->toBeTrue()
        ->and($turns[0]['items'][0]['steps'][2]['label'])->toBe('Agent: Explore pricing')
        ->and($turns[0]['items'][1]['kind'])->toBe('text')
        ->and($turns[0]['items'][1]['html'])->toBe("<p>It is <code>PlanCatalog</code>.</p>\n")
        ->and($turns[1]['text'])->toBe('Fix it');
});
