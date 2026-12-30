<?php

use App\Models\Prompt;
use App\YakPromptBuilder;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

it('puts every planning rule into the system prompt once, also into a customised one', function () {
    $rules = [
        'Do the work in this thread, also when it touches more than one repository',
        'Call propose_plan only when the work is better done side by side by two or more sub-threads',
        'Never merge their branches into yours',
        'Set wait_for_approval to true only when the person asked to see the plan first',
        'end with one short summary for a person who was away',
        'When the work has more than three steps, keep a list with update_steps',
        'Send each update in the same message as your other tool calls',
        'write one sentence of text that says what the group is for',
        'Use the question tool (AskUserQuestion) for every question to a person',
        'list every one of them first, numbered, one line each',
        'Never draw with text characters in a question',
        'call set_checklist only if there is more than one pull request',
        'call set_remaining_work with one short line that names it',
        'call offer_choice',
        'use find_threads and read_thread',
    ];
    [$thread, $task] = threadWithTask();
    $shipped = YakPromptBuilder::threadSystemPrompt($task, $thread);
    Prompt::updateOrCreate(['slug' => 'system'], ['content' => 'Custom rules for {{ $taskId }}', 'is_customized' => true]);
    $customised = YakPromptBuilder::threadSystemPrompt($task, $thread);

    $counts = fn (string $prompt): array => array_combine($rules, array_map(fn (string $rule): int => substr_count($prompt, $rule), $rules));

    expect($customised)->toContain('Custom rules for')
        ->and($counts($shipped))->toBe(array_fill_keys($rules, 1))
        ->and($counts($customised))->toBe(array_fill_keys($rules, 1));
});
