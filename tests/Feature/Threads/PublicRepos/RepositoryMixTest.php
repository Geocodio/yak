<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\DataTransferObjects\YakToolCall;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\GitHubVisibility;
use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\TeleportState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadStatus;
use App\Events\RepositoryBecamePublic;
use App\Exceptions\StackRuleViolation;
use App\Http\Resources\ThreadNoticeData;
use App\Jobs\Deployments\DestroyDeploymentJob;
use App\Models\Automation;
use App\Models\BranchDeployment;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\AutomationRunner;
use App\Services\Remote\RemoteAudience;
use App\Services\RepoClarificationResolver;
use App\Services\Stacks\ChildSpawner;
use App\Services\Teleport\TeleportUpCompleter;
use App\Services\Threads\PublicRepos\DemoteExtrasOfPublicRepo;
use App\Services\Threads\PublicRepos\DestroyPreviewsOfPublicRepo;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\Repos\AddRepository;
use App\Services\Threads\Repos\ExtraRepositorySetup;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\Repos\ThreadRepositoryPrompt;
use App\Services\Threads\Repos\ThreadRepositoryRoles;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadStarter;
use App\Services\Threads\YakToolRouter;
use App\YakPromptBuilder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;

require_once __DIR__ . '/../../../Support/PlanHelpers.php';

beforeEach(function () {
    Queue::fake();
    app()->instance(RepositoryAccess::class, new class extends RepositoryAccess
    {
        public function __construct() {}

        public function lookup(string $slug, RemoteAudience $audience): array
        {
            return ['result' => $this->check($slug), 'state' => 'ready'];
        }

        public function check(string $slug, ?Thread $thread = null): RepositoryAccessResult
        {
            return new RepositoryAccessResult(true);
        }
    });
    Repository::factory()->public()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open', 'git_url' => 'https://github.com/acme/open.git']);
    Repository::factory()->public()->create(['slug' => 'acme/also-open', 'github_full_name' => 'acme/also-open', 'git_url' => 'https://github.com/acme/also-open.git']);
    Repository::factory()->unknownVisibility()->create(['slug' => 'acme/unknown', 'github_full_name' => 'acme/unknown', 'git_url' => 'https://github.com/acme/unknown.git']);
    foreach (['acme/inner', 'acme/vault', 'acme/ledger'] as $slug) {
        Repository::factory()->create(['slug' => $slug, 'github_full_name' => $slug, 'git_url' => "https://github.com/{$slug}.git"]);
    }
});

function mixExtra(string $repo, string $role = 'changes'): array
{
    return ['repo' => $repo, 'role' => $role];
}

function mixRefusal(callable $call): string
{
    try {
        $call();
    } catch (ValidationException $exception) {
        return (string) collect($exception->errors())->flatten()->first();
    }

    return '';
}

it('keeps one public repo as a limited thread and private repos as they are', function () {
    $mix = app(RepositoryMix::class);

    expect($mix->arrange('acme/open', []))->toBe(['primary' => 'acme/open', 'extras' => []])
        ->and($mix->arrange('acme/inner', [mixExtra('acme/vault', 'context')]))->toBe(['primary' => 'acme/inner', 'extras' => [mixExtra('acme/vault', 'context')]]);
});

it('makes the first private repo the primary and the public one context, and keeps the order of the rest', function () {
    $mix = app(RepositoryMix::class);

    expect($mix->arrange('acme/open', [mixExtra('acme/inner'), mixExtra('acme/vault', 'context')]))->toBe([
        'primary' => 'acme/inner',
        'extras' => [mixExtra('acme/open', 'context'), mixExtra('acme/vault', 'context')],
    ])->and($mix->arrange('acme/inner', [mixExtra('acme/vault'), mixExtra('acme/open'), mixExtra('acme/ledger', 'context')]))->toBe([
        'primary' => 'acme/inner',
        'extras' => [mixExtra('acme/vault'), mixExtra('acme/open', 'context'), mixExtra('acme/ledger', 'context')],
    ]);
});

it('counts a repo of unknown visibility as public', function () {
    expect(app(RepositoryMix::class)->arrange('acme/unknown', [mixExtra('acme/inner')]))->toBe(['primary' => 'acme/inner', 'extras' => [mixExtra('acme/unknown', 'context')]])
        ->and(mixRefusal(fn () => app(RepositoryMix::class)->arrange('acme/unknown', [mixExtra('acme/open')])))->toBe('Start one thread for each public repo.');
});

