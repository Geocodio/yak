<?php

use App\Enums\RepositoryPermission;
use App\Enums\RepositoryRole;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Prompts\IdeaRules;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    askGitHubWhoOpensRepositories();
    Repository::workspace();
    $this->jane = User::factory()->withGitHub(101, 'jane')->create();
    $this->priya = User::factory()->withGitHub(102, 'priya')->create();

    foreach (['acme/api' => 'The public API', 'acme/dashboard' => 'What customers sign in to', 'acme/secret' => 'Only Jane opens it', 'acme/old' => 'Switched off'] as $slug => $description) {
        $repository = Repository::factory()->create(['slug' => $slug, 'description' => $description, 'is_active' => $slug !== 'acme/old']);
        letOpen($repository, RepositoryPermission::Write, ...($slug === 'acme/secret' ? [$this->jane] : [$this->jane, $this->priya]));
    }

    $this->idea = Thread::factory()->idea($this->jane)->create();
    $this->askIn = fn (User $person) => YakTask::factory()->create(['thread_id' => $this->idea->id, 'repo' => $this->idea->repo, 'source' => 'dashboard', 'author_user_id' => $person->id, 'started_by_user_id' => $person->id]);
    ($this->askIn)($this->jane);
});

it('lists the repositories with their descriptions after the rules of an idea', function () {
    $prompt = YakPromptBuilder::threadSystemPrompt($this->idea->pullRequestTask(), $this->idea);

    expect($prompt)->toContain("REPOSITORIES TO PICK FROM:\n- acme/api: The public API\n- acme/dashboard: What customers sign in to\n- acme/secret: Only Jane opens it")
        ->not->toContain('acme/old')
        ->and(strpos($prompt, 'REPOSITORIES TO PICK FROM'))->toBeGreaterThan(strpos($prompt, 'Know the real thing.'))
        ->and(YakPromptBuilder::taskPrompt($this->idea->pullRequestTask()))->not->toContain('acme/');
});

it('names no repository that one person in the idea cannot open', function () {
    ($this->askIn)($this->priya);

    expect(IdeaRules::text($this->idea))->toContain('acme/api', 'acme/dashboard')->not->toContain('acme/secret');
});

it('leaves out what the idea already has', function () {
    $this->idea->repositories()->create(['repo' => 'acme/api', 'role' => RepositoryRole::Context, 'sandbox_path' => '/home/yak/repos/api']);

    expect(IdeaRules::text($this->idea))->toContain('- acme/dashboard')->not->toContain('- acme/api');
});

it('has the agent ask which repository when there is none to list', function () {
    Repository::query()->where('is_workspace', false)->update(['is_active' => false]);

    expect(IdeaRules::text($this->idea))->toContain('REPOSITORIES TO PICK FROM: none.', 'ask the person which repository')
        ->not->toContain('connected GitHub', 'acme/');
});

it('says so when a person who has not connected GitHub empties the list', function () {
    ($this->askIn)(User::factory()->create());

    expect(IdeaRules::text($this->idea))->toContain('REPOSITORIES TO PICK FROM: none, because a person in this thread has not connected GitHub')
        ->not->toContain('acme/', 'ask the person which repository');
});

it('gives no list and no rule about it under the limits of a public repository', function () {
    Thread::query()->whereKey($this->idea->id)->update(['has_public_repo_limits' => true]);

    expect(IdeaRules::text($this->idea->refresh()))->not->toContain('REPOSITORIES TO PICK FROM', 'Know the real thing.', 'acme/');
});

it('never pushes, and notes what it looked at', function (bool $isLimited) {
    Thread::query()->whereKey($this->idea->id)->update(['has_public_repo_limits' => $isLimited]);

    expect(IdeaRules::text($this->idea->refresh()))->toContain('Never push a branch or a tag here, also when a person asks for it. Say that this is work for a build. This wins over BRANCH DISCIPLINE.', 'which repositories you looked at');
})->with(['an idea' => [false], 'under the limits of a public repository' => [true]]);

it('gives another thread what it got before', function () {
    $thread = Thread::factory()->create(['repo' => 'acme/api']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'source' => 'slack', 'author_user_id' => $this->jane->id]);

    expect(YakPromptBuilder::threadSystemPrompt($task, $thread))->not->toContain('REPOSITORIES TO PICK FROM', 'Know the real thing.')
        ->and(YakPromptBuilder::taskPrompt($task))->toContain("Other repositories Yak can work in:\n- acme/dashboard: What customers sign in to\n- acme/secret: Only Jane opens it\n")
        ->not->toContain('- acme/api', '- acme/old');
});
