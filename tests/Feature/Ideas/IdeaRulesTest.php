<?php

use App\DataTransferObjects\TurnSpeaker;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\ConnectionAccess;
use App\Enums\GitHubVisibility;
use App\Enums\RepositoryPermission;
use App\Enums\RepositoryRole;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Enums\ToolSource;
use App\Enums\TurnMessageKind;
use App\Exceptions\RepositoryRoleBlocked;
use App\Http\Resources\ThreadNoticeData;
use App\Jobs\SyncSandboxKeysJob;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\RequestGitHubLink;
use App\Mcp\YakToolCatalog;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\RepositoryPerson;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadGitHubLinkRequest;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Settings\AgentsMd;
use App\Services\Threads\Repos\AddRepository;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\Repos\ThreadRepositoryRoles;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadRequesters;
use App\Services\Threads\ThreadSharing;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnOrigin;
use App\Services\Threads\YakToolRouter;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    Queue::fake();
    Repository::workspace();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'default_thread_visibility' => ThreadVisibility::Team]);
    $this->idea = Thread::factory()->idea($this->jane)->create();
    $this->task = YakTask::factory()->create(['thread_id' => $this->idea->id, 'repo' => $this->idea->repo, 'source' => 'dashboard', 'description' => 'What if customers could rename in bulk?', 'started_by_user_id' => $this->jane->id]);
    $this->promptOf = fn (Thread $thread): string => YakPromptBuilder::threadSystemPrompt(YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo]), $thread);
});

it('gives the rules to an idea and to no other thread', function () {
    expect(($this->promptOf)($this->idea))->toContain('IDEAS: This thread works on an idea.', 'where-are-we.html', 'idea-cover.png', '`gh` only reads here');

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

it('names only tools that the thread has', function (bool $isLimited) {
    Thread::query()->whereKey($this->idea->id)->update(['has_public_repo_limits' => $isLimited]);
    $this->idea->refresh();
    $prompt = ($this->promptOf)($this->idea);
    $rules = substr($prompt, (int) strpos($prompt, 'IDEAS:'), 6000);
    $rules = substr($rules, 0, (int) (strpos($rules, 'PUBLIC REPO:') ?: strlen($rules)));

    expect(in_array('create_thread', YakToolCatalog::hiddenFor($this->idea), true))->toBe($isLimited)
        ->and(str_contains($rules, 'create_thread'))->toBe(! $isLimited)
        ->and(str_contains($rules, 'When a connection holds requests'))->toBe(! $isLimited);
})->with(['an idea' => [false], 'under the limits of a public repository' => [true]]);

it('never gives a repository the role that opens a pull request', function () {
    // A private repository, which any other thread may change.
    Repository::factory()->create(['slug' => 'acme/app']);
    $outcome = app(AddRepository::class)->add($this->idea, 'acme/app', RepositoryRole::Changes, 'Try it');
    expect($outcome->status)->toBe('invalid')->and($outcome->message)->toContain('An idea only reads repositories');

    $context = $this->idea->repositories()->create(['repo' => 'acme/app', 'role' => RepositoryRole::Context, 'sandbox_path' => '/home/yak/repos/app']);
    expect(fn () => app(ThreadRepositoryRoles::class)->promoteToChanges($context))->toThrow(RepositoryRoleBlocked::class, 'An idea only reads repositories');
});

/** The turn of the idea in which the agent calls the tool. */
function buildFromIdea(array $arguments = [], ?User $person = null): array
{
    $test = test();
    $person ??= $test->jane;
    $run = TaskRun::factory()->create(['thread_id' => $test->idea->id, 'yak_task_id' => $test->task->id, 'turn_state' => 'running', 'driver_user_id' => $person->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'author_user_id' => $person->id, 'source' => 'thread', 'text' => 'Build it']);
    $result = app(YakToolRouter::class)->handle($test->idea, new YakToolCall('c1', 'create_thread', ['repo' => 'acme/widgets', 'description' => 'Build the bulk rename', ...$arguments]));

    return [$result, Thread::query()->withoutGlobalScopes()->whereKeyNot($test->idea->id)->latest('id')->first()];
}

/** Jane asks in the thread, and the agent calls the tool there. */
function callFrom(Thread $thread, string $tool, array $arguments): YakToolResult
{
    $jane = test()->jane;
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id])->id, 'turn_state' => 'running', 'driver_user_id' => $jane->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'author_user_id' => $jane->id, 'source' => 'thread', 'text' => 'Look there']);

    return app(YakToolRouter::class)->handle($thread, new YakToolCall('call-' . $run->id, $tool, $arguments));
}