it('refuses two public repos with or without private ones', function (array $extras) {
    expect(mixRefusal(fn () => app(RepositoryMix::class)->arrange('acme/open', $extras)))->toBe('Start one thread for each public repo.');
})->with([
    'two public' => [[['repo' => 'acme/also-open', 'role' => 'context']]],
    'two public and a private one' => [[['repo' => 'acme/inner', 'role' => 'changes'], ['repo' => 'acme/also-open', 'role' => 'context']]],
]);

it('arranges the repos of a thread started from the form, the app API and a teleport', function (string $way) {
    $user = User::factory()->create();
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $user->id]);
    $payload = ['repo' => 'acme/open', 'mode' => 'fix', 'description' => 'Change both', 'claude_account_id' => $account->id, 'repositories' => [mixExtra('acme/inner')]];
    $twoPublic = [...$payload, 'repositories' => [mixExtra('acme/also-open')]];

    if ($way === 'form') {
        $this->actingAs($user)->post(route('threads.store'), $twoPublic)->assertSessionHasErrors(['repos' => RepositoryMix::ONE_THREAD_EACH]);
        $this->actingAs($user)->post(route('threads.store'), $payload)->assertRedirect();
    } elseif ($way === 'api') {
        $headers = phoneHeadersFor($user) + ['Accept' => 'application/json'];
        $this->postJson('/api/app/v1/threads', [...$twoPublic, 'send_key' => '5f0c2d1e-3b4a-4c5d-8e6f-7a8b9c0d1e2f'], $headers)->assertUnprocessable()->assertJsonPath('details.errors.repos.0', RepositoryMix::ONE_THREAD_EACH);
        $this->postJson('/api/app/v1/threads', [...$payload, 'send_key' => '6a0c2d1e-3b4a-4c5d-8e6f-7a8b9c0d1e2f'], $headers)->assertCreated();
    } else {
        [$device, $token] = makeDevice();
        $entry = fn (string $repo, string $role): array => ['repo' => $repo, 'role' => $role, 'local_path' => "/Users/jane/{$repo}", 'branch' => 'main', 'on_default_branch' => true, 'head_sha' => 'abc123'];
        $begin = fn (array $repos, string $session) => $this->postJson('/api/cli/v1/teleports', ['direction' => 'up', 'session_id' => $session, 'title_hint' => 'Both', 'local_path' => '/Users/jane/open', 'repos' => $repos], cliHeaders($token));
        $begin([$entry('acme/open', 'primary'), $entry('acme/also-open', 'context')], 'c2c2c2c2-0000-4000-8000-0000000000a1')->assertStatus(422)->assertJsonPath('message', RepositoryMix::ONE_THREAD_EACH);
        $begin([$entry('acme/open', 'primary'), $entry('acme/inner', 'changes')], 'c2c2c2c2-0000-4000-8000-0000000000a2')->assertOk();
    }

    $thread = Thread::query()->withoutGlobalScopes()->latest('id')->firstOrFail();

    expect($thread->repo)->toBe('acme/inner')
        ->and($thread->hasPublicRepoLimits())->toBeFalse()
        ->and($thread->repositories()->orderBy('id')->get()->map(fn (ThreadRepository $row): array => [$row->repo, $row->role])->all())->toBe([['acme/inner', RepositoryRole::Primary], ['acme/open', RepositoryRole::Context]]);
})->with(['form', 'api', 'teleport']);

it('starts a thread of one public repo as a limited thread', function () {
    $user = User::factory()->create();
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $user->id]);

    $thread = app(ThreadStarter::class)->start($user, 'acme/open', TaskMode::Fix, 'Fix it', $account->id, null);

    expect($thread->hasPublicRepoLimits())->toBeTrue();
});

