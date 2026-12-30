<?php

use App\Enums\SteeringMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadSandboxState;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\ThreadCardsData;
use App\Http\Resources\ThreadRequestData;
use App\Jobs\StopStackJob;
use App\Models\Device;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\SandboxRestorer;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../../../Support/AppApiHelpers.php';

beforeEach(function () {
    $this->withoutVite();
    $this->user = User::factory()->create();
    $this->task = YakTask::factory()->create(['repo' => 'unknown', 'started_by_user_id' => $this->user->id, 'description' => 'Fix the login bug']);
    $this->thread = app(ThreadFactory::class)->forRequestWithoutRepository($this->task);
    $this->path = "/threads/{$this->thread->public_id}";
    $this->actingAs($this->user);
});

function expectNoSandboxWork(Thread $thread): void
{
    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::None)
        ->and($thread->fresh()->sandbox_container)->toBeNull()
        ->and(app(SandboxManager::class)->calls)->toBe([]);
}

/** Puts the request on a question that offers this repository. */
function offerRepository(YakTask $task, string $slug): void
{
    Repository::factory()->create(['slug' => $slug, 'is_active' => true]);
    YakTask::query()->whereKey($task->id)->update(['status' => TaskStatus::AwaitingClarification, 'clarification_options' => json_encode([$slug])]);
}

it('starts with the unknown marker and no repository row, and takes the first repository attached', function () {
    expect($this->thread->repo)->toBe('unknown')
        ->and($this->thread->hasRepository())->toBeFalse()
        ->and($this->thread->repositories()->count())->toBe(0)
        ->and($this->task->fresh()->thread_id)->toBe($this->thread->id);
    expectNoSandboxWork($this->thread);

    app(ThreadFactory::class)->attachRepository($this->thread, 'acme/widgets');
    app(ThreadFactory::class)->attachRepository($this->thread, 'acme/other');

    expect($this->thread->fresh()->repo)->toBe('acme/widgets')
        ->and($this->thread->repositories()->pluck('repo', 'role')->all())->toBe(['primary' => 'acme/widgets']);
});

it('lists it with the others, and under needs you once repositories are offered', function () {
    $list = ThreadList::for($this->user, ThreadListFilter::Everyone);

    expect(array_column($list['threads'], 'id'))->toContain($this->thread->public_id)
        ->and(array_column($list['needsYou'], 'id'))->not->toContain($this->thread->public_id);

    offerRepository($this->task, 'acme/web');
    $list = ThreadList::for($this->user, ThreadListFilter::Everyone);

    expect(array_column($list['threads'], 'id'))->not->toContain($this->thread->public_id)
        ->and(array_column($list['needsYou'], 'needsYouReason', 'id'))->toBe([$this->thread->public_id => 'repository_question']);
});

it('shows the page waiting for a repository, with every other active repository as another choice', function () {
    offerRepository($this->task, 'acme/web');
    Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true]);

    $this->get($this->path)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Threads/Show')
        ->where('thread.repositories', [])
        ->where('thread.hasRepository', false)
        ->where('repositoryQuestion.options', ['acme/web'])
        ->where('repositoryQuestion.otherOptions', ['acme/api'])
        ->where('progress.steps', fn ($steps) => collect($steps)->map(fn ($step) => [$step['key'], $step['state']])->take(3)->all() === [['received', 'done'], ['waiting_for_repository', 'current'], ['working', 'upcoming']])
        ->where('progress.steps.1.label', 'Waiting for a repository')
        ->has('progress.steps', 6));

    Repository::where('slug', 'acme/web')->update(['is_active' => false]);

    $this->get($this->path)->assertInertia(fn (Assert $page) => $page
        ->where('card', 'repository_question')
        ->where('repositoryQuestion.options', [])
        ->where('repositoryQuestion.otherOptions', ['acme/api']));
});

it('shows the usual progress and no head task query once a repository is attached', function () {
    app(ThreadFactory::class)->attachRepository($this->thread, 'acme/web');
    $this->task->update(['repo' => 'acme/web', 'status' => TaskStatus::Running]);
    $thread = $this->thread->fresh();

    DB::enableQueryLog();
    expect(ThreadRequestData::waitingForRepositoryProgress($thread))->toBeNull()
        ->and(ThreadCardsData::webRepositoryQuestion($thread, $this->user))->toBeNull()
        ->and(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();

    $this->get($this->path)->assertInertia(fn (Assert $page) => $page
        ->where('thread.hasRepository', true)
        ->where('progress.steps.1.key', 'picked_up'));
});

it('drops the question and refuses answers and messages once the request is cancelled', function () {
    Queue::fake();
    offerRepository($this->task, 'acme/web');
    Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true]);
    $this->task->update(['status' => TaskStatus::Cancelled]);

    $this->get($this->path)->assertInertia(fn (Assert $page) => $page
        ->where('repositoryQuestion', null)
        ->where('progress.steps', fn ($steps) => collect($steps)->doesntContain(fn ($step) => $step['key'] === 'waiting_for_repository')));

    foreach (['acme/web', 'acme/api'] as $repo) {
        $this->post("{$this->path}/repository-answer", ['repo' => $repo])->assertSessionHas('error');
    }

    $this->postJson("{$this->path}/messages", ['message' => 'Never delivered'])->assertStatus(422);

    expect($this->thread->fresh()->hasRepository())->toBeFalse()
        ->and($this->task->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('starts work in an active repository that was not offered, and refuses an inactive or unknown one', function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true]);
    Repository::factory()->create(['slug' => 'acme/old', 'is_active' => false]);

    foreach (['acme/old', 'acme/missing'] as $repo) {
        $this->post("{$this->path}/repository-answer", ['repo' => $repo])->assertSessionHas('error');
    }

    $this->post("{$this->path}/repository-answer", ['repos' => ['acme/api', 'acme/old']])->assertSessionHas('error');

    expect($this->thread->fresh()->hasRepository())->toBeFalse();
    Queue::assertNothingPushed();

    $this->post("{$this->path}/repository-answer", ['repo' => 'acme/api'])->assertSessionHasNoErrors();

    expect($this->thread->fresh()->repo)->toBe('acme/api')
        ->and($this->task->fresh()->status)->toBe(TaskStatus::Pending);
});

