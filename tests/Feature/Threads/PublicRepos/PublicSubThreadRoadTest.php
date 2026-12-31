<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\DataTransferObjects\YakToolCall;
use App\Enums\StackMessageKind;
use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Jobs\StartChildThreadJob;
use App\Models\ClaudeAccount;
use App\Models\HeldThreadEvent;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StackMessage;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\RemoteAudience;
use App\Services\Ssh\SandboxAuthorizedKeys;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Stacks\ChildSpawner;
use App\Services\Stacks\StackListing;
use App\Services\Stacks\StackMessenger;
use App\Services\Stacks\StackResultBatcher;
use App\Services\Stacks\StackToolRouter;
use App\Services\Teleport\HeldEventDelivery;
use App\Services\Teleport\StackMessageInbox;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\SandboxAddress;
use App\Services\Threads\SandboxRestorer;
use App\Services\Threads\YakToolRouter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakeSessionFileSync;

require_once __DIR__ . '/../../../Support/PlanHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    Queue::fake();
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $privateKey = testRsaKey();
    config()->set('yak.channels.github', ['app_id' => '999', 'private_key' => $privateKey, 'installation_id' => 42] + (array) config('yak.channels.github'));
    $minted = (object) ['count' => 0];
    Http::fake([
        ...settingsBaselineGitHubFakes(),
        'api.github.com/repos/acme/open/git/trees/*' => Http::response(['tree' => [], 'truncated' => false]),
        'api.github.com/installation/token' => Http::response('', 204),
        'api.github.com/app/installations/42/access_tokens' => fn (Request $request) => Http::response(isset($request['repositories']) ? [
            'token' => 'ghs_' . ++$minted->count,
            'repository_selection' => 'selected',
            'repositories' => array_map(fn (string $name): array => ['name' => $name], $request['repositories']),
            'permissions' => $request['permissions'],
        ] : ['token' => 'ghs_installation', 'expires_at' => now()->addHour()->toIso8601String()], 201),
        'api.github.com/app/installations/42' => Http::response(['account' => ['login' => 'acme'], 'permissions' => ['contents' => 'write', 'metadata' => 'read', 'issues' => 'write']]),
        'api.github.com/installation/repositories*' => Http::response(['total_count' => 2, 'repositories' => [
            ['id' => 1, 'full_name' => 'acme/app', 'name' => 'app', 'default_branch' => 'main', 'clone_url' => 'https://github.com/acme/app.git', 'private' => true],
            ['id' => 2, 'full_name' => 'acme/open', 'name' => 'open', 'default_branch' => 'main', 'clone_url' => 'https://github.com/acme/open.git', 'private' => false],
        ]]),
    ]);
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
    Process::fake(['*' => Process::result()]);
    $this->gitTokens = [];
    $tokens = &$this->gitTokens;
    $sandboxes = Mockery::mock(IncusThreadSandboxManager::class)->shouldIgnoreMissing();
    $sandboxes->shouldReceive('availableMemoryBytes', 'totalMemoryBytes')->andReturn(64 * 1024 ** 3);
    $sandboxes->shouldReceive('cpuCores')->andReturn(16);
    $sandboxes->shouldReceive('copyFrom')->andThrow(new RuntimeException('no copy'));
    $sandboxes->shouldReceive('exec')->andReturnUsing(function (Thread $thread, array $command, ?string $stdin = null) use (&$tokens) {
        if (end($command) === '/home/yak/.config/yak/git-token') {
            $tokens[$thread->id] = $command[0] === 'rm' ? null : $stdin;
        }

        return $command === SandboxAddress::COMMAND ? Process::result("2: eth0    inet 10.100.0.2/24 scope global eth0\n") : Process::result();
    });
    app()->instance(SandboxManager::class, $sandboxes);
    $this->mock(SandboxAuthorizedKeys::class)->shouldReceive('sync');
    Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app', 'is_active' => true]);
    Repository::factory()->public()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open', 'is_active' => true]);
    $this->owner = User::factory()->create();
    $this->parent = Thread::factory()->private($this->owner)->create(['repo' => 'acme/app', 'branch' => 'yak/parent', 'claude_account_id' => ClaudeAccount::factory()->create()->id]);
    ThreadRepository::factory()->create(['thread_id' => $this->parent->id, 'repo' => 'acme/app', 'role' => 'primary']);
    YakTask::factory()->create(['thread_id' => $this->parent->id]);
    $this->parent->forceFill(['sandbox_state' => ThreadSandboxState::Running])->save();
});