it('refuses a public repo with the role changes in a private thread', function () {
    $thread = Thread::factory()->create(['repo' => 'acme/inner']);
    $thread->repositories()->create(['repo' => 'acme/inner', 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace']);

    $outcome = app(AddRepository::class)->add($thread, 'acme/open', RepositoryRole::Changes, 'needs it');

    expect($outcome->status)->toBe('invalid')
        ->and($outcome->message)->toBe('acme/open counts as public. Add it with role context to read it, and give its work to a sub-thread.')
        ->and($thread->repositories()->where('repo', 'acme/open')->exists())->toBeFalse();
});

it('refuses the role change of a public repo from context to changes', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['repo' => 'acme/inner', 'owner_user_id' => $user->id, 'created_by_user_id' => $user->id]);
    $thread->repositories()->create(['repo' => 'acme/inner', 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace']);
    $row = $thread->repositories()->create(['repo' => 'acme/open', 'role' => RepositoryRole::Context, 'sandbox_path' => '/home/yak/extras/open']);

    $this->actingAs($user)->patch("/threads/{$thread->public_id}/repositories/{$row->id}", ['role' => 'changes'])
        ->assertSessionHasErrors(['role' => 'acme/open counts as public. Add it with role context to read it, and give its work to a sub-thread.']);

    expect($row->fresh()->role)->toBe(RepositoryRole::Context);
});

it('refuses a role change in a limited thread', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['repo' => 'acme/open', 'owner_user_id' => $user->id, 'created_by_user_id' => $user->id]);
    $row = $thread->repositories()->create(['repo' => 'acme/inner', 'role' => RepositoryRole::Context, 'sandbox_path' => '/home/yak/extras/inner']);

    $this->actingAs($user)->patch("/threads/{$thread->public_id}/repositories/{$row->id}", ['role' => 'changes'])
        ->assertSessionHasErrors(['role' => RepositoryMix::LIMITED_THREAD_HAS_NO_EXTRAS]);
});

it('refuses add_repository in a limited thread', function () {
    $thread = Thread::factory()->create(['repo' => 'acme/open']);

    $outcome = app(AddRepository::class)->add($thread, 'acme/inner', RepositoryRole::Context, '');

    expect($outcome->status)->toBe('invalid')->and($outcome->message)->toBe(RepositoryMix::LIMITED_THREAD_HAS_NO_EXTRAS);
});

it('gives an extra repo of a limited thread no setup', function () {
    $thread = Thread::factory()->create(['repo' => 'acme/open']);
    $row = $thread->repositories()->create(['repo' => 'acme/inner', 'role' => RepositoryRole::Context, 'sandbox_path' => '/home/yak/extras/inner']);

    $result = app(ExtraRepositorySetup::class)->setUp($thread, $row);

    expect($result->error)->toBe(RepositoryMix::LIMITED_THREAD_HAS_NO_EXTRAS)->and($row->fresh()->setup_error)->toBe(RepositoryMix::LIMITED_THREAD_HAS_NO_EXTRAS);
});

it('arranges the repos when a task waits for its repository and a channel reply picks several', function () {
    $task = YakTask::factory()->create(['repo' => 'unknown', 'session_id' => null]);
    $thread = Thread::factory()->create(['repo' => Thread::UNKNOWN_REPOSITORY]);
    $task->forceFill(['thread_id' => $thread->id])->save();

    expect(mixRefusal(fn () => RepoClarificationResolver::start($task, 'acme/open', ['acme/also-open'])))->toBe(RepositoryMix::ONE_THREAD_EACH);

    RepoClarificationResolver::start($task->fresh(), 'acme/open', ['acme/inner']);

    expect($thread->fresh()->repo)->toBe('acme/inner')
        ->and($thread->repositories()->where('repo', 'acme/open')->value('role'))->toBe(RepositoryRole::Context);
});