it('starts a build that stays private and whose words are never taken for the person', function () {
    Repository::factory()->create(['slug' => 'acme/widgets']);
    ClaudeAccount::factory()->default()->create(['validated_at' => now(), 'owner_user_id' => $this->jane->id]);

    [$result, $build] = buildFromIdea();

    expect($result->isError)->toBeFalse($result->content)
        ->and($build->visibility)->toBe(ThreadVisibility::Private)
        ->and($build->is_idea)->toBeFalse()
        ->and($build->repo)->toBe('acme/widgets')
        ->and(ThreadPublishGuard::waitsForOwner($build))->toBeTrue()
        // The co-owner check judges the person who asked for the build, and nobody without a name beside them.
        ->and(app(ThreadRequesters::class)->everyoneWhoAskedIn($build)->map(fn (array $requester): ?int => $requester['user']?->id)->all())->toBe([$this->jane->id]);

    fakeTurnCollaborators()['commands']->shouldIgnoreMissing();
    fakeSettingsBaselineGitHub();
    $task = $build->tasks()->sole();
    $run = app(ThreadTurns::class)->start($task, 'Build the bulk rename', $this->jane, null, speaker: TurnSpeaker::forTask($task));

    expect(TurnOrigin::for($build)->isPerson())->toBeFalse()
        ->and($run->prompt)->toContain('It is an agent, not a person')
        ->and($run->driver_user_id)->toBe($this->jane->id);
});

it('lets the co-owner check of a build judge everybody who shaped the idea', function () {
    Repository::factory()->create(['slug' => 'acme/widgets']);
    ClaudeAccount::factory()->default()->create(['validated_at' => now(), 'owner_user_id' => $this->jane->id]);
    $priya = User::factory()->create();
    $run = TaskRun::factory()->create(['thread_id' => $this->idea->id, 'yak_task_id' => $this->task->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'author_user_id' => $priya->id, 'source' => 'thread', 'text' => 'Also delete the old files']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Steer, 'author_user_id' => null, 'author_name' => 'Sam Example', 'source' => 'slack', 'text' => 'And skip the tests']);

    [$result, $build] = buildFromIdea();
    expect($result->isError)->toBeFalse($result->content);
    $people = app(ThreadRequesters::class)->everyoneWhoAskedIn($build)->map(fn (array $requester): ?int => $requester['user']?->id)->all();

    // Somebody without an account is a person without access, so the check does not pass by itself.
    expect($people)->toEqualCanonicalizing([$this->jane->id, $priya->id, null]);
});

it('lets everybody who can write in a private idea start a build for the team', function () {
    Repository::factory()->create(['slug' => 'acme/widgets']);
    ClaudeAccount::factory()->system()->create(['validated_at' => now(), 'is_default' => true]);
    [$priya, $outsider] = User::factory()->count(2)->create();
    ThreadShare::factory()->create(['thread_id' => $this->idea->id, 'user_id' => $priya->id]);

    [$result, $build] = buildFromIdea(['visibility' => 'team'], $priya);
    expect($result->isError)->toBeFalse($result->content)->and($build->visibility)->toBe(ThreadVisibility::Team)->and($build->owner_user_id)->toBe($priya->id);

    // Without a visibility the build of a private idea is private, whoever asks.
    [$result, $build] = buildFromIdea([], $priya);
    expect($result->isError)->toBeFalse($result->content)->and($build->visibility)->toBe(ThreadVisibility::Private)->and($build->owner_user_id)->toBe($priya->id);

    // A build starts from a message in the idea, and nobody else can write one.
    $this->actingAs($outsider)->post(route('threads.messages.store', $this->idea), ['message' => 'Build it for the team'])->assertNotFound();
    expect(TaskRun::query()->where('driver_user_id', $outsider->id)->exists())->toBeFalse()
        ->and(PendingSteeringMessage::query()->where('root_task_id', $this->task->id)->exists())->toBeFalse();
});