/** @return list<list<string>> the repositories named by each token request, in order */
function roadMintedRepositories(): array
{
    return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/access_tokens') && isset($request['repositories']))
        ->map(fn (array $pair): array => $pair[0]['repositories'])->values()->all();
}

/** A parent in the middle of a turn, so a message to it is steered into the queue. */
function roadBusyParent(Thread $parent): void
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('steer', 'queue')->andReturn(true)->byDefault();
    TaskRun::factory()->create(['thread_id' => $parent->id, 'yak_task_id' => $parent->tasks()->value('id'), 'turn_state' => TurnState::Running]);
}

function roadPublicChild(Thread $parent): Thread
{
    $child = Thread::factory()->child($parent)->create(['repo' => 'acme/open', 'has_public_repo_limits' => true, 'claude_account_id' => $parent->claude_account_id]);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/open', 'role' => 'primary']);

    return $child;
}

it('gives a public sub-thread of a private thread a git and gh token for its own repo only', function (): void {
    $child = roadPublicChild($this->parent);
    $credentials = app(ThreadGitHubCredentials::class);

    $credentials->install($child);
    $credentials->expire($child);
    $credentials->refresh($child);

    expect($child->hasPublicRepoLimits())->toBeTrue()
        ->and(roadMintedRepositories())->toBe([['open'], ['open'], ['open'], ['open']])
        ->and(RepositoryMix::isRefusedSubThread($child))->toBeFalse();

    app(SandboxRestorer::class)->restore($child);

    expect($this->gitTokens[$child->id] ?? null)->not->toBeNull()
        ->and(array_unique(array_merge(...roadMintedRepositories())))->toBe(['open']);
});

it('goes the whole road of a public part: plan, start, tokens, finish', function (): void {
    proposePlan($this->parent, [planPart('site', ['repo' => 'acme/open'])]);
    $child = ThreadPlanPart::query()->where('key', 'site')->sole()->childThread;

    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));
    $child->refresh();

    expect($child->hasPublicRepoLimits())->toBeTrue()->and(RepositoryMix::isRefusedSubThread($child))->toBeFalse();

    $run = TaskRun::query()->where('thread_id', $child->id)->sole();
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now(), 'last_result_event' => ['result' => 'Built the page.']])->save();
    app(ChildOutcomeRecorder::class)->recordFinished($child->refresh(), $run);

    expect(StackThreadMessage::query()->where('from_thread_id', $child->id)->pluck('kind')->all())->toBe([StackThreadMessageKind::Result])
        ->and($this->gitTokens[$child->id] ?? null)->not->toBeNull()
        ->and(roadMintedRepositories()[(int) substr((string) $this->gitTokens[$child->id], 4) - 1])->toBe(['open']);

    // The report that reaches the main thread says where it comes from.
    expect(ThreadTurnMessage::query()->pluck('text')->implode("\n"))->toContain('Built the page.')->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE);
});

it('marks the result of a public part that waits for a root on a computer', function (): void {
    $this->parent->forceFill(['owner_side' => ThreadOwnerSide::Device])->save();
    $child = roadPublicChild($this->parent);
    $run = TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => YakTask::factory()->create(['thread_id' => $child->id])->id, 'turn_state' => TurnState::Completed, 'finished_at' => now(), 'last_result_event' => ['result' => 'Built the page.']]);

    app(ChildOutcomeRecorder::class)->recordFinished($child, $run);

    expect(StackMessage::query()->where('thread_id', $this->parent->id)->sole()->text)->toContain('Built the page.')->toEndWith(StackResultBatcher::PUBLIC_RESULT_SENTENCE);
});

it('refuses a sub-thread of a limited parent only when it works in another repo', function (): void {
    $limit = fn (Thread $thread) => Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->update(['has_public_repo_limits' => true]);
    $limited = Thread::factory()->create(['repo' => 'Acme/Open']);
    $limit($limited);
    $other = Thread::factory()->child($limited->fresh())->create(['repo' => 'acme/app']);
    $limit($other);
    // The same repo, spelled differently.
    $same = Thread::factory()->child($limited->fresh())->create(['repo' => 'acme/open']);
    $limit($same);

    expect(RepositoryMix::isRefusedSubThread($other->fresh()))->toBeTrue()
        ->and(RepositoryMix::isRefusedSubThread($same->fresh()))->toBeFalse();
});