it('refuses a sub-thread in another repo from a limited thread, whatever the way it is spawned', function () {
    $parent = Thread::factory()->create(['repo' => 'acme/open', 'branch' => 'yak/parent']);
    $parent->repositories()->create(['repo' => 'acme/open', 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace']);

    $viaTool = app(YakToolRouter::class)->handle($parent, new YakToolCall('c1', 'spawn_thread', ['name' => 'docs', 'brief' => 'Read it.', 'kind' => 'research', 'repo' => 'acme/inner']));
    $direct = fn () => app(ChildSpawner::class)->spawn($parent, 'helper', 'Do it.', ThreadKind::Implement, null, repo: 'acme/inner');

    expect($viaTool->isError)->toBeTrue()->and($viaTool->content)->toContain(RepositoryMix::SUB_THREADS_STAY)
        ->and($direct)->toThrow(StackRuleViolation::class, RepositoryMix::SUB_THREADS_STAY)
        ->and(Thread::query()->where('parent_thread_id', $parent->id)->count())->toBe(0);
});

it('refuses a plan part in another repo from a limited thread', function () {
    Repository::factory()->public()->create(['slug' => 'acme/app']);
    $parent = planParent();

    proposePlan($parent, [planPart('api', ['repo' => 'acme/website'])]);

    expect(ThreadPlanPart::query()->sole()->start_error)->toBe(RepositoryMix::SUB_THREADS_STAY);
});

it('lets a private thread give a public repo to a limited sub-thread, and lets research read it', function () {
    $parent = planParent();
    Repository::query()->where('slug', 'acme/website')->update(['github_visibility' => 'public']);

    $implement = app(ChildSpawner::class)->spawn($parent, 'helper', 'Do it.', ThreadKind::Implement, null, repo: 'acme/website');
    $research = app(ChildSpawner::class)->spawn($parent, 'reader', 'Read it.', ThreadKind::Research, null, repo: 'acme/website');

    expect($implement->hasPublicRepoLimits())->toBeTrue()
        ->and($research->repo)->toBe('acme/website')->and($research->hasPublicRepoLimits())->toBeFalse();

    proposePlan($parent, [planPart('site', ['repo' => 'acme/website'])]);

    expect(ThreadPlanPart::query()->sole()->start_error)->toBeNull();
});

it('tells a private thread to give the work of its public repo to a sub-thread', function () {
    $thread = Thread::factory()->create(['repo' => 'acme/inner']);
    $thread->repositories()->create(['repo' => 'acme/inner', 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace']);
    $thread->repositories()->create(['repo' => 'acme/open', 'role' => RepositoryRole::Context, 'sandbox_path' => '/home/yak/extras/open']);

    expect(ThreadRepositoryPrompt::section($thread))->toContain('acme/open is public on GitHub. It is for reading only. Give its work to a sub-thread.');
});

it('tells every thread with private access to keep private facts out of text for a public repo, also when no such repo is in the thread', function (bool $isChild) {
    $thread = $isChild ? Thread::factory()->child(Thread::factory()->create(['repo' => 'acme/inner']))->create(['repo' => 'acme/inner']) : Thread::factory()->create(['repo' => 'acme/inner']);
    $limited = Thread::factory()->create(['repo' => 'acme/open', 'has_public_repo_limits' => true]);
    $rule = 'Leave out everything private';

    expect(YakPromptBuilder::threadSystemPrompt(YakTask::factory()->create(['thread_id' => $thread->id]), $thread))->toContain($rule)
        ->and(YakPromptBuilder::threadSystemPrompt(YakTask::factory()->create(['thread_id' => $limited->id]), $limited))->not->toContain($rule);
})->with(['main thread' => false, 'sub-thread' => true]);

it('refuses a connection check on a public repo when saved', function () {
    $user = User::factory()->create();
    $check = ['connectionId' => 1, 'tool' => 'count', 'path' => 'n', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 5]];
    $automation = Automation::factory()->create(['created_by_user_id' => $user->id, 'repository' => 'acme/open', 'is_active' => false]);

    $this->actingAs($user)->patch(route('automations.update', $automation), ['check' => $check])->assertSessionHasErrors(['check' => RepositoryMix::AUTOMATION_CHECK]);

    $private = Automation::factory()->create(['created_by_user_id' => $user->id, 'repository' => 'acme/inner', 'is_active' => false, 'check' => $check]);
    $this->actingAs($user)->patch(route('automations.update', $private), ['repository' => 'acme/open'])->assertSessionHasErrors(['repository' => RepositoryMix::AUTOMATION_CHECK]);
});

it('fails the run of an automation with a connection check when its repo became public', function () {
    $person = User::factory()->create();
    $check = ['connectionId' => 1, 'tool' => 'count', 'path' => 'n', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 5]];
    $automation = Automation::factory()->active()->time()->create(['created_by_user_id' => $person->id, 'repository' => 'acme/open', 'check' => $check, 'claude_account_id' => ClaudeAccount::factory()->system()->create()->id]);

    $run = app(AutomationRunner::class)->start($automation, AutomationRunReason::Time);

    expect($run->state)->toBe(AutomationRunState::Failed)->and($run->headline)->toBe(RepositoryMix::AUTOMATION_CHECK)->and(Thread::query()->exists())->toBeFalse();
});

it('refuses to start a sub-thread of a limited thread in another repo', function () {
    $parent = Thread::factory()->create(['repo' => 'acme/open', 'branch' => 'yak/parent']);
    $child = Thread::factory()->child($parent)->create(['repo' => 'acme/inner']);
    YakTask::factory()->create(['thread_id' => $child->id]);

    app(ChildSpawner::class)->start($child);

    expect($child->fresh()->blocked_reason)->not->toBeNull()->and($child->runs()->exists())->toBeFalse();
});

function mixTeleportEntry(string $repo, string $role = 'changes'): array
{
    return ['repo' => $repo, 'role' => $role, 'local_path' => "/Users/jane/{$repo}", 'branch' => 'feature/x', 'head_sha' => 'abc123'];
}

function mixTeleportBegin(object $test, string $token, array $repos, string $session): TestResponse
{
    return $test->postJson('/api/cli/v1/teleports', ['direction' => 'up', 'session_id' => $session, 'title_hint' => 'Both', 'local_path' => '/Users/jane/x', 'repos' => $repos], cliHeaders($token));
}

it('gives the branch of the first entry to a thread whose repo is not in the upload only for a private repo', function (string $repo, bool $isGiven) {
    $entries = [['repo' => $repo, 'branch' => 'feature/x']];
    $completer = app(TeleportUpCompleter::class);

    expect((new ReflectionMethod($completer, 'firstEntryUnlessPublic'))->invoke($completer, $entries))->toBe($isGiven ? $entries[0] : null);
})->with([['acme/inner', true], ['acme/open', false]]);

it('keeps the repo of an existing thread as the primary when the upload lists it later', function () {
    [$device, $token] = makeDevice();
    $session = 'c2c2c2c2-0000-4000-8000-0000000000b1';
    mixTeleportBegin($this, $token, [mixTeleportEntry('acme/inner', 'primary')], $session)->assertOk();
    Teleport::query()->update(['state' => TeleportState::Cancelled]);

    mixTeleportBegin($this, $token, [mixTeleportEntry('acme/vault', 'primary'), mixTeleportEntry('acme/inner'), mixTeleportEntry('acme/ledger', 'context')], $session)->assertOk();

    $thread = Thread::query()->withoutGlobalScopes()->latest('id')->firstOrFail();

    expect($thread->repo)->toBe('acme/inner')
        ->and($thread->repositories()->orderBy('id')->pluck('repo')->all())->toBe(['acme/inner', 'acme/vault', 'acme/ledger']);
});

it('lets an upload without the repo of an existing thread through for private repos and refuses it when a public repo is in it', function () {
    [$device, $token] = makeDevice();
    $session = 'c2c2c2c2-0000-4000-8000-0000000000b2';
    mixTeleportBegin($this, $token, [mixTeleportEntry('acme/inner', 'primary')], $session)->assertOk();
    Teleport::query()->update(['state' => TeleportState::Cancelled]);

    mixTeleportBegin($this, $token, [mixTeleportEntry('acme/vault', 'primary'), mixTeleportEntry('acme/open', 'context')], $session)
        ->assertStatus(422)->assertJsonPath('message', 'This thread works in acme/inner, which is not in this upload. ' . RepositoryMix::ONE_THREAD_EACH);
    mixTeleportBegin($this, $token, [mixTeleportEntry('acme/vault', 'primary')], $session)->assertOk();
});

it('refuses a public primary for the new thread of a session whose closed thread had no limits', function () {
    [$device, $token] = makeDevice();
    $session = 'c2c2c2c2-0000-4000-8000-0000000000b3';
    mixTeleportBegin($this, $token, [mixTeleportEntry('acme/inner', 'primary')], $session)->assertOk();
    Teleport::query()->update(['state' => TeleportState::Cancelled]);
    Thread::query()->withoutGlobalScopes()->update(['status' => ThreadStatus::Closed]);

    mixTeleportBegin($this, $token, [mixTeleportEntry('acme/open', 'primary')], $session)
        ->assertStatus(422)->assertJsonPath('message', 'This session may hold private work and acme/open is public on GitHub. Start a separate thread for acme/open.');
});

it('checks the repo that arranging made the primary like any repo a person picks', function () {
    app()->instance(RepositoryAccess::class, new class extends RepositoryAccess
    {
        public function __construct() {}

        public function lookup(string $slug, RemoteAudience $audience): array
        {
            return ['result' => $this->check($slug), 'state' => 'ready'];
        }

        public function check(string $slug, ?Thread $thread = null): RepositoryAccessResult
        {
            $isUsable = Repository::selectable()->where('slug', $slug)->where('is_active', true)->exists();

            return new RepositoryAccessResult($isUsable, $isUsable ? null : "Install the Yak GitHub app on {$slug}, or ask an admin.");
        }
    });
    Repository::factory()->inactive()->create(['slug' => 'acme/retired']);
    $user = User::factory()->create();
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $user->id]);

    $starter = fn () => app(ThreadStarter::class)->start($user, 'acme/open', TaskMode::Fix, 'Fix it', $account->id, null, extraRepositories: [mixExtra('acme/retired')]);

    expect($starter)->toThrow(ValidationException::class)
        ->and(Thread::query()->count())->toBe(0);
});

