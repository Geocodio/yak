<?php

use App\Enums\RepositoryPermission;
use App\Enums\ThreadSandboxState;
use App\Jobs\WakeThreadSandboxJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffFile;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

// The files, changes and environment routes of one thread, for the web and the app API.

beforeEach(function () {
    $this->sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $this->sandboxes);
    $this->owner = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/widgets']);
    $this->thread = Thread::factory()->private($this->owner)->create(['sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/widgets']);
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/widgets']);
    $diff = ThreadDiff::factory()->for($this->thread)->create();
    $this->fileId = ThreadDiffFile::factory()->for($diff, 'diff')->create()->id;

    $save = ['scope' => 'repo', 'path' => 'a.png', 'content' => 'x', 'base_sha256' => ''];
    $repo = ['scope' => 'repo', 'path' => 'a.png'];
    $sandbox = ['scope' => 'sandbox', 'path' => '/home/yak/a.png'];

    /** @return array<string, array{0: string, 1: string, 2?: array<string, string>}> */
    $this->webRoutes = fn (string $thread): array => [
        'tree' => ['GET', route('threads.files.tree', [$thread, ...$repo])],
        'sandbox tree' => ['GET', route('threads.files.tree', [$thread, 'scope' => 'sandbox'])],
        'content' => ['GET', route('threads.files.show', [$thread, ...$repo])],
        'sandbox content' => ['GET', route('threads.files.show', [$thread, ...$sandbox])],
        'image' => ['GET', route('threads.files.image', [$thread, ...$repo])],
        'sandbox image' => ['GET', route('threads.files.image', [$thread, ...$sandbox])],
        'save' => ['PUT', route('threads.files.update', $thread), $save],
        'diff' => ['GET', route('threads.diff.show', $thread)],
        'diff file' => ['GET', route('threads.diff.files.show', [$thread, $this->fileId])],
        'environment' => ['GET', route('threads.environment.show', $thread)],
    ];
    $this->appRoutes = fn (string $thread): array => [
        'app tree' => ['GET', "/api/app/v1/threads/{$thread}/files?scope=repo"],
        'app sandbox tree' => ['GET', "/api/app/v1/threads/{$thread}/files?scope=sandbox"],
        'app search' => ['GET', "/api/app/v1/threads/{$thread}/files/search?scope=repo&q=a"],
        'app content' => ['GET', "/api/app/v1/threads/{$thread}/files/content?scope=repo&path=a.png"],
        'app sandbox content' => ['GET', "/api/app/v1/threads/{$thread}/files/content?scope=sandbox&path=/home/yak/a.png"],
        'app save' => ['PUT', "/api/app/v1/threads/{$thread}/files/content", $save],
        'app diff' => ['GET', "/api/app/v1/threads/{$thread}/diff"],
        'app diff file' => ['GET', "/api/app/v1/threads/{$thread}/diff/files/{$this->fileId}"],
        'app environment' => ['GET', "/api/app/v1/threads/{$thread}/environment"],
    ];

    /** Every route, as this person: the web with a session, the app API with a phone. */
    $this->answers = function (User $user, string $thread): array {
        $answers = [];

        foreach (['webRoutes' => [], 'appRoutes' => phoneHeadersFor($user)] as $group => $headers) {
            Auth::forgetGuards();

            if ($group === 'webRoutes') {
                $this->actingAs($user);
            }

            foreach (($this->{$group})($thread) as $name => $request) {
                $response = $this->json($request[0], $request[1], $request[2] ?? [], $headers);
                $body = $response->baseResponse->getContent();
                $answers[$name] = [$response->status(), str_replace([$thread, $this->thread->public_id], 'THREAD', (string) ($response->json('message') ?? $body))];
            }
        }

        return $answers;
    };
});

