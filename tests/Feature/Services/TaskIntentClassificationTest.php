<?php

use App\Ai\Agents\TaskIntentClassifier;
use App\Enums\TaskMode;
use App\Facades\Prompts;
use App\Services\TaskIntentClassification;

beforeEach(function () {
    config(['yak.intent_classifier.enabled' => true]);
});

it('returns Research when the agent responds "research"', function () {
    TaskIntentClassifier::fake(['research']);

    $mode = app(TaskIntentClassification::class)->classify('What does this middleware do?');

    expect($mode)->toBe(TaskMode::Research);
});

it('returns Fix when the agent responds "fix"', function () {
    TaskIntentClassifier::fake(['fix']);

    $mode = app(TaskIntentClassification::class)->classify('Fix the broken export job');

    expect($mode)->toBe(TaskMode::Fix);
});

it('normalises whitespace and case', function () {
    TaskIntentClassifier::fake(["  RESEARCH\n"]);

    $mode = app(TaskIntentClassification::class)->classify('explain caching');

    expect($mode)->toBe(TaskMode::Research);
});

it('falls back to Fix on malformed output', function () {
    TaskIntentClassifier::fake(['I think it is a fix.']);

    $mode = app(TaskIntentClassification::class)->classify('ambiguous request');

    expect($mode)->toBe(TaskMode::Fix);
});

it('falls back to Fix on agent exception', function () {
    TaskIntentClassifier::fake(function () {
        throw new RuntimeException('provider down');
    });

    $mode = app(TaskIntentClassification::class)->classify('whatever');

    expect($mode)->toBe(TaskMode::Fix);
});

it('gives the answer the caller chose for a doubt', function (bool $isEnabled, Closure|array $answers) {
    config(['yak.intent_classifier.enabled' => $isEnabled]);
    TaskIntentClassifier::fake($answers);

    expect(app(TaskIntentClassification::class)->classify('and for refunds?', TaskMode::Research))->toBe(TaskMode::Research);
})->with([
    'off' => [false, []],
    'another word' => [true, ['I think it is a fix.']],
    'a failure' => [true, fn () => fn () => throw new RuntimeException('provider down')],
]);

it('returns Fix without calling the agent when disabled', function () {
    config(['yak.intent_classifier.enabled' => false]);
    TaskIntentClassifier::fake()->preventStrayPrompts();

    $mode = app(TaskIntentClassification::class)->classify('anything');

    expect($mode)->toBe(TaskMode::Fix);
});

it('describes tool actions as research in the classifier prompt', function () {
    expect(Prompts::render('agents-task-intent'))
        ->toContain('do something in a tool without changing code')
        ->toContain('"File a ticket for X" → `research`')
        ->toContain('"Fix the export bug and file a ticket for the docs" → `fix`')
        ->toContain('mark an error as resolved in the error tracker')
        ->toContain('"Resolve the timeout error on batch export" → `fix`')
        ->not->toContain('resolve an error,');
});

it('describes documentation changes as fix in the classifier prompt', function () {
    expect(Prompts::render('agents-task-intent'))
        ->toContain('or a documentation change (a new docs page')
        ->toContain('"Add the new SDK to the integrations section of the docs" → `fix`')
        ->toContain('"Review the API docs and tell me what is outdated" → `research`')
        ->not->toContain('or documentation review');
});
