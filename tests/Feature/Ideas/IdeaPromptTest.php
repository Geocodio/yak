<?php

use App\Enums\RepositoryPermission;
use App\Enums\RepositoryRole;
use App\Enums\ThreadVisibility;
use App\Exceptions\RepositoryRoleBlocked;
use App\Mcp\YakToolCatalog;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Prompts\IdeaRules;
use App\Services\Threads\Repos\AddRepository;
use App\Services\Threads\Repos\ThreadRepositoryRoles;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\Queue;

describe('the rules of an idea', function () {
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
});

describe('the repositories an idea can pick from', function () {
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
            ->not->toContain('connected GitHub')->not->toContain('acme/');
    });

    it('says so when a person who has not connected GitHub empties the list', function () {
        ($this->askIn)(User::factory()->create());

        expect(IdeaRules::text($this->idea))->toContain('REPOSITORIES TO PICK FROM: none, because a person in this thread has not connected GitHub')
            ->not->toContain('acme/')->not->toContain('ask the person which repository');
    });

    it('gives no list and no rule about it under the limits of a public repository', function () {
        Thread::query()->whereKey($this->idea->id)->update(['has_public_repo_limits' => true]);

        expect(IdeaRules::text($this->idea->refresh()))->not->toContain('REPOSITORIES TO PICK FROM')->not->toContain('Know the real thing.')->not->toContain('acme/');
    });

    it('never pushes, and notes what it looked at', function (bool $isLimited) {
        Thread::query()->whereKey($this->idea->id)->update(['has_public_repo_limits' => $isLimited]);

        expect(IdeaRules::text($this->idea->refresh()))->toContain('Never push a branch or a tag here, also when a person asks for it. Say that this is work for a build. This wins over BRANCH DISCIPLINE.', 'which repositories you looked at');
    })->with(['an idea' => [false], 'under the limits of a public repository' => [true]]);

    it('keeps the list of other repositories in the first message of a thread that is no idea', function () {
        $thread = Thread::factory()->create(['repo' => 'acme/api']);
        $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'source' => 'slack', 'author_user_id' => $this->jane->id]);

        expect(YakPromptBuilder::threadSystemPrompt($task, $thread))->not->toContain('REPOSITORIES TO PICK FROM')->not->toContain('Know the real thing.')
            ->and(YakPromptBuilder::taskPrompt($task))->toContain("Other repositories Yak can work in:\n- acme/dashboard: What customers sign in to\n- acme/secret: Only Jane opens it\n")
            ->not->toContain('- acme/api')->not->toContain('- acme/old');
    });
});
