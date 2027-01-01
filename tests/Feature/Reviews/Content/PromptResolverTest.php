<?php

use App\Ai\Agents\PersonalityAgent;
use App\Ai\Agents\RepoRoutingAgent;
use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Facades\Prompts;
use App\Models\Prompt;
use App\Models\YakTask;
use App\Prompts\PromptDefinitions;
use App\Prompts\PromptFixtures;
use App\Services\PromptResolver;
use App\YakPromptBuilder;

function reviewsG5Customize(string $slug, string $content): void
{
    Prompt::where('slug', $slug)->update(['content' => $content, 'is_customized' => true]);
}

it('renders the shipped file unless a saved text is customised, not blank and renders', function (): void {
    $render = fn (): string => Prompts::render('tasks-setup', ['repoName' => 'acme/api']);
    $shipped = $render();

    Prompt::where('slug', 'tasks-setup')->update(['content' => 'Draft', 'is_customized' => false]);
    $notCustomized = $render();
    reviewsG5Customize('tasks-setup', '   ');
    $blank = $render();
    reviewsG5Customize('tasks-setup', '{{ $missingVariable->method() }}');
    $broken = $render();
    reviewsG5Customize('tasks-setup', "Custom setup for {{ \$repoName }}.\n\n");

    expect($shipped)->toContain('acme/api')
        ->and([$notCustomized, $blank, $broken])->toBe([$shipped, $shipped, $shipped])
        ->and($render())->toBe('Custom setup for acme/api.')
        ->and(app(PromptResolver::class)->renderDefault('tasks-setup', ['repoName' => 'acme/api']))->toBe($shipped);
});

it('gives saved texts to the task prompt and to the agents', function (): void {
    reviewsG5Customize('tasks-setup', 'Custom setup for {{ $repoName }}.');
    reviewsG5Customize('personality', 'Voice: {{ $type }}. Context: {{ $context }}.');
    reviewsG5Customize('agents-repo-routing', 'Pick a slug. Or UNKNOWN.');
    $task = YakTask::factory()->create(['mode' => TaskMode::Setup, 'repo' => 'acme/api']);

    expect(YakPromptBuilder::taskPrompt($task, ['repo_name' => 'acme/api']))->toBe('Custom setup for acme/api.')
        ->and((string) (new PersonalityAgent(NotificationType::Acknowledgment->value, 'Picking up task 123'))->instructions())
        ->toBe('Voice: acknowledgment. Context: Picking up task 123.')
        ->and((string) (new RepoRoutingAgent)->instructions())->toBe('Pick a slug. Or UNKNOWN.');
});

it('refuses text with a directive it may not use, that does not compile or that does not render', function (): void {
    $validate = fn (string $content, array $data = []): array => app(PromptResolver::class)->validate($content, $data);

    foreach (['Hello @include("evil")', '@extends("layout") {{ $x }}', '@php echo "boom"; @endphp', '@component("x")', '@includeIf("prompts.partials.clarification-contract")'] as $content) {
        expect($validate($content))->not->toBeEmpty()->and($validate($content)[0])->toContain('@');
    }

    foreach (["@include('layouts.app')", '@include($view)', "@include('prompts.partials.clarification-contract') @include('layouts.app')"] as $content) {
        expect($validate($content)[0] ?? '')->toContain("'prompts.partials.'");
    }

    expect($validate('@if($x'))->not->toBeEmpty()
        ->and($validate('{{ $ghost->method() }}')[0])->toStartWith('Template failed to render against the sample fixture: ')
        ->and($validate('Hello {{ $name }}!', ['name' => 'World']))->toBe([])
        ->and($validate("Hello.\n\n@include('prompts.partials.clarification-contract')"))->toBe([]);
});

it('ships only default templates that pass its own check', function (): void {
    $resolver = app(PromptResolver::class);
    $errors = [];

    foreach (array_keys(PromptDefinitions::all()) as $slug) {
        $errors[$slug] = $resolver->validate($resolver->fileContent($slug), PromptFixtures::firstData($slug));
    }

    expect(array_filter($errors))->toBe([])
        ->and($errors)->not->toBeEmpty();
});
