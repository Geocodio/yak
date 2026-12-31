<?php

use App\Ai\Agents\PullRequestTitleWriter;
use App\Ai\Agents\TaskDescriptionSummarizer;
use App\Ai\Agents\TaskIntentClassifier;
use App\Enums\TaskMode;
use App\Facades\Prompts;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\PullRequestTitle;
use App\Services\TaskDescriptionSummary;
use App\Services\TaskIntentClassification;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    config([
        'yak.pr_title_writer.enabled' => true,
        'yak.description_summarizer.enabled' => true,
        'yak.intent_classifier.enabled' => true,
    ]);
});

it('cleans, cuts or refuses the title that the model writes', function (): void {
    $task = YakTask::factory()->create(['repo' => Repository::factory()->create()->slug]);
    PullRequestTitleWriter::fake(['  "Reject duplicate entries"  ', str_repeat('a', 120), '   ', "Here is your title:\nFix the bug", 'None']);

    $titles = array_map(fn (): ?string => app(PullRequestTitle::class)->generate($task), range(1, 5));

    expect($titles)->toBe(['Reject duplicate entries', str_repeat('a', 67) . '...', null, null, null]);
});

it('keeps the request of a task in a public repository out of the title prompt', function (): void {
    $public = Repository::factory()->public()->create()->slug;
    PullRequestTitleWriter::fake(['A title']);

    $silent = YakTask::factory()->create(['repo' => $public, 'description' => 'Internal wording']);
    expect(app(PullRequestTitle::class)->generate($silent))->toBeNull();
    PullRequestTitleWriter::assertNeverPrompted();

    $reported = YakTask::factory()->create(['repo' => $public, 'description' => 'Internal wording', 'result_summary' => 'Rejects duplicates.']);
    expect(app(PullRequestTitle::class)->generate($reported))->toBe('A title');
    PullRequestTitleWriter::assertPrompted(fn ($prompt): bool => $prompt->contains('Rejects duplicates.') && ! $prompt->contains('Internal wording'));
});

it('titles a branch from its commit subjects', function (): void {
    PullRequestTitleWriter::fake(['Add the export']);
    $titles = app(PullRequestTitle::class);

    expect($titles->fromCommits([]))->toBeNull()
        ->and($titles->fromCommits(['Add CSV', 'Add button']))->toBe('Add the export');
    PullRequestTitleWriter::assertPrompted(fn ($prompt): bool => $prompt->contains("- Add CSV\n- Add button"));
});

it('gives no title and no summary, and logs why, when the model fails', function (): void {
    $task = YakTask::factory()->create(['repo' => Repository::factory()->create()->slug]);
    $down = function (): void {
        throw new RuntimeException('provider down');
    };
    PullRequestTitleWriter::fake($down);
    TaskDescriptionSummarizer::fake($down);
    $logged = [];
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('warning')->andReturnUsing(function (string $message, array $context) use (&$logged): void {
        $logged[] = [$message, $context['error']];
    });

    expect(app(PullRequestTitle::class)->generate($task))->toBeNull()
        ->and(app(TaskDescriptionSummary::class)->generate('a description'))->toBeNull()
        ->and($logged)->toBe([['PR title generation failed', 'provider down'], ['Description summary failed', 'provider down']]);
});

it('cuts a summary at 500 characters and drops an empty one', function (): void {
    TaskDescriptionSummarizer::fake([str_repeat('a', 600), '   ']);
    $summaries = app(TaskDescriptionSummary::class);

    expect($summaries->generate('long'))->toBe(str_repeat('a', 500))
        ->and($summaries->generate('other'))->toBeNull();
});

it('reads research or fix from one word and takes the caller\'s answer for a doubt', function (): void {
    TaskIntentClassifier::fake(['research', "  RESEARCH\n", 'fix', 'I think it is a fix.', 'I think it is a fix.']);
    $classify = fn (TaskMode ...$unsure): TaskMode => app(TaskIntentClassification::class)->classify('and for refunds?', ...$unsure);

    expect([$classify(), $classify(), $classify(TaskMode::Research), $classify(), $classify(TaskMode::Research)])
        ->toBe([TaskMode::Research, TaskMode::Research, TaskMode::Fix, TaskMode::Fix, TaskMode::Research]);

    TaskIntentClassifier::fake(function (): void {
        throw new RuntimeException('provider down');
    });
    expect([$classify(), $classify(TaskMode::Research)])->toBe([TaskMode::Fix, TaskMode::Research]);
});

it('asks no model when a writer is turned off', function (): void {
    config([
        'yak.pr_title_writer.enabled' => false,
        'yak.description_summarizer.enabled' => false,
        'yak.intent_classifier.enabled' => false,
    ]);
    PullRequestTitleWriter::fake()->preventStrayPrompts();
    TaskDescriptionSummarizer::fake()->preventStrayPrompts();
    TaskIntentClassifier::fake()->preventStrayPrompts();
    $classifier = app(TaskIntentClassification::class);
    // A task that would get a title, so only the switch can refuse it.
    $task = YakTask::factory()->create(['repo' => Repository::factory()->create()->slug]);

    expect(app(PullRequestTitle::class)->generate($task))->toBeNull()
        ->and(app(PullRequestTitle::class)->fromCommits(['Add CSV']))->toBeNull()
        ->and(app(TaskDescriptionSummary::class)->generate('anything'))->toBeNull()
        ->and($classifier->classify('anything'))->toBe(TaskMode::Fix)
        ->and($classifier->classify('anything', TaskMode::Research))->toBe(TaskMode::Research);
    PullRequestTitleWriter::assertNeverPrompted();
    TaskDescriptionSummarizer::assertNeverPrompted();
    TaskIntentClassifier::assertNeverPrompted();
});

it('tells the classifier that tool actions are research and documentation changes are a fix', function (): void {
    expect(Prompts::render('agents-task-intent'))
        ->toContain('do something in a tool without changing code')
        ->toContain('"File a ticket for X" → `research`')
        ->toContain('"Fix the export bug and file a ticket for the docs" → `fix`')
        ->toContain('mark an error as resolved in the error tracker')
        ->toContain('"Resolve the timeout error on batch export" → `fix`')
        ->toContain('or a documentation change (a new docs page')
        ->toContain('"Add the new SDK to the integrations section of the docs" → `fix`')
        ->toContain('"Review the API docs and tell me what is outdated" → `research`')
        ->not->toContain('resolve an error,')
        ->not->toContain('or documentation review');
});
