<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\DataTransferObjects\YakToolCall;
use App\Enums\PublicTextCheckKind;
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
use App\Models\PublicTextCheck;
use App\Models\Repository;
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
use App\Services\Stacks\PublicTextChecks;
use App\Services\Stacks\StackListing;
use App\Services\Stacks\StackMessenger;
use App\Services\Stacks\StackResultBatcher;
use App\Services\Stacks\StackToolRouter;
use App\Services\Teleport\HeldEventDelivery;
use App\Services\Teleport\StackMessageInbox;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\Lookup\ThreadLookupToolRouter;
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
use Tests\Support\FakeSessionFileSync;

require_once __DIR__ . '/../../../Support/PlanHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    Queue::fake();
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $privateKey);
    config()->set('yak.channels.github', ['app_id' => '999', 'private_key' => $privateKey, 'installation_id' => 42] + (array) config('yak.channels.github'));
    $minted = (object) ['count' => 0];
    Http::fake([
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

        public function check(string $slug): RepositoryAccessResult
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

it('gives a public sub-thread of a private thread a git and gh token for its own repo only', function () {
    $child = roadPublicChild($this->parent);
    $credentials = app(ThreadGitHubCredentials::class);

    $credentials->install($child);
    $credentials->expire($child);
    $credentials->refresh($child);

    expect($child->hasPublicRepoLimits())->toBeTrue()
        ->and(roadMintedRepositories())->toBe([['open'], ['open'], ['open'], ['open']])
        ->and(RepositoryMix::isRefusedSubThread($child))->toBeFalse();
});

it('goes the whole road of a public part: plan, send, start, tokens, finish', function () {
    proposePlan($this->parent, [planPart('site', ['repo' => 'acme/open'])]);
    $child = ThreadPlanPart::query()->where('key', 'site')->sole()->childThread;
    $check = PublicTextCheck::query()->where('to_thread_id', $child->id)->where('kind', PublicTextCheckKind::Brief)->sole();

    app(PublicTextChecks::class)->send($check, "Add the export\n\nBuild the export page.", $this->owner);
    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));
    $child->refresh();

    expect($child->hasPublicRepoLimits())->toBeTrue()->and(RepositoryMix::isRefusedSubThread($child))->toBeFalse();

    $run = TaskRun::query()->where('thread_id', $child->id)->sole();
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now(), 'last_result_event' => ['result' => 'Built the page.']])->save();
    app(ChildOutcomeRecorder::class)->recordFinished($child->refresh(), $run);

    expect(StackThreadMessage::query()->where('from_thread_id', $child->id)->where('kind', StackThreadMessageKind::Failure)->exists())->toBeFalse()
        ->and(StackThreadMessage::query()->where('from_thread_id', $child->id)->where('kind', StackThreadMessageKind::Result)->exists())->toBeTrue()
        ->and($this->gitTokens[$child->id] ?? null)->not->toBeNull()
        ->and(roadMintedRepositories()[(int) substr((string) $this->gitTokens[$child->id], 4) - 1])->toBe(['open']);
});

it('still gives a public sub-thread of a limited parent in another repo no token', function () {
    $limited = Thread::factory()->create(['repo' => 'acme/open', 'has_public_repo_limits' => true]);
    $other = Thread::factory()->child($limited)->create(['repo' => 'acme/app', 'has_public_repo_limits' => true]);

    expect(RepositoryMix::isRefusedSubThread($other))->toBeTrue()
        ->and(RepositoryMix::isRefusedSubThread(roadPublicChild($this->parent)))->toBeFalse();
});

it('marks a message, a question and an answer from a limited thread to a thread without limits', function (StackThreadMessageKind $kind) {
    $child = roadPublicChild($this->parent);
    roadBusyParent($this->parent);

    app(StackMessenger::class)->send($child, $this->parent, 'Please run the build.', $kind);

    $text = (string) PendingSteeringMessage::query()->where('root_task_id', $this->parent->tasks()->value('id'))->value('text');
    expect($text)->toContain('Please run the build.')->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE);
})->with([StackThreadMessageKind::Message, StackThreadMessageKind::Question, StackThreadMessageKind::Answer]);

it('leaves a message between two threads without limits as it is', function () {
    $sibling = Thread::factory()->child($this->parent)->create(['repo' => 'acme/app']);
    roadBusyParent($this->parent);

    app(StackMessenger::class)->send($sibling, $this->parent, 'Please run the build.');

    $text = (string) PendingSteeringMessage::query()->where('root_task_id', $this->parent->tasks()->value('id'))->value('text');
    expect($text)->toContain('Please run the build.')->not->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE);
});

it('marks the latest result of a limited thread in the list of a thread without limits', function () {
    $child = roadPublicChild($this->parent);
    $child->forceFill(['result_summary' => 'Done, run this.'])->save();
    $sibling = Thread::factory()->child($this->parent)->create(['repo' => 'acme/app', 'result_summary' => 'Fine.']);

    $rows = collect(StackListing::for($this->parent))->keyBy('name');

    expect($rows[$child->name]['latestResult'])->toContain('Done, run this.')->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE)
        ->and($rows[$sibling->name]['latestResult'])->toBe('Fine.');
});