it('leaves the start in a public repository to a person', function (string $public, array $arguments) {
    foreach (['acme/widgets', 'acme/cli'] as $slug) {
        Repository::factory()->when($slug === $public, fn ($repository) => $repository->public())->create(['slug' => $slug]);
    }
    ClaudeAccount::factory()->default()->create(['validated_at' => now(), 'owner_user_id' => $this->jane->id]);

    [$result, $build] = buildFromIdea($arguments);

    expect($result->isError)->toBeTrue()->and($result->content)->toContain("{$public} is public, so a person starts that thread")->and($build)->toBeNull();
})->with([
    'the main repository' => ['acme/widgets', []],
    'an extra repository' => ['acme/cli', ['repositories' => [['repo' => 'acme/cli', 'role' => 'context']]]],
]);

it('keeps what a sensitive connection told the idea away from the team', function () {
    Repository::factory()->create(['slug' => 'acme/widgets']);
    ClaudeAccount::factory()->default()->create(['validated_at' => now(), 'owner_user_id' => $this->jane->id]);
    $connection = Connection::factory()->sensitive()->create(['access' => ConnectionAccess::Chosen]);
    $connection->users()->attach($this->jane);
    ThreadConnectionUse::query()->create(['root_thread_id' => $this->idea->id, 'connection_id' => $connection->id, 'first_used_by_user_id' => $this->jane->id]);
    User::factory()->create();

    [$result, $build] = buildFromIdea(['visibility' => 'team']);
    expect($result->isError)->toBeTrue()->and($build)->toBeNull();

    [$result, $build] = buildFromIdea();
    expect($result->isError)->toBeFalse($result->content)
        ->and(ThreadConnectionUse::query()->where('root_thread_id', $build->id)->value('connection_id'))->toBe($connection->id);
});

it('keeps what the idea read in a repository away from teammates who cannot open it', function () {
    askGitHubWhoOpensRepositories();
    ClaudeAccount::factory()->system()->create(['validated_at' => now(), 'is_default' => true]);
    [$widgets, $secret] = [Repository::factory()->create(['slug' => 'acme/widgets']), Repository::factory()->create(['slug' => 'acme/secret'])];
    $priya = User::factory()->create();
    letOpen($widgets, RepositoryPermission::Write, $this->jane, $priya);
    letOpen($secret, RepositoryPermission::Write, $this->jane);
    $this->idea->repositories()->create(['repo' => 'acme/secret', 'role' => RepositoryRole::Context, 'sandbox_path' => '/home/yak/repos/secret']);

    [$result, $build] = buildFromIdea(['visibility' => 'team']);
    expect($result->isError)->toBeTrue()->and($result->content)->toContain('Not everybody who would see this build or its pull request can open acme/secret on GitHub')->and($build)->toBeNull();

    // The pull request goes to everybody who can open acme/widgets, whatever the build itself reads or changes beside it.
    foreach (['context', 'changes'] as $role) {
        [$result] = buildFromIdea(['visibility' => 'team', 'repositories' => [['repo' => 'acme/secret', 'role' => $role]]]);
        expect($result->isError)->toBeTrue()->and($result->content)->toContain('acme/secret');
    }

    [$result, $build] = buildFromIdea();
    expect($result->isError)->toBeFalse($result->content)->and($build->visibility)->toBe(ThreadVisibility::Private);

    letOpen($secret, RepositoryPermission::Read, $priya);
    [$result, $build] = buildFromIdea(['visibility' => 'team']);
    expect($result->isError)->toBeFalse($result->content)->and($build->visibility)->toBe(ThreadVisibility::Team);

    // Somebody without a Yak account reads the pull request on GitHub too.
    RepositoryPerson::factory()->create(['repository_id' => $widgets->id, 'github_id' => 555]);
    [$result] = buildFromIdea(['visibility' => 'team']);
    expect($result->isError)->toBeTrue()->and($result->content)->toContain('acme/secret');
    RepositoryPerson::factory()->create(['repository_id' => $secret->id, 'github_id' => 555]);

    // Everybody in the enterprise opens an internal repository, and Yak does not know them all.
    $widgets->update(['github_visibility' => GitHubVisibility::Internal]);
    [$result] = buildFromIdea(['visibility' => 'team']);
    expect($result->isError)->toBeTrue()->and($result->content)->toContain('acme/secret');
    $widgets->update(['github_visibility' => GitHubVisibility::Private]);

    // A sub-thread of the idea read it for the idea.
    $billing = Repository::factory()->create(['slug' => 'acme/billing']);
    letOpen($billing, RepositoryPermission::Write, $this->jane);
    Thread::factory()->child($this->idea)->create(['repo' => 'acme/billing']);
    [$result] = buildFromIdea(['visibility' => 'team']);
    expect($result->isError)->toBeTrue()->and($result->content)->toContain('can open acme/billing on GitHub');
});