it('takes several repositories: the first is primary, the others join as changes', function () {
    Queue::fake();

    foreach (['acme/api', 'acme/web', 'acme/docs'] as $slug) {
        Repository::factory()->create(['slug' => $slug, 'is_active' => true]);
    }

    $this->post("{$this->path}/repository-answer", ['repos' => ['acme/api', 'acme/web', 'acme/docs']])->assertSessionHasNoErrors();

    $repositories = $this->thread->fresh()->repositories()->orderBy('id')->get();
    expect($this->thread->fresh()->repo)->toBe('acme/api')
        ->and($repositories->pluck('repo')->all())->toBe(['acme/api', 'acme/web', 'acme/docs'])
        ->and($repositories->pluck('role')->map->value->all())->toBe(['primary', 'changes', 'changes'])
        ->and($repositories->pluck('added_by')->all())->toBe([null, 'start', 'start']);
});

it('lets a person a private thread is shared with pick the repository, and hides it from a stranger', function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true]);
    $this->thread->forceFill(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id])->save();
    $viewer = User::factory()->create();
    $this->thread->shares()->create(['user_id' => $viewer->id]);

    $this->actingAs(User::factory()->create())->post("{$this->path}/repository-answer", ['repo' => 'acme/api'])->assertNotFound();

    expect($this->thread->fresh()->hasRepository())->toBeFalse();

    $this->actingAs($viewer)->post("{$this->path}/repository-answer", ['repo' => 'acme/api'])->assertSessionHasNoErrors();

    expect($this->thread->fresh()->repo)->toBe('acme/api');
});

it('keeps a composer message for the first turn, apart from its prompt', function () {
    $this->postJson("{$this->path}/messages", ['message' => 'Also fix the timezone.'])->assertOk();

    $queued = PendingSteeringMessage::query()->sole();
    expect($queued->text)->toBe('Also fix the timezone.')
        ->and($queued->mode)->toBe(SteeringMode::Queue)
        ->and(PendingSteeringMessage::takeableFor($this->task)->pluck('id')->all())->toBe([$queued->id])
        ->and(PendingSteeringMessage::queuedRequestsFor($this->thread)->pluck('id')->all())->toBe([$queued->id])
        ->and($this->thread->runs()->count())->toBe(0);
    expectNoSandboxWork($this->thread);
});

it('answers its read pages with empty data', function () {
    $this->getJson("{$this->path}/environment")->assertOk();
    $this->getJson("{$this->path}/diff")->assertOk();
    $this->getJson("{$this->path}/preview/status")->assertSuccessful();
    $this->postJson("{$this->path}/preview/warm")->assertSuccessful();
    $this->postJson("{$this->path}/preview/heartbeat")->assertSuccessful();
    $this->getJson("{$this->path}/files?scope=repo")->assertStatus(409)->assertJsonMissing(['canRestore' => true]);
    $this->getJson("{$this->path}/pull-requests")->assertOk()->assertJsonPath('state', 'none');
    $this->getJson("{$this->path}/events")->assertOk()->assertJsonPath('events', []);
    $this->getJson("{$this->path}/local-turns?stint=none&before=1")->assertOk();
    $this->getJson("{$this->path}/stack")->assertOk()->assertJsonPath('children', []);
    $this->getJson("{$this->path}/share")->assertOk()->assertJsonPath('mode', 'everyone');
    expectNoSandboxWork($this->thread);
});

