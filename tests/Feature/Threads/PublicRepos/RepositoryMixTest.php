<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\DataTransferObjects\YakToolCall;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\ThreadKind;
use App\Exceptions\StackRuleViolation;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\AutomationRunner;
use App\Services\RepoClarificationResolver;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\Repos\AddRepository;
use App\Services\Threads\Repos\ExtraRepositorySetup;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\Repos\ThreadRepositoryPrompt;
use App\Services\Threads\ThreadStarter;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

require_once __DIR__ . '/../../../Support/PlanHelpers.php';

beforeEach(function () {
    Queue::fake();
    app()->instance(RepositoryAccess::class, new class extends RepositoryAccess
    {
        public function __construct() {}

        public function check(string $slug): RepositoryAccessResult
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
        ->and($outcome->message)->toBe('acme/open is public on GitHub. Add it with role context to read it, and give its work to a sub-thread.')
        ->and($thread->repositories()->where('repo', 'acme/open')->exists())->toBeFalse();
});

it('refuses the role change of a public repo from context to changes', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['repo' => 'acme/inner', 'owner_user_id' => $user->id, 'created_by_user_id' => $user->id]);
    $thread->repositories()->create(['repo' => 'acme/inner', 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace']);
    $row = $thread->repositories()->create(['repo' => 'acme/open', 'role' => RepositoryRole::Context, 'sandbox_path' => '/home/yak/extras/open']);

    $this->actingAs($user)->patch("/threads/{$thread->public_id}/repositories/{$row->id}", ['role' => 'changes'])
        ->assertSessionHasErrors(['role' => 'acme/open is public on GitHub. Add it with role context to read it, and give its work to a sub-thread.']);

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

it('sends a public repo to a separate thread when a private thread would build in it, and lets research read it', function () {
    $parent = planParent();
    Repository::query()->where('slug', 'acme/website')->update(['github_visibility' => 'public']);
    $implement = fn () => app(ChildSpawner::class)->spawn($parent, 'helper', 'Do it.', ThreadKind::Implement, null, repo: 'acme/website');

    expect($implement)->toThrow(StackRuleViolation::class, 'Start a separate thread for acme/website.');

    $research = app(ChildSpawner::class)->spawn($parent, 'reader', 'Read it.', ThreadKind::Research, null, repo: 'acme/website');

    expect($research->repo)->toBe('acme/website');

    proposePlan($parent, [planPart('site', ['repo' => 'acme/website'])]);

    expect(ThreadPlanPart::query()->sole()->start_error)->toBe('Start a separate thread for acme/website.');
});

it('tells a private thread to give the work of its public repo to a sub-thread', function () {
    $thread = Thread::factory()->create(['repo' => 'acme/inner']);
    $thread->repositories()->create(['repo' => 'acme/inner', 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace']);
    $thread->repositories()->create(['repo' => 'acme/open', 'role' => RepositoryRole::Context, 'sandbox_path' => '/home/yak/extras/open']);

    expect(ThreadRepositoryPrompt::section($thread))->toContain('acme/open is public on GitHub. It is for reading only. Give its work to a sub-thread.');
});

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