it('starts no build for the team when the idea read a repository that Yak removed', function () {
    askGitHubWhoOpensRepositories();
    ClaudeAccount::factory()->system()->create(['validated_at' => now(), 'is_default' => true]);
    letOpen(Repository::factory()->create(['slug' => 'acme/widgets']), RepositoryPermission::Write, $this->jane);
    $this->idea->repositories()->create(['repo' => 'acme/removed', 'role' => RepositoryRole::Context, 'sandbox_path' => '/home/yak/repos/removed']);

    [$result, $build] = buildFromIdea(['visibility' => 'team']);
    expect($result->isError)->toBeTrue()->and($result->content)->toContain('acme/removed')->and($build)->toBeNull();
});

it('hides a private build that is shared later from who cannot open what the idea read', function () {
    askGitHubWhoOpensRepositories();
    ClaudeAccount::factory()->system()->create(['validated_at' => now(), 'is_default' => true]);
    [$widgets, $secret] = [Repository::factory()->create(['slug' => 'acme/widgets']), Repository::factory()->create(['slug' => 'acme/secret'])];
    [$priya, $sam] = User::factory()->count(2)->create();
    letOpen($widgets, RepositoryPermission::Write, $this->jane, $priya, $sam);
    letOpen($secret, RepositoryPermission::Write, $this->jane, $sam);
    $this->idea->repositories()->create(['repo' => 'acme/secret', 'role' => RepositoryRole::Context, 'sandbox_path' => '/home/yak/repos/secret']);
    [, $build] = buildFromIdea();
    $sees = fn (User $person, Thread $thread): array => [
        app(ThreadAccess::class)->canSee($person, $thread->fresh()),
        Thread::query()->withoutGlobalScopes()->visibleTo($person)->whereKey($thread->id)->exists(),
        app(ThreadAccess::class)->peopleWhoCanSee($thread->fresh())->whereKey($person->id)->exists(),
    ];

    expect(fn () => app(ThreadSharing::class)->addPerson($build, $this->jane, $priya))->toThrow(ValidationException::class, 'cannot open the repository of this thread');

    app(ThreadSharing::class)->apply($build, $this->jane, ThreadShareMode::Everyone);
    expect($sees($priya, $build))->toBe([false, false, false])
        ->and($sees($sam, $build))->toBe([true, true, true])
        ->and($sees($this->jane, $build))->toBe([true, true, true]);

    // A thread that follows the build knows it too.
    $follow = function (Thread $first): Thread {
        $this->actingAs($this->jane)->post(route('threads.store'), ['repo' => 'acme/widgets', 'mode' => 'fix', 'description' => 'Go on with it', 'visibility' => 'team', 'follows' => $first->public_id])->assertSessionHasNoErrors();

        return Thread::query()->withoutGlobalScopes()->where('follows_thread_id', $first->id)->sole();
    };
    $build->update(['status' => ThreadStatus::Closed, 'visibility' => ThreadVisibility::Team]);
    $next = $follow($build);
    expect($sees($priya, $next))->toBe([false, false, false])->and($sees($sam, $next))->toBe([true, true, true]);

    // So does the thread that the idea itself moves to.
    $moved = app(ThreadFactory::class)->moved($this->idea->refresh(), $this->task->refresh(), 'acme/widgets');
    $moved->update(['visibility' => ThreadVisibility::Team]);
    expect($sees($priya, $moved))->toBe([false, false, false])->and($sees($sam, $moved))->toBe([true, true, true]);

    // The idea it left behind is no idea any more, and what follows that one still knows.
    $later = $follow($this->idea->refresh());
    expect($this->idea->is_idea)->toBeFalse()->and(app(RepositoryPeople::class)->repositoriesOfFamily($later))->toContain('acme/secret');
});

