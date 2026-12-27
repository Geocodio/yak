<?php

use App\Models\Prompt;
use App\YakPromptBuilder;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

$rules = [
    'the thread does the work itself' => 'Do the work in this thread, also when it touches more than one repository',
    'a plan only for work side by side' => 'Call propose_plan only when the work is better done side by side by two or more sub-threads',
    'no merges of part branches' => 'Never merge their branches into yours',
    'a plan waits only when the person asked to see it' => 'Set wait_for_approval to true only when the person asked to see the plan first',
    'a short summary at the end of a plan' => 'end with one short summary for a person who was away',
    'steps for work with more than three steps' => 'When the work has more than three steps, keep a list with update_steps',
    'steps cost no extra turn' => 'Send each update in the same message as your other tool calls',
    'one sentence of text before groups of steps' => 'write one sentence of text that says what the group is for',
    'the question tool for every question' => 'Use the question tool (AskUserQuestion) for every question to a person',
    'findings come before the question about them' => 'list every one of them first, numbered, one line each',
    'real pictures in questions' => 'Never draw with text characters in a question',
    'a checklist only when there is something to check' => 'call set_checklist only if there is more than one pull request',
    'work after the pull requests keeps the thread open' => 'call set_remaining_work with one short line that names it',
    'offer_choice for two designs' => 'call offer_choice',
    'find_threads for earlier work' => 'use find_threads and read_thread',
];

it('puts every planning rule into the final system prompt once', function (string $rule) {
    [$thread, $task] = threadWithTask();
    $prompt = YakPromptBuilder::threadSystemPrompt($task, $thread);

    expect(substr_count($prompt, $rule))->toBe(1);
})->with(array_values($rules));

it('keeps every planning rule in a customised system prompt', function (string $rule) {
    [$thread, $task] = threadWithTask();
    Prompt::updateOrCreate(['slug' => 'system'], ['content' => 'Custom rules for {{ $taskId }}', 'is_customized' => true]);
    $prompt = YakPromptBuilder::threadSystemPrompt($task, $thread);

    expect($prompt)->toContain('Custom rules for')->and(substr_count($prompt, $rule))->toBe(1);
})->with(array_values($rules));