it('marks a message, a question and an answer from a limited thread, and no message between threads without limits', function (): void {
    $child = roadPublicChild($this->parent);
    $sibling = Thread::factory()->child($this->parent)->create(['repo' => 'acme/app']);
    roadBusyParent($this->parent);
    $texts = fn (): array => PendingSteeringMessage::query()->where('root_task_id', $this->parent->tasks()->value('id'))->orderBy('id')->pluck('text')->all();

    foreach ([StackThreadMessageKind::Message, StackThreadMessageKind::Question, StackThreadMessageKind::Answer] as $number => $kind) {
        app(StackMessenger::class)->send($child, $this->parent, "Run build {$number}.", $kind);

        expect($texts()[$number])->toContain("Run build {$number}.")->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE);
    }

    app(StackMessenger::class)->send($sibling, $this->parent, 'Please run the tests.');

    expect($texts()[3])->toContain('Please run the tests.')->not->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE);
});

it('marks what a thread without limits lists and reads from a limited thread', function (): void {
    $this->parent->forceFill(['visibility' => ThreadVisibility::Team])->save();
    $child = roadPublicChild($this->parent);
    $child->forceFill(['result_summary' => 'Done, run this.'])->save();
    $sibling = Thread::factory()->child($this->parent)->create(['repo' => 'acme/app', 'result_summary' => 'Fine.']);
    $router = app(YakToolRouter::class);
    $rows = collect(StackListing::for($this->parent))->keyBy('name');
    $read = fn (Thread $thread, array $extra = []): string => $router->handle($this->parent, new YakToolCall((string) Str::uuid(), 'read_thread', ['thread' => $thread->public_id, ...$extra]))->content;

    expect($rows[$child->name]['latestResult'])->toContain('Done, run this.')->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE)
        ->and($rows[$sibling->name]['latestResult'])->toBe('Fine.')
        ->and($read($child))->toContain('Done, run this.')->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE)
        ->and($read($sibling))->toContain('Fine.')->not->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE);

    // A long answer is cut in front of the sentence, never through it.
    foreach ([$child, $sibling] as $thread) {
        $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $this->parent->tasks()->value('id')]);
        foreach (range(1, 15) as $number) {
            ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => str_repeat('é€', 500)]);
        }
    }

    expect($read($child, ['part' => 'messages']))->toContain('[Cut at 32 KB.]')->toEndWith(StackResultBatcher::PUBLIC_RESULT_SENTENCE)
        ->and($read($sibling, ['part' => 'messages']))->toContain('[Cut at 32 KB.]')->not->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE);

    $kept = app(StackMessageInbox::class)->record($this->parent, StackMessageKind::Result, $child, StackResultBatcher::marked($child, $this->parent, str_repeat('é', 30000)));

    expect($kept->text)->toEndWith(StackResultBatcher::PUBLIC_RESULT_SENTENCE)->and(mb_strlen($kept->text))->toBeLessThan(20200);
});

it('marks the held question of a limited sub-thread for a root on a computer, also when the child is gone or unseen', function (): void {
    $this->parent->forceFill(['owner_side' => ThreadOwnerSide::Device])->save();
    $child = roadPublicChild($this->parent);
    $sibling = Thread::factory()->child($this->parent)->create(['repo' => 'acme/app']);
    $gone = roadPublicChild($this->parent);

    foreach ([[$child, 'First question.'], [$sibling, 'Which cache?'], [$gone, 'Second question.']] as $number => [$from, $text]) {
        app(StackToolRouter::class)->handle($from, new YakToolCall("call-{$number}", 'send_message', ['to' => 'parent', 'text' => $text]));
    }

    $gone->delete();
    $this->actingAs(User::factory()->create());

    $first = (string) app(HeldEventDelivery::class)->firstMessageFor($this->parent);
    [, $fromPublic, $fromPrivate, $fromGone] = explode("\n- ", $first);

    expect($fromPublic)->toContain('First question.')->toContain('cannot approve anything')->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE)
        ->and($fromPrivate)->toContain('Which cache?')->not->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE)
        ->and($fromGone)->toContain('Second question.')->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE)
        // What people see stays readable.
        ->and(HeldThreadEvent::query()->pluck('summary')->implode(' '))->not->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE);
});