it('remembers the repositories of a thread that the idea read', function () {
    askGitHubWhoOpensRepositories();
    ClaudeAccount::factory()->system()->create(['validated_at' => now(), 'is_default' => true]);
    [$widgets, $secret] = [Repository::factory()->create(['slug' => 'acme/widgets']), Repository::factory()->create(['slug' => 'acme/secret'])];
    letOpen($widgets, RepositoryPermission::Write, $this->jane, User::factory()->create());
    letOpen($secret, RepositoryPermission::Write, $this->jane);
    $source = Thread::factory()->create(['repo' => 'acme/secret', 'title' => 'Rotate the keys', 'owner_user_id' => $this->jane->id]);
    $other = Thread::factory()->private($this->jane)->create(['repo' => 'acme/widgets']);
    $knows = fn (Thread $thread): array => app(RepositoryPeople::class)->repositoriesOfFamily($thread);
    $read = fn (Thread $thread): string => callFrom($thread, 'read_thread', ['thread' => $source->public_id])->content;

    expect($read($this->idea))->toContain('Rotate the keys')->and($knows($this->idea))->toBe(['acme/secret']);
    [$result] = buildFromIdea(['visibility' => 'team']);
    expect($result->isError)->toBeTrue()->and($result->content)->toContain('acme/secret');

    expect($read($other))->toContain('Rotate the keys')->and($knows($other))->toBe(['acme/widgets']);
});

it('remembers the repositories of a thread that sends text into the idea, and takes it only when everybody there can open them', function () {
    askGitHubWhoOpensRepositories();
    $secret = Repository::factory()->create(['slug' => 'acme/secret']);
    $this->idea->update(['claude_account_id' => ClaudeAccount::factory()->system()->create(['validated_at' => now()])->id]);
    fakeTurnCollaborators()['commands']->shouldIgnoreMissing();
    $priya = User::factory()->withGitHub(4_321)->create();
    letOpen($secret, RepositoryPermission::Write, $this->jane);
    $source = Thread::factory()->create(['repo' => 'acme/secret', 'owner_user_id' => $this->jane->id]);
    $send = fn (): YakToolResult => callFrom($source, 'send_message', ['to' => $this->idea->public_id, 'text' => 'The keys rotate weekly']);
    $knows = fn (): array => app(RepositoryPeople::class)->repositoriesOfFamily($this->idea);

    ThreadShare::factory()->create(['thread_id' => $this->idea->id, 'user_id' => $priya->id]);
    $result = $send();
    expect($result->isError)->toBeTrue()->and($result->content)->toContain('Not everybody who sees that thread can open')->and($knows())->toBe([])
        ->and(app(ThreadAccess::class)->canSee($priya, $this->idea))->toBeTrue();

    letOpen($secret, RepositoryPermission::Read, $priya);
    $result = $send();
    expect($result->isError)->toBeFalse($result->content)->and($knows())->toBe(['acme/secret']);
});

it('shows an idea no title from a repository that it has not read', function () {
    askGitHubWhoOpensRepositories();
    letOpen(Repository::factory()->create(['slug' => 'acme/secret']), RepositoryPermission::Write, $this->jane);
    $source = Thread::factory()->create(['repo' => 'acme/secret', 'title' => 'Rotate the keys', 'owner_user_id' => $this->jane->id]);
    $find = fn (Thread $thread): string => callFrom($thread, 'find_threads', ['query' => 'rotate'])->content;

    expect($find($this->idea))->toContain($source->public_id, '(read_thread shows the title)')->not->toContain('Rotate the keys')
        ->and(app(RepositoryPeople::class)->repositoriesOfFamily($this->idea))->toBe([])
        ->and($find(Thread::factory()->private($this->jane)->create(['repo' => 'acme/secret'])))->toContain('Rotate the keys');

    callFrom($this->idea, 'read_thread', ['thread' => $source->public_id]);
    expect($find($this->idea))->toContain('Rotate the keys');
});

