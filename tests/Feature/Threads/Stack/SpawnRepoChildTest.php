<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\DataTransferObjects\YakToolCall;
use App\Enums\RepositoryRole;
use App\Enums\ThreadKind;
use App\Enums\ThreadVisibility;
use App\Exceptions\StackRuleViolation;
use App\Jobs\StartChildThreadJob;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\RemoteAudience;
use App\Services\Stacks\ChildSpawner;
use App\Services\Stacks\StackToolRouter;
use App\Services\Threads\Repos\RepositoryAccess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function allowRepositoryAccess(bool $allowed = true, string $reason = 'Install the Yak GitHub app on this repository, or ask an admin.'): void
{
    app()->instance(RepositoryAccess::class, new class($allowed, $reason) extends RepositoryAccess
    {
        public function __construct(private bool $allowed, private string $reason) {}

        public function lookup(string $slug, RemoteAudience $audience): array
        {
            return ['result' => $this->check($slug), 'state' => 'ready'];
        }

        public function check(string $slug, ?Thread $thread = null): RepositoryAccessResult
        {
            return new RepositoryAccessResult($this->allowed, $this->allowed ? null : $this->reason);
        }
    });
}

function repoFanOutParent(array $attributes = []): Thread
{
    allowRepositoryAccess();
    Repository::factory()->create(['slug' => 'acme/widgets']);
    Repository::factory()->create(['slug' => 'acme/website']);

    $parent = Thread::factory()->create([
        'repo' => 'acme/widgets',
        'branch' => 'yak/parent-work',
        'claude_account_id' => ClaudeAccount::factory()->create()->id,
        ...$attributes,
    ]);
    ThreadRepository::factory()->create(['thread_id' => $parent->id, 'repo' => 'acme/widgets', 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace/widgets']);

    return $parent;
}

it('gives a repo child its own repo and primary row', function () {
    $parent = repoFanOutParent();

    $child = app(ChildSpawner::class)->spawn($parent, 'site-copy', 'Update the site.', ThreadKind::Implement, null, null, 'acme/website');

    $row = $child->primaryRepository;

    expect($child->repo)->toBe('acme/website')
        ->and($child->branch)->toBe('yak/yak/parent-work/site-copy')
        ->and($row->repo)->toBe('acme/website')
        ->and($row->sandbox_path)->toBe('/workspace')
        ->and($row->branch)->toBe($child->branch)
        ->and(YakTask::query()->where('thread_id', $child->id)->value('repo'))->toBe('acme/website')
        ->and($child->queued_for_slot_at)->toBeNull();
});

it('treats a repo equal to the parent repo as a normal child', function () {
    $parent = repoFanOutParent();

    $child = app(ChildSpawner::class)->spawn($parent, 'same', 'Do it.', ThreadKind::Implement, null, null, 'acme/widgets');

    expect($child->repo)->toBe('acme/widgets')
        ->and($child->primaryRepository->sandbox_path)->toBe('/workspace/widgets');
});

it('returns an error result and creates nothing for an unreachable repo', function () {
    Queue::fake();
    $parent = repoFanOutParent();

    $result = app(StackToolRouter::class)->handle($parent, new YakToolCall('c1', 'spawn_thread', ['name' => 'x', 'kind' => 'implement', 'brief' => 'Go.', 'repo' => 'acme/unknown']));

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toContain('Yak cannot reach acme/unknown.')->toContain('Yak continues this request by itself')
        ->and(Thread::query()->where('parent_thread_id', $parent->id)->exists())->toBeFalse();
    Queue::assertNotPushed(StartChildThreadJob::class);
    $card = DB::table('thread_events')->where('thread_id', $parent->id)->where('type', 'repository')->first();
    expect(json_decode($card->payload, true))->toMatchArray(['repo' => 'acme/unknown', 'state' => 'no_access']);
});

it('posts no card for a repository when the spawn is refused for another reason', function () {
    Queue::fake();
    $root = repoFanOutParent();
    $subThread = Thread::factory()->create(['repo' => 'acme/widgets', 'parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);
    allowRepositoryAccess(false);

    expect(fn () => app(ChildSpawner::class)->spawn($subThread, 'x', 'Go.', ThreadKind::Implement, null, null, 'acme/unknown', showsAccessCard: true))->toThrow(StackRuleViolation::class, 'cannot spawn');
    expect(DB::table('thread_events')->where('thread_id', $subThread->id)->where('type', 'repository')->exists())->toBeFalse();
});

it('refuses a limited thread\'s sub-thread in another repo before any card or GitHub call', function () {
    Queue::fake();
    Http::fake();
    $parent = repoFanOutParent();
    DB::table('threads')->where('id', $parent->id)->update(['has_public_repo_limits' => true]);
    $parent->refresh();
    app()->forgetInstance(RepositoryAccess::class);

    $result = app(StackToolRouter::class)->handle($parent, new YakToolCall('c1', 'spawn_thread', ['name' => 'x', 'kind' => 'implement', 'brief' => 'Go.', 'repo' => 'acme/secret']));

    expect($result->isError)->toBeTrue();
    expect(DB::table('thread_events')->where('thread_id', $parent->id)->where('type', 'repository')->exists())->toBeFalse();
    Http::assertNothingSent();
});

it('finds a repository without regard to the case it was typed in', function () {
    $parent = repoFanOutParent();
    Repository::factory()->create(['slug' => 'Acme/Docs']);

    $child = app(ChildSpawner::class)->spawn($parent, 'docs', 'Go.', ThreadKind::Implement, null, null, 'acme/docs');

    expect($child->repo)->toBe('Acme/Docs');
});

it('refuses a person\'s own sub-thread in an unreachable repo without a card', function () {
    Queue::fake();
    $parent = repoFanOutParent();

    expect(fn () => app(ChildSpawner::class)->spawn($parent, 'x', 'Go.', ThreadKind::Implement, null, null, 'acme/unknown'))
        ->toThrow(StackRuleViolation::class, 'Yak cannot reach acme/unknown.');
    expect(DB::table('thread_events')->where('thread_id', $parent->id)->where('type', 'repository')->exists())->toBeFalse();
});

it('accepts a research child with a repo and points its row at the read-only checkout', function () {
    $parent = repoFanOutParent();

    $child = app(ChildSpawner::class)->spawn($parent, 'look', 'Look.', ThreadKind::Research, null, null, 'acme/website');

    expect($child->repo)->toBe('acme/website')
        ->and($child->branch)->toBeNull()
        ->and($child->primaryRepository->sandbox_path)->toBe('/home/yak/research/look');
});

it('still rejects a research child with an unknown repo', function () {
    $parent = repoFanOutParent();

    expect(fn () => app(ChildSpawner::class)->spawn($parent, 'look', 'Look.', ThreadKind::Research, null, null, 'acme/unknown'))
        ->toThrow(StackRuleViolation::class, 'Yak cannot reach acme/unknown.');
});

it('passes the repo from the spawn_thread tool input', function () {
    Queue::fake();
    $parent = repoFanOutParent();

    $result = app(StackToolRouter::class)->handle($parent, new YakToolCall('c1', 'spawn_thread', ['name' => 'site', 'kind' => 'implement', 'brief' => 'Go.', 'repo' => 'acme/website']));

    expect($result->isError)->toBeFalse()
        ->and(Thread::query()->where('parent_thread_id', $parent->id)->value('repo'))->toBe('acme/website');
});

it('inherits visibility and owner from a private root', function () {
    $owner = User::factory()->create();
    $parent = repoFanOutParent(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]);

    $child = app(ChildSpawner::class)->spawn($parent, 'site', 'Go.', ThreadKind::Implement, null, null, 'acme/website');

    expect($child->visibility)->toBe(ThreadVisibility::Private)->and($child->owner_user_id)->toBe($owner->id);
});

it('rejects a research or implement child for a repository Yak cannot use for this thread', function (ThreadKind $kind) {
    $parent = repoFanOutParent();
    allowRepositoryAccess(false, 'Install the Yak GitHub app on acme/website, or ask an admin.');

    expect(fn () => app(ChildSpawner::class)->spawn($parent, 'look', 'Look.', $kind, null, null, 'acme/website'))
        ->toThrow(fn (StackRuleViolation $violation) => $violation->personMessage === 'Install the Yak GitHub app on acme/website, or ask an admin.');
    expect(Thread::query()->where('parent_thread_id', $parent->id)->exists())->toBeFalse();
})->with([ThreadKind::Research, ThreadKind::Implement]);

it('rejects a repository that is not active', function () {
    $parent = repoFanOutParent();
    Repository::query()->where('slug', 'acme/website')->update(['is_active' => false]);
    app()->forgetInstance(RepositoryAccess::class);
    app()->offsetUnset(RepositoryAccess::class);

    expect(fn () => app(ChildSpawner::class)->spawn($parent, 'look', 'Look.', ThreadKind::Research, null, null, 'acme/website'))
        ->toThrow(fn (StackRuleViolation $violation) => $violation->personMessage === 'Install the Yak GitHub app on acme/website, or ask an admin.');
});
