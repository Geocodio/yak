<?php

use App\Enums\TaskMode;
use App\Models\Prompt;
use App\Models\User;
use App\Models\YakTask;
use App\Prompts\PromptDefinitions;
use App\Prompts\PromptFixtures;
use App\Services\PromptResolver;
use App\YakPromptBuilder;

it('gives the reviewer the unresolved findings and tells it to ignore a ticket the pull request only mentions', function () {
    $task = YakTask::factory()->make(['mode' => TaskMode::Review]);
    $context = [
        'prNumber' => 50, 'prTitle' => 't', 'prBody' => 'Takes ENG-123', 'prAuthor' => 'm',
        'baseBranch' => 'main', 'headBranch' => 'feat/x', 'diffSummary' => '',
        'reviewScope' => 'incremental', 'changedFiles' => ['app/Foo.php'],
        'repoAgentInstructions' => '', 'pathExcludes' => [], 'linearTicket' => null, 'priorFindings' => [],
    ];

    expect(YakPromptBuilder::taskPrompt($task, $context))->not->toContain('## Prior findings');

    $prompt = YakPromptBuilder::taskPrompt($task, [
        ...$context,
        'linearTicket' => ['identifier' => 'ENG-123', 'title' => 'Support dashes', 'description' => 'd', 'url' => 'u'],
        'priorFindings' => [['comment_id' => 42, 'file' => 'app/Foo.php', 'line' => 10, 'severity' => 'must_fix', 'category' => 'Performance', 'body' => 'Bug here.', 'file_changed_in_this_push' => true]],
    ]);

    expect($prompt)->toContain('## Prior findings (unresolved threads)')
        ->toContain('id=42')
        ->toContain('severity=must_fix')
        ->toContain('File changed in this push: yes')
        ->toContain('Bug here.')
        ->toContain('Possibly related Linear ticket (ENG-123)')
        ->toContain('Emit no **Ticket Alignment** findings');
});

it('registers the pull request check prompt and renders it from its fixture', function () {
    expect(PromptDefinitions::for('tasks-review'))->view->toBe('prompts.tasks.review')->label->toBe('Pull request check')
        ->and(PromptDefinitions::for('tasks-review')['variables'])->toContain('prNumber', 'prTitle', 'pathExcludes', 'linearTicket')
        ->and(app(PromptResolver::class)->render('tasks-review', PromptFixtures::firstData('tasks-review')))->toContain('PR');
});

it('saves and resets the repository concerns prompt through the versioned editor', function () {
    $resolver = app(PromptResolver::class);
    expect($resolver->render('tasks-risk-profile'))->toContain('critical concerns')
        ->toContain('always_human')
        ->toContain('If `.yak/risk-profile.yml` exists in the checkout with `version: 2`, start from its concerns');

    $this->actingAs(User::factory()->create());
    $this->put(route('prompts.update', 'tasks-risk-profile'), ['content' => 'Custom concerns prompt.'])->assertSessionHas('success');

    expect(Prompt::where('slug', 'tasks-risk-profile')->firstOrFail()->versions()->count())->toBe(2)
        ->and($resolver->render('tasks-risk-profile'))->toBe('Custom concerns prompt.');

    $this->delete(route('prompts.reset', 'tasks-risk-profile'))->assertSessionHas('success');

    expect($resolver->render('tasks-risk-profile'))->toContain('critical concerns');
});