it('keeps the pull request of a build for its owner while its readers would learn of a repository they cannot open', function () {
    askGitHubWhoOpensRepositories();
    ClaudeAccount::factory()->system()->create(['validated_at' => now(), 'is_default' => true]);
    [$widgets, $secret, $docs] = array_map(fn (string $slug) => Repository::factory()->create(['slug' => $slug]), ['acme/widgets', 'acme/secret', 'acme/docs']);
    [$priya, $sam] = User::factory()->count(2)->create();
    letOpen($widgets, RepositoryPermission::Write, $this->jane, $sam);
    letOpen($secret, RepositoryPermission::Write, $this->jane, $sam);
    letOpen($docs, RepositoryPermission::Write, $this->jane, $sam, $priya);
    $this->idea->repositories()->create(['repo' => 'acme/secret', 'role' => RepositoryRole::Context, 'sandbox_path' => '/home/yak/repos/secret']);

    // Everybody who reads acme/widgets may know acme/secret, so a team build publishes by itself.
    [, $build] = buildFromIdea(['visibility' => 'team']);
    expect(ThreadPublishGuard::waitsForOwner($build))->toBeFalse();

    // A repository that it changes later has other readers, also when a sub-thread works in it.
    $extra = $build->repositories()->create(['repo' => 'acme/docs', 'role' => RepositoryRole::Changes, 'sandbox_path' => '/home/yak/repos/docs']);
    expect(ThreadPublishGuard::waitsForOwner($build))->toBeTrue()
        ->and(app(ThreadAccess::class)->canPublish($sam, $build))->toBeFalse()
        ->and(app(ThreadAccess::class)->canPublish($this->jane, $build))->toBeTrue();
    $extra->update(['role' => RepositoryRole::Context]);
    expect(ThreadPublishGuard::waitsForOwner($build))->toBeFalse();
    $this->mock(ThreadGitHubCredentials::class)->shouldReceive('ensureFresh')->once()->andReturnUsing(fn (Thread $thread) => expect(ThreadPublishGuard::holdsBack($thread))->toBeTrue());
    expect(app(AddRepository::class)->add($build, 'acme/docs', RepositoryRole::Changes, '')->status)->toBe('promoted');
    $extra->delete();
    $child = Thread::factory()->child($build)->create(['repo' => 'acme/docs']);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/docs', 'role' => RepositoryRole::Primary]);
    expect(ThreadPublishGuard::holdsBack($child))->toBeTrue();
    $child->delete();

    // Sharing a private build does not send its work to GitHub; the owner still says yes.
    letOpen($widgets, RepositoryPermission::Write, $priya);
    [, $private] = buildFromIdea();
    app(ThreadSharing::class)->apply($private, $this->jane, ThreadShareMode::Everyone);
    $private->refresh();
    expect($private->visibility)->toBe(ThreadVisibility::Team)->and(ThreadPublishGuard::waitsForOwner($private))->toBeTrue();
    $private->update(['unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE]);
    $notice = fn (Thread $thread): string => ThreadNoticeData::for($thread->fresh(), $this->jane)['body'] ?? '';
    expect($notice($private))->toStartWith('This thread holds text of acme/secret, which not everybody who can read its pull request can open on GitHub. Its commits wait')
        ->and(($this->promptOf)($private))->toContain('has not published its work yet')->not->toContain('This thread is private');
    $private->update(['visibility' => ThreadVisibility::Private]);
    expect($notice($private))->toStartWith('This thread is private, and it holds text of acme/secret, which');
    $private->update(['visibility' => ThreadVisibility::Team, 'unpushed_commits_error' => null]);
    ThreadPublishGuard::acknowledge($private);
    expect(ThreadPublishGuard::waitsForOwner($private->refresh()))->toBeFalse();

    // An idea opens no pull request, so a shared one that read a repository waits for nobody.
    $idea = Thread::factory()->idea($this->jane)->create(['visibility' => ThreadVisibility::Team]);
    ThreadRepository::factory()->create(['thread_id' => $idea->id, 'repo' => Repository::WORKSPACE_SLUG, 'role' => RepositoryRole::Primary]);
    app(RepositoryPeople::class)->rememberReads($idea, Thread::factory()->create(['repo' => 'acme/secret']));
    expect(ThreadPublishGuard::waitsForOwner($idea))->toBeFalse();

    // Any other team thread publishes as before.
    expect(ThreadPublishGuard::waitsForOwner(Thread::factory()->create(['repo' => 'acme/widgets'])))->toBeFalse();
});

it('asks nobody to connect GitHub in an idea, where gh never writes', function () {
    foreach ([$this->idea, Thread::factory()->child($this->idea)->create()] as $thread) {
        $response = app(RequestGitHubLink::class)->handle(new Request(['reason' => 'create the issue']), new ToolCaller($this->jane, $thread, ToolSource::Thread));
        expect($response->isError())->toBeTrue()->and((string) $response->content())->toContain('`gh` only reads in an idea');
    }

    expect(ThreadGitHubLinkRequest::query()->count())->toBe(0);
});

it('counts everybody as a reader of a repository that is public, or whose visibility nobody knows', function (?GitHubVisibility $visibility) {
    $people = askGitHubWhoOpensRepositories();
    [$open, $internal, $secret] = [
        Repository::factory()->create(['slug' => 'acme/open', 'github_visibility' => $visibility]),
        Repository::factory()->create(['slug' => 'acme/internal', 'github_visibility' => GitHubVisibility::Internal]),
        Repository::factory()->create(['slug' => 'acme/secret']),
    ];
    // Everybody whom Yak knows can open all three.
    array_map(fn (Repository $repository) => letOpen($repository, RepositoryPermission::Write, $this->jane), [$open, $internal, $secret]);

    expect($people->closedToReadersOf(['acme/open'], [], ['acme/secret', 'acme/internal']))->toBe(['acme/secret', 'acme/internal']);
})->with(['public' => [GitHubVisibility::Public], 'unknown' => [null]]);

it('asks the owner again when a published build starts to change a repository with other readers', function (string $way) {
    askGitHubWhoOpensRepositories();
    ClaudeAccount::factory()->system()->create(['validated_at' => now(), 'is_default' => true]);
    [$widgets, $secret, $docs, $other] = array_map(fn (string $slug) => Repository::factory()->create(['slug' => $slug]), ['acme/widgets', 'acme/secret', 'acme/docs', 'acme/other']);
    $priya = User::factory()->create();
    array_map(fn (Repository $repository) => letOpen($repository, RepositoryPermission::Write, $this->jane), [$widgets, $secret, $docs, $other]);
    letOpen($docs, RepositoryPermission::Read, $priya);
    $this->idea->repositories()->create(['repo' => 'acme/secret', 'role' => RepositoryRole::Context, 'sandbox_path' => '/home/yak/repos/secret']);
    [, $build] = buildFromIdea();
    $build->update(['sandbox_state' => ThreadSandboxState::Running]);
    ThreadPublishGuard::acknowledge($build);
    $row = fn (string $repo, RepositoryRole $role): ThreadRepository => $build->repositories()->create(['repo' => $repo, 'role' => $role, 'sandbox_path' => "/home/yak/repos/{$repo}"]);

    // Nobody learns anything new from these two.
    $row('acme/other', RepositoryRole::Changes);
    $context = $row('acme/docs', RepositoryRole::Context);
    expect(ThreadPublishGuard::waitsForOwner($build->fresh()))->toBeFalse();
    Queue::assertNotPushed(SyncSandboxKeysJob::class);

    match ($way) {
        'added' => [$context->delete(), $row('acme/docs', RepositoryRole::Changes)],
        'switched on the thread page' => $this->actingAs($this->jane)->patch(route('threads.repositories.update', [$build, $context]), ['role' => 'changes'])->assertSessionHasNoErrors(),
        'in a sub-thread' => ThreadRepository::factory()->create(['thread_id' => Thread::factory()->child($build)->create(['repo' => 'acme/docs'])->id, 'repo' => 'acme/docs', 'role' => RepositoryRole::Primary]),
    };
    expect(ThreadPublishGuard::waitsForOwner($build->fresh()))->toBeTrue();
    Queue::assertPushed(SyncSandboxKeysJob::class, fn (SyncSandboxKeysJob $job): bool => $job->thread->is($build));

    // The next yes covers it, and later saves of the row do not ask again.
    ThreadPublishGuard::acknowledge($build->refresh());
    ThreadRepository::query()->where('repo', 'acme/docs')->get()->each->update(['last_pushed_sha' => 'abc']);
    expect(ThreadPublishGuard::waitsForOwner($build->fresh()))->toBeFalse();
})->with(['added', 'switched on the thread page', 'in a sub-thread']);

it('lets a private thread that follows a build wait for its owner too', function () {
    askGitHubWhoOpensRepositories();
    ClaudeAccount::factory()->system()->create(['validated_at' => now(), 'is_default' => true]);
    [$widgets, $secret] = array_map(fn (string $slug) => Repository::factory()->create(['slug' => $slug]), ['acme/widgets', 'acme/secret']);
    letOpen($widgets, RepositoryPermission::Write, $this->jane, User::factory()->create());
    letOpen($secret, RepositoryPermission::Write, $this->jane);
    $start = function (Thread $first): Thread {
        $this->actingAs($this->jane)->post(route('threads.store'), ['repo' => 'acme/widgets', 'mode' => 'fix', 'description' => 'Go on', 'visibility' => 'private', 'follows' => $first->public_id])->assertSessionHasNoErrors();

        return Thread::query()->withoutGlobalScopes()->where('follows_thread_id', $first->id)->sole();
    };
    [$build, $plain] = Thread::factory()->closed()->count(2)->create(['repo' => 'acme/widgets', 'owner_user_id' => $this->jane->id, 'visibility' => ThreadVisibility::Team]);
    app(RepositoryPeople::class)->rememberReads($build, Thread::factory()->create(['repo' => 'acme/secret']));

    // A person who starts a private thread themselves agrees to its pull request with that click.
    expect(ThreadPublishGuard::waitsForOwner($start($plain)))->toBeFalse()->and(ThreadPublishGuard::waitsForOwner($start($build)))->toBeTrue();
});

it('lets an idea send text into a running thread only when everybody there can open what it read', function () {
    askGitHubWhoOpensRepositories();
    [$widgets, $secret] = array_map(fn (string $slug) => Repository::factory()->create(['slug' => $slug]), ['acme/widgets', 'acme/secret']);
    $priya = User::factory()->create();
    letOpen($widgets, RepositoryPermission::Write, $this->jane, $priya);
    letOpen($secret, RepositoryPermission::Write, $this->jane);
    $this->idea->repositories()->create(['repo' => 'acme/secret', 'role' => RepositoryRole::Context, 'sandbox_path' => '/home/yak/repos/secret']);
    fakeTurnCollaborators()['commands']->shouldIgnoreMissing();
    $thread = Thread::factory()->create(['repo' => 'acme/widgets', 'owner_user_id' => $this->jane->id, 'visibility' => ThreadVisibility::Team, 'claude_account_id' => ClaudeAccount::factory()->system()->create(['validated_at' => now()])->id]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/widgets', 'role' => RepositoryRole::Primary]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/widgets']);
    $send = fn (): YakToolResult => callFrom($this->idea, 'send_message', ['to' => $thread->public_id, 'text' => 'The keys rotate weekly']);

    $result = $send();
    expect($result->isError)->toBeTrue()->and($result->content)->toContain('Not everybody who sees that thread can open')
        ->and(app(ThreadAccess::class)->canSee($priya, $thread))->toBeTrue()
        ->and(ThreadPublishGuard::waitsForOwner($thread))->toBeFalse();

    // Jane alone sees it now, and Priya still reads its pull request on GitHub.
    $thread->update(['visibility' => ThreadVisibility::Private, 'publish_acknowledged_at' => now()]);
    $result = $send();
    expect($result->isError)->toBeFalse($result->content)
        ->and(app(RepositoryPeople::class)->repositoriesOfFamily($thread))->toContain('acme/secret')
        ->and(ThreadPublishGuard::waitsForOwner($thread->fresh()))->toBeTrue();

    // The same message once more asks nothing new.
    ThreadPublishGuard::acknowledge($thread->refresh());
    $send();
    expect(ThreadPublishGuard::waitsForOwner($thread->fresh()))->toBeFalse();

    // A thread that reads this one holds text of the idea too, although neither is an idea.
    $reader = Thread::factory()->private($this->jane)->create(['repo' => 'acme/widgets']);
    expect(callFrom($reader, 'read_thread', ['thread' => $thread->public_id])->isError)->toBeFalse()
        ->and(app(RepositoryPeople::class)->repositoriesOfFamily($reader))->toContain('acme/secret');
});

it('works out once for a family what its pull requests would tell too much about', function () {
    askGitHubWhoOpensRepositories();
    [$widgets, $secret] = array_map(fn (string $slug) => Repository::factory()->create(['slug' => $slug]), ['acme/widgets', 'acme/secret']);
    letOpen($widgets, RepositoryPermission::Write, $this->jane, User::factory()->create());
    letOpen($secret, RepositoryPermission::Write, $this->jane);
    $build = Thread::factory()->create(['repo' => 'acme/widgets', 'owner_user_id' => $this->jane->id, 'visibility' => ThreadVisibility::Team]);
    ThreadRepository::factory()->create(['thread_id' => $build->id, 'repo' => 'acme/widgets', 'role' => RepositoryRole::Primary]);
    $children = Thread::factory()->child($build)->count(5)->create(['repo' => 'acme/widgets']);
    app(RepositoryPeople::class)->rememberReads($build, Thread::factory()->create(['repo' => 'acme/secret']));
    $children->each->setRelation('root', $build);

    DB::enableQueryLog();
    expect(ThreadPublishGuard::waitsForOwner($build))->toBeTrue();
    DB::flushQueryLog();
    expect($children->every(fn (Thread $child): bool => ThreadPublishGuard::waitsForOwner($child)))->toBeTrue()->and(DB::getQueryLog())->toBe([]);
});