it('looks up the account and the visibility of all repos with one query each', function () {
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    app(RepositoryMix::class)->arrange('acme/inner', [mixExtra('acme/vault'), mixExtra('acme/open', 'context'), mixExtra('acme/ledger')]);

    expect($queries)->toBe(2);
});

function mixThreadWithPublicChangesExtra(): Thread
{
    $thread = Thread::factory()->create(['repo' => 'acme/inner']);
    $thread->repositories()->create(['repo' => 'acme/inner', 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace', 'branch' => 'yak/x']);
    $thread->repositories()->create(['repo' => 'acme/vault', 'role' => RepositoryRole::Changes, 'sandbox_path' => '/home/yak/extras/vault', 'branch' => 'yak/x']);

    return $thread;
}

it('never pushes or opens a pull request for a second repo that is public or unknown, and still does for the primary', function () {
    $thread = mixThreadWithPublicChangesExtra();
    $ran = [];
    $run = function (string $name) use (&$ran): Closure {
        return function () use (&$ran, $name): void {
            $ran[] = $name;
        };
    };

    expect(ThreadPublishGuard::publish($thread, $run('primary'), 'acme/inner'))->toBeTrue()
        ->and(ThreadPublishGuard::publish($thread, $run('private extra'), 'acme/vault'))->toBeTrue();

    Repository::query()->where('slug', 'acme/vault')->update(['github_visibility' => GitHubVisibility::Public]);
    expect(ThreadPublishGuard::publish($thread, $run('public extra'), 'acme/vault'))->toBeFalse();

    Repository::query()->where('slug', 'acme/vault')->update(['github_visibility' => null]);
    expect(ThreadPublishGuard::publish($thread, $run('unknown extra'), 'acme/vault'))->toBeFalse();

    Repository::query()->where('slug', 'acme/vault')->update(['github_visibility' => GitHubVisibility::Private]);
    expect(ThreadPublishGuard::publish($thread, $run('known private again'), 'acme/vault'))->toBeTrue()
        ->and($ran)->toBe(['primary', 'private extra', 'known private again']);
});

it('makes a second repo that became public context only in the open threads without limits', function () {
    $thread = mixThreadWithPublicChangesExtra();
    $limited = Thread::factory()->create(['repo' => 'acme/open']);
    $limitedRow = $limited->repositories()->create(['repo' => 'acme/vault', 'role' => RepositoryRole::Changes, 'sandbox_path' => '/home/yak/extras/vault']);
    $repository = Repository::query()->where('slug', 'acme/vault')->firstOrFail();
    $repository->update(['github_visibility' => GitHubVisibility::Public]);

    app(DemoteExtrasOfPublicRepo::class)->handle(new RepositoryBecamePublic($repository));

    $row = $thread->repositories()->where('repo', 'acme/vault')->sole();

    expect($row->role)->toBe(RepositoryRole::Context)->and($row->branch)->toBeNull()
        ->and($thread->repositories()->where('repo', 'acme/inner')->value('role'))->toBe(RepositoryRole::Primary)
        ->and($limitedRow->fresh()->role)->toBe(RepositoryRole::Changes);
});

it('never continues a check run in a thread with limits, or in a thread of another repo than the automation has now', function (string $change) {
    $person = User::factory()->create();
    $check = ['connectionId' => 1, 'tool' => 'count', 'path' => 'n', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 5]];
    $automation = Automation::factory()->active()->time()->create(['created_by_user_id' => $person->id, 'repository' => 'acme/inner', 'check' => $check, 'claude_account_id' => ClaudeAccount::factory()->system()->create()->id]);
    $first = app(AutomationRunner::class)->start($automation, AutomationRunReason::Time);
    $first->update(['state' => AutomationRunState::Result, 'finished_at' => now()]);

    if ($change === 'limits') {
        Thread::query()->withoutGlobalScopes()->whereKey($first->thread_id)->toBase()->update(['has_public_repo_limits' => true]);
    } else {
        $automation->update(['repository' => 'acme/vault']);
    }

    $second = app(AutomationRunner::class)->start($automation->refresh(), AutomationRunReason::Time);

    expect($second->state)->toBe(AutomationRunState::Running)->and($second->thread_id)->not->toBe($first->thread_id);
})->with(['limits', 'repo']);

it('says why a sub-thread of a limited parent in another repo cannot work', function () {
    $parent = Thread::factory()->create(['repo' => 'acme/open']);
    $child = Thread::factory()->child($parent)->create(['repo' => 'acme/inner', 'blocked_reason' => ThreadBlockReason::RepositoryBecamePublic, 'blocked_at' => now()]);

    expect(ThreadNoticeData::for($child)['body'] ?? null)->toBe(RepositoryMix::SUB_THREADS_STAY);
});

it('answers a repeated begin call with the roles that the open teleport stored', function () {
    [$device, $token] = makeDevice();
    $session = 'c2c2c2c2-0000-4000-8000-0000000000c1';
    $repos = [mixTeleportEntry('acme/inner', 'primary'), mixTeleportEntry('acme/open')];

    $first = mixTeleportBegin($this, $token, $repos, $session)->assertOk();
    $again = mixTeleportBegin($this, $token, $repos, $session)->assertOk();

    expect($first->json('repos.1.role'))->toBe('context')
        ->and($again->json('resumed'))->toBeTrue()
        ->and($again->json('repos.1.repo'))->toBe('acme/open')
        ->and($again->json('repos.1.role'))->toBe('context');
});

it('demotes the second repos on the queue, for every thread whoever is signed in, and goes on after a failed row', function () {
    expect(DemoteExtrasOfPublicRepo::class)->toImplement(ShouldQueue::class);

    $hidden = Thread::factory()->private()->create(['repo' => 'acme/inner', 'owner_user_id' => User::factory()->create()->id]);
    $second = mixThreadWithPublicChangesExtra();
    $hiddenRow = $hidden->repositories()->create(['repo' => 'acme/vault', 'role' => RepositoryRole::Changes, 'sandbox_path' => '/home/yak/extras/vault']);
    $repository = Repository::query()->where('slug', 'acme/vault')->firstOrFail();
    $repository->update(['github_visibility' => GitHubVisibility::Public]);
    $this->actingAs(User::factory()->create());

    app(DemoteExtrasOfPublicRepo::class)->handle(new RepositoryBecamePublic($repository));

    expect($hiddenRow->fresh()->role)->toBe(RepositoryRole::Context)
        ->and($second->repositories()->where('repo', 'acme/vault')->value('role'))->toBe(RepositoryRole::Context);

    $hiddenRow->update(['role' => RepositoryRole::Changes]);
    $second->repositories()->where('repo', 'acme/vault')->update(['role' => RepositoryRole::Changes]);
    $failing = new class extends ThreadRepositoryRoles
    {
        public bool $hasFailed = false;

        public function demote(ThreadRepository $repository): ThreadRepository
        {
            if (! $this->hasFailed) {
                $this->hasFailed = true;

                throw new RuntimeException('one row fails');
            }

            return parent::demote($repository);
        }
    };

    expect(fn () => (new DemoteExtrasOfPublicRepo($failing))->handle(new RepositoryBecamePublic($repository)))->toThrow(RuntimeException::class)
        ->and(mixContextRowCount())->toBe(1);
});

function mixContextRowCount(): int
{
    return ThreadRepository::query()->where('repo', 'acme/vault')->where('role', RepositoryRole::Context)->count();
}

it('removes the previews of a repo that became public whoever is signed in', function () {
    $repository = Repository::query()->where('slug', 'acme/vault')->firstOrFail();
    $thread = Thread::factory()->private()->create(['repo' => 'acme/vault', 'owner_user_id' => User::factory()->create()->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/vault']);
    $deployment = BranchDeployment::factory()->create(['repository_id' => $repository->id, 'yak_task_id' => $task->id]);
    $this->actingAs(User::factory()->create());

    app(DestroyPreviewsOfPublicRepo::class)->handle(new RepositoryBecamePublic($repository));

    Queue::assertPushed(DestroyDeploymentJob::class, fn (DestroyDeploymentJob $job): bool => $job->deploymentId === $deployment->id);
});