it('answers every route of a hidden thread exactly like a missing one', function (Closure $viewer) {
    $user = $viewer->call($this);
    $missing = ($this->answers)($user, 'zzzzzzzz');
    $hidden = ($this->answers)($user, $this->thread->public_id);

    expect($hidden)->toHaveCount(19)->toBe($missing)
        ->and(array_unique(array_column($hidden, 0)))->toBe([404])
        ->and($this->sandboxes->calls)->toBe([]);
})->with([
    'another person, private thread' => [fn () => User::factory()->create()],
    'an administrator, private thread' => [function () {
        $admin = User::factory()->create();
        config(['claude-accounts.admin_user_ids' => [$admin->id]]);

        return $admin;
    }],
    'the owner without access to the repository' => [function () {
        askGitHubWhoOpensRepositories();
        Repository::query()->update(['github_visibility' => 'private']);
        letOpen(Repository::query()->where('slug', 'acme/widgets')->sole(), RepositoryPermission::Write, User::factory()->create());

        return $this->owner;
    }],
]);

it('lets the owner and a person it is shared with reach every route', function () {
    $shared = shareThreadWith($this->thread, $this->owner);
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);

    foreach ([$this->owner, $shared] as $user) {
        $statuses = array_map(fn (array $answer): int => $answer[0], ($this->answers)($user, $this->thread->public_id));

        expect(array_values(array_unique($statuses)))->toEqualCanonicalizing([200, 409]);
    }
});

it('asks whether the person can see the thread on each route, not only when it looks the thread up', function () {
    app()->instance(ThreadAccess::class, new class extends ThreadAccess
    {
        public function canSee(?User $user, Thread $thread): bool
        {
            return false;
        }
    });

    // A removed sandbox, so a route that lets the person through runs nothing and answers 409 or 200.
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);
    $answers = ($this->answers)($this->owner, $this->thread->public_id);
    // The app API's file reads rest on the thread lookup alone.
    unset($answers['app tree'], $answers['app sandbox tree'], $answers['app search'], $answers['app content'], $answers['app sandbox content']);

    expect(array_map(fn (array $answer): int => $answer[0], $answers))->each->toBe(404);
});

it('keeps the whole sandbox, edits and wakes for people who can drive', function () {
    Queue::fake();
    app()->instance(ThreadAccess::class, new class extends ThreadAccess
    {
        public function canDrive(?User $user, Thread $thread): bool
        {
            return false;
        }
    });
    $this->sandboxes->queueExecResult(Process::result("2\n" . base64_encode('hi') . "\n-\n"));
    $this->sandboxes->queueExecResult(Process::result("2\n" . base64_encode('hi') . "\n-\n"));
    $this->actingAs($this->owner);
    $web = ($this->webRoutes)($this->thread->public_id);
    $app = ($this->appRoutes)($this->thread->public_id);

    foreach (['sandbox tree', 'sandbox content', 'sandbox image', 'save'] as $name) {
        $this->json($web[$name][0], $web[$name][1], $web[$name][2] ?? [])->assertForbidden();
    }

    $this->getJson($web['content'][1])->assertOk()->assertJsonPath('canEdit', false);

    Auth::forgetGuards();
    $headers = phoneHeadersFor($this->owner);

    foreach (['app sandbox tree', 'app sandbox content', 'app save'] as $name) {
        $this->json($app[$name][0], $app[$name][1], $app[$name][2] ?? [], $headers)->assertForbidden();
    }

    $this->getJson($app['app content'][1], $headers)->assertOk()->assertJsonPath('canEdit', false);
    expect($this->sandboxes->calls)->toHaveCount(2);

    Auth::forgetGuards();
    $this->actingAs($this->owner);
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Paused]);
    $this->getJson($web['tree'][1])->assertStatus(409)->assertExactJson(['state' => 'waking', 'waitingForSlot' => false, 'restoring' => false]);
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);
    $this->getJson($web['tree'][1])->assertStatus(409)->assertExactJson(['state' => 'destroyed', 'canRestore' => false]);

    Queue::assertNotPushed(WakeThreadSandboxJob::class);
});

it('asks a guest to sign in', function () {
    foreach (($this->webRoutes)($this->thread->public_id) as $request) {
        $this->json($request[0], $request[1], $request[2] ?? [])->assertUnauthorized();
    }
});