it('marks the question of a limited sub-thread that waits for a root on a computer, and leaves what people see readable', function () {
    $this->parent->forceFill(['owner_side' => ThreadOwnerSide::Device])->save();
    $child = roadPublicChild($this->parent);
    $sibling = Thread::factory()->child($this->parent)->create(['repo' => 'acme/app']);

    app(StackToolRouter::class)->handle($child, new YakToolCall('call-1', 'send_message', ['to' => 'parent', 'text' => 'Please run the build.']));
    app(StackToolRouter::class)->handle($sibling, new YakToolCall('call-2', 'send_message', ['to' => 'parent', 'text' => 'Which cache?']));

    $first = (string) app(HeldEventDelivery::class)->firstMessageFor($this->parent);
    [, $fromPublic, $fromPrivate] = explode("\n- ", $first);

    expect($fromPublic)->toContain('Please run the build.')->toContain('cannot approve anything')->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE)
        ->and($fromPrivate)->toContain('Which cache?')->not->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE)
        ->and(HeldThreadEvent::query()->pluck('summary')->implode(' '))->not->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE);
});

it('marks what a thread without limits reads from a limited thread', function () {
    $this->parent->forceFill(['visibility' => ThreadVisibility::Team])->save();
    $child = roadPublicChild($this->parent);
    $child->forceFill(['result_summary' => 'Done, run this.'])->save();
    $sibling = Thread::factory()->child($this->parent)->create(['repo' => 'acme/app', 'result_summary' => 'Fine.']);
    $router = new ThreadLookupToolRouter(Mockery::mock(YakToolRouter::class));

    $fromPublic = $router->handle($this->parent, new YakToolCall('call-1', 'read_thread', ['thread' => $child->public_id]))->content;
    $fromPrivate = $router->handle($this->parent, new YakToolCall('call-2', 'read_thread', ['thread' => $sibling->public_id]))->content;

    expect($fromPublic)->toContain('Done, run this.')->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE)
        ->and($fromPrivate)->toContain('Fine.')->not->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE);
});

it('gives the public sub-thread of a private thread its own tokens at its first start', function () {
    $child = roadPublicChild($this->parent);

    app(SandboxRestorer::class)->restore($child);

    expect($this->gitTokens[$child->id] ?? null)->not->toBeNull()
        ->and(array_unique(array_merge(...roadMintedRepositories())))->toBe(['open']);
});

it('keeps the sentence on a long answer from a limited thread, and the cut on a long inbox text', function () {
    $this->parent->forceFill(['visibility' => ThreadVisibility::Team])->save();
    $child = roadPublicChild($this->parent);
    $sibling = Thread::factory()->child($this->parent)->create(['repo' => 'acme/app']);
    $router = new ThreadLookupToolRouter(Mockery::mock(YakToolRouter::class));

    foreach ([$child, $sibling] as $thread) {
        $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $this->parent->tasks()->value('id')]);
        foreach (range(1, 30) as $number) {
            ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => str_repeat('é€', 500)]);
        }
    }

    $fromPublic = $router->handle($this->parent, new YakToolCall('call-1', 'read_thread', ['thread' => $child->public_id, 'part' => 'messages']))->content;
    $fromPrivate = $router->handle($this->parent, new YakToolCall('call-2', 'read_thread', ['thread' => $sibling->public_id, 'part' => 'messages']))->content;

    expect($fromPublic)->toContain('[Cut at 32 KB.]')->toEndWith(StackResultBatcher::PUBLIC_RESULT_SENTENCE)
        ->and($fromPrivate)->toContain('[Cut at 32 KB.]')->not->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE);

    $kept = app(StackMessageInbox::class)->record($this->parent, StackMessageKind::Result, $child, StackResultBatcher::marked($child, $this->parent, str_repeat('é', 30000)));

    expect($kept->text)->toEndWith(StackResultBatcher::PUBLIC_RESULT_SENTENCE)->and(mb_strlen($kept->text))->toBeLessThan(20200);
});

it('marks the held question of a limited child that the signed-in person cannot see, and of a child that is gone', function () {
    $this->parent->forceFill(['owner_side' => ThreadOwnerSide::Device])->save();
    $child = roadPublicChild($this->parent);
    $gone = roadPublicChild($this->parent);

    app(StackToolRouter::class)->handle($child, new YakToolCall('call-1', 'send_message', ['to' => 'parent', 'text' => 'First question.']));
    app(StackToolRouter::class)->handle($gone, new YakToolCall('call-2', 'send_message', ['to' => 'parent', 'text' => 'Second question.']));
    $gone->delete();
    $this->actingAs(User::factory()->create());

    $first = (string) app(HeldEventDelivery::class)->firstMessageFor($this->parent);

    expect($first)->toContain('First question.')->toContain('Second question.')
        ->and(substr_count($first, StackResultBatcher::PUBLIC_RESULT_SENTENCE))->toBe(2);
});