it('refuses or ignores every action that needs a repository, without touching a sandbox', function () {
    Queue::fake();
    $threads = Thread::query()->withoutGlobalScopes()->count();
    $child = ['name' => 'scout', 'brief' => 'Look around.', 'kind' => 'research'];
    $token = 'yakdev_' . str_repeat('a', 40);
    Device::factory()->create(['user_id' => $this->user->id, 'token_hash' => hash('sha256', $token)]);

    $this->postJson("{$this->path}/terminal-sessions", [], ['Origin' => rtrim((string) config('app.url'), '/')])->assertStatus(409)->assertJsonPath('error', 'no_sandbox');
    $this->postJson("{$this->path}/preview/restore")->assertStatus(422)->assertJsonPath('message', 'Pick a repository first.');
    $this->post("{$this->path}/restore/retry")->assertSessionHas('error');
    $this->postJson("{$this->path}/messages", ['message' => 'hello', 'intent' => 'fix_preview'])->assertStatus(422)->assertJsonPath('message', 'Pick a repository first.');
    $this->post("{$this->path}/teleport-request", ['running_turn' => null])->assertRedirect()->assertSessionHas('error', 'Pick a repository first.');
    $this->putJson("{$this->path}/files/content", ['scope' => 'repo', 'path' => 'a.txt', 'content' => 'x', 'base_sha256' => str_repeat('a', 64)])
        ->assertStatus(409)->assertJsonPath('state', 'not_created')->assertJsonMissingPath('canRestore');
    $this->postJson("{$this->path}/pull-request")->assertStatus(409);
    $this->postJson("{$this->path}/pull-requests/1/fix", ['branch' => 'x'])->assertNotFound();
    $this->patchJson("{$this->path}/repositories/1", ['branch' => 'x'])->assertNotFound();
    $this->postJson("{$this->path}/repositories/1/retry")->assertNotFound();
    $this->putJson("{$this->path}/files/1/team-share")->assertNotFound();
    $this->post("{$this->path}/continue")->assertRedirect();
    $this->post("{$this->path}/stop")->assertRedirect();
    $this->patch("{$this->path}/stack/limit", ['limit' => 2])->assertRedirect();
    $this->post("{$this->path}/stack/stop")->assertRedirect();
    $this->postJson("{$this->path}/stack/children", $child)->assertStatus(422)->assertJsonPath('message', 'Pick a repository first.');
    $this->postJson(appThreadPath($this->thread, '/stack/children'), [...$child, 'send_key' => 'abcdef12-0000-4000-8000-000000000001'], phoneHeadersFor($this->user))
        ->assertStatus(409)->assertJsonPath('error', 'no_repository')->assertJsonPath('message', 'Pick a repository first.');
    $this->postJson('/api/cli/v1/teleports', ['direction' => 'down', 'thread_id' => $this->thread->id, 'local_path' => '/Users/ada/widgets', 'os' => 'darwin', 'arch' => 'arm64'], ['Authorization' => "Bearer {$token}", 'X-Yak-Protocol' => '1'])
        ->assertStatus(409)->assertJsonPath('error', 'no_repository')->assertJsonPath('message', 'Pick a repository first.');

    expect(fn () => app(ThreadTurns::class)->start($this->task->fresh(), 'go', $this->user, null))->toThrow(ThreadActionRefused::class, 'Pick a repository first.');
    expect($this->thread->fresh()->waiting_for_computer_at)->toBeNull()
        ->and($this->thread->runs()->count())->toBe(0)
        ->and(Thread::query()->withoutGlobalScopes()->count())->toBe($threads)
        ->and(YakTask::query()->count())->toBe(1)
        ->and(ThreadRepository::query()->count())->toBe(0)
        ->and(Teleport::query()->count())->toBe(0);
    expect(array_keys(Queue::pushedJobs()))->toBe([StopStackJob::class]);
    expectNoSandboxWork($this->thread);
});

it('shows the app API the repository marker and nothing to restore', function () {
    $headers = phoneHeadersFor($this->user);

    $this->getJson(appThreadPath($this->thread), $headers)->assertOk()
        ->assertJsonPath('thread.repo', 'unknown')
        ->assertJsonPath('thread.preview.canRestore', false);
    $this->getJson('/api/app/v1/threads', $headers)->assertOk();
});

it('is never woken or restored by the sandbox services and scheduled commands', function () {
    $sandbox = app(ThreadSandbox::class);

    expect($sandbox->ensureAwake($this->thread)->ready)->toBeFalse()
        ->and($sandbox->restore($this->thread))->toBeFalse()
        ->and($sandbox->restoreIfNeeded($this->thread)?->ready)->toBeFalse()
        ->and(app(SandboxRestorer::class)->restore($this->thread))->toBeFalse()
        ->and($this->thread->restoreSteps()->count())->toBe(0);

    foreach (['yak:thread-sandboxes', 'yak:cleanup-sandboxes', 'yak:reconcile-pr-state', 'yak:prune-thread-events', 'yak:reap-orphaned-tasks', 'yak:reap-lost-pending'] as $command) {
        $this->artisan($command)->assertSuccessful();
    }

    expect($this->thread->fresh()->hasRepository())->toBeFalse();
    expectNoSandboxWork($this->thread);
});

it('can be closed and deleted', function () {
    $this->post("{$this->path}/close")->assertSessionHasNoErrors();

    expect($this->thread->fresh()->isOpen())->toBeFalse();

    $this->delete($this->path)->assertRedirect();

    expect(Thread::query()->withoutGlobalScopes()->whereKey($this->thread->id)->exists())->toBeFalse()
        ->and(app(SandboxManager::class)->calls)->toBe([]);
});
