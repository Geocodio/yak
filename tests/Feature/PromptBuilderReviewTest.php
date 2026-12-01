<?php

use App\Enums\TaskMode;
use App\Models\YakTask;
use App\YakPromptBuilder;

it('renders the prior-findings section only when priorFindings is non-empty', function () {
    $task = YakTask::factory()->create(['mode' => TaskMode::Review]);

    $contextWithout = [
        'prNumber' => 50, 'prTitle' => 't', 'prBody' => 'b', 'prAuthor' => 'm',
        'baseBranch' => 'main', 'headBranch' => 'feat/x', 'diffSummary' => '',
        'reviewScope' => 'incremental', 'changedFiles' => ['app/Foo.php'],
        'repoAgentInstructions' => '', 'pathExcludes' => [], 'linearTicket' => null,
        'priorFindings' => [],
    ];

    $promptWithout = YakPromptBuilder::taskPrompt($task, $contextWithout);
    expect($promptWithout)->not->toContain('## Prior findings');

    $contextWith = array_merge($contextWithout, [
        'priorFindings' => [[
            'comment_id' => 42, 'file' => 'app/Foo.php', 'line' => 10,
            'severity' => 'must_fix', 'category' => 'Performance',
            'body' => 'Bug here.', 'file_changed_in_this_push' => true,
        ]],
    ]);

    $promptWith = YakPromptBuilder::taskPrompt($task, $contextWith);
    expect($promptWith)->toContain('## Prior findings (unresolved threads)')
        ->and($promptWith)->toContain('id=42')
        ->and($promptWith)->toContain('severity=must_fix')
        ->and($promptWith)->toContain('File changed in this push: yes')
        ->and($promptWith)->toContain('Bug here.');
});

it('tells the reviewer to ignore a ticket the PR only mentions in passing', function () {
    $task = YakTask::factory()->create(['mode' => TaskMode::Review]);

    $prompt = YakPromptBuilder::taskPrompt($task, [
        'prNumber' => 50, 'prTitle' => 't', 'prBody' => 'Takes ENG-123 or a Linear URL', 'prAuthor' => 'm',
        'baseBranch' => 'main', 'headBranch' => 'feat/x', 'diffSummary' => '',
        'reviewScope' => 'full', 'changedFiles' => ['app/Foo.php'],
        'repoAgentInstructions' => '', 'pathExcludes' => [], 'priorFindings' => [],
        'linearTicket' => ['identifier' => 'ENG-123', 'title' => 'Support dashes', 'description' => 'd', 'url' => 'u'],
    ]);

    expect($prompt)->toContain('Possibly related Linear ticket (ENG-123)')
        ->and($prompt)->toContain('Emit no **Ticket Alignment** findings');
});
