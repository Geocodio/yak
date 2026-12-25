<?php

use App\Enums\RepositoryRole;
use App\Enums\ThreadVisibility;
use App\Exceptions\RepositoryRoleBlocked;
use App\Mcp\YakToolCatalog;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Prompts\IdeaRules;
use App\Services\Settings\AgentsMd;
use App\Services\Threads\Repos\AddRepository;
use App\Services\Threads\Repos\ThreadRepositoryRoles;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Repository::workspace();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'default_thread_visibility' => ThreadVisibility::Team]);
    $this->idea = Thread::factory()->idea($this->jane)->create();
    $this->task = YakTask::factory()->create(['thread_id' => $this->idea->id, 'repo' => $this->idea->repo, 'source' => 'dashboard', 'description' => 'What if customers could rename in bulk?', 'started_by_user_id' => $this->jane->id]);
    $this->promptOf = fn (Thread $thread): string => YakPromptBuilder::threadSystemPrompt(YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo]), $thread);
});

it('gives the rules to an idea and to no other thread', function () {
    expect(($this->promptOf)($this->idea))->toContain('IDEAS: This thread works on an idea.', 'where-are-we.html', 'idea-cover.png');

    Repository::factory()->create(['slug' => 'acme/widgets']);

    foreach ([Thread::factory()->create(), Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG]), Thread::factory()->child($this->idea)->create(['is_idea' => true])] as $thread) {
        expect(($this->promptOf)($thread))->not->toContain('IDEAS:');
    }
});

it('puts the rules after what they win over', function () {
    app(AgentsMd::class);
    $this->jane->forceFill(['agents_md' => 'Put your recommendation first.'])->save();
    $prompt = ($this->promptOf)($this->idea);
    $rules = strpos($prompt, 'IDEAS:');

    expect($rules)->toBeGreaterThan(strpos($prompt, 'FINAL SUMMARY FORMAT:'))
        ->toBeGreaterThan(strpos($prompt, '## No repository'))
        ->toBeGreaterThan((int) strpos($prompt, 'AGENTS.MD:'))
        ->and($prompt)->not->toContain('Call propose_plan only when');
});

it('sends the first message without the frame of a change', function () {
    expect(YakPromptBuilder::taskPrompt($this->task))->toBe('What if customers could rename in bulk?');
});

it('has the agent write the request of a build, which a person starts', function (bool $isLimited) {
    Thread::query()->whereKey($this->idea->id)->update(['has_public_repo_limits' => $isLimited]);
    $this->idea->refresh();

    expect(YakToolCatalog::hiddenFor($this->idea))->toContain('create_thread')
        ->and(array_column(YakToolCatalog::forThread($this->idea), 'name'))->not->toContain('create_thread')
        ->and(IdeaRules::text($this->idea))->toContain('a shared file named build.md', 'under 10,000 characters', 'Build it opens the start form', 'data-yak-part="decided"', 'a line with only "Next:"')
        ->not->toContain('create_thread')
        ->not->toContain('New thread')
        ->and(str_contains((string) IdeaRules::text($this->idea), 'Offer a ticket, or a build.'))->toBe(! $isLimited)
        ->and(str_contains((string) IdeaRules::text($this->idea), 'Offer the text of a ticket'))->toBe($isLimited)
        ->and(str_contains((string) IdeaRules::text($this->idea), 'When a connection holds requests'))->toBe(! $isLimited);
})->with(['an idea' => [false], 'under the limits of a public repository' => [true]]);

it('never gives a repository the role that opens a pull request', function () {
    // A private repository, which any other thread may change.
    Repository::factory()->create(['slug' => 'acme/app']);
    $outcome = app(AddRepository::class)->add($this->idea, 'acme/app', RepositoryRole::Changes, 'Try it');
    expect($outcome->status)->toBe('invalid')->and($outcome->message)->toContain('An idea only reads repositories')->not->toContain('create_thread');

    $context = $this->idea->repositories()->create(['repo' => 'acme/app', 'role' => RepositoryRole::Context, 'sandbox_path' => '/home/yak/repos/app']);
    expect(fn () => app(ThreadRepositoryRoles::class)->promoteToChanges($context))->toThrow(RepositoryRoleBlocked::class, 'An idea only reads repositories');
});
