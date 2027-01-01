<?php

use App\Enums\RepositoryPermission;
use App\Enums\RepositoryRole;
use App\Enums\RepositorySetupStatus;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\Repos\RepositoryAccess;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $privateKey = testRsaKey();
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 42);

    Queue::fake();
    $this->user = User::factory()->create();
    $this->account = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id]);
    foreach (['acme/app', 'acme/web', 'acme/docs', 'acme/hidden'] as $slug) {
        Repository::factory()->create(['slug' => $slug]);
    }

    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => fn (Request $request) => Http::response(['token' => 'ghs_x', 'expires_at' => now()->addHour()->toIso8601String()], 201),
        'api.github.com/repos/acme/hidden' => Http::response([], 404),
        'api.github.com/repos/*/installation' => Http::response(['id' => 42]),
        'api.github.com/repos/*' => Http::response(['description' => null, 'topics' => []]),
    ]);
    warmRepositoryAccess($this->user, 'acme/app', 'acme/web', 'acme/docs', 'acme/hidden');
});

function startPayload(array $overrides = []): array
{
    return ['repo' => 'acme/app', 'mode' => 'fix', 'description' => 'Change both repos', 'claude_account_id' => test()->account->id, ...$overrides];
}

it('creates a primary, a changes and a context row and opens the thread', function () {
    $response = $this->actingAs($this->user)->post(route('threads.store'), startPayload([
        'repositories' => [['repo' => 'acme/web', 'role' => 'changes'], ['repo' => 'acme/docs', 'role' => 'context']],
    ]));

    $thread = Thread::query()->latest('id')->firstOrFail();
    $response->assertRedirect(route('threads.show', $thread));

    $rows = $thread->repositories()->orderBy('id')->get();
    expect($rows->pluck('repo')->all())->toBe(['acme/app', 'acme/web', 'acme/docs'])
        ->and($rows->pluck('role')->all())->toBe([RepositoryRole::Primary, RepositoryRole::Changes, RepositoryRole::Context])
        ->and($rows->pluck('sandbox_path')->all())->toBe(['/workspace', '/home/yak/extras/web', '/home/yak/extras/docs'])
        ->and($rows[1]->added_by)->toBe('start')
        ->and($rows[1]->setup_status)->toBe(RepositorySetupStatus::Pending);
});

it('gives extras with the same short name distinct sandbox paths', function () {
    Repository::factory()->create(['slug' => 'other/web']);
    warmRepositoryAccess($this->user, 'other/web');
    $this->actingAs($this->user)->post(route('threads.store'), startPayload([
        'repositories' => [['repo' => 'acme/web', 'role' => 'changes'], ['repo' => 'other/web', 'role' => 'changes']],
    ]));

    $thread = Thread::query()->latest('id')->firstOrFail();

    expect($thread->repositories()->orderBy('id')->pluck('sandbox_path')->all())->toBe(['/workspace', '/home/yak/extras/web', '/home/yak/extras/other-web']);
});

it('rejects an extra Yak cannot reach and creates nothing', function () {
    $this->actingAs($this->user)->post(route('threads.store'), startPayload([
        'repositories' => [['repo' => 'acme/web', 'role' => 'changes'], ['repo' => 'acme/hidden', 'role' => 'context']],
    ]))->assertSessionHasErrors(['repositories.1.repo' => 'Install the Yak GitHub app on acme/hidden, or ask an admin.']);

    expect(Thread::query()->count())->toBe(0);
});

it('rejects a duplicate extra and the primary repeated', function () {
    $this->actingAs($this->user)->post(route('threads.store'), startPayload([
        'repositories' => [['repo' => 'acme/web', 'role' => 'changes'], ['repo' => 'acme/web', 'role' => 'context']],
    ]))->assertSessionHasErrors();

    $this->actingAs($this->user)->post(route('threads.store'), startPayload([
        'repositories' => [['repo' => 'acme/app', 'role' => 'context']],
    ]))->assertSessionHasErrors('repositories.0.repo');

    expect(Thread::query()->count())->toBe(0);
});

it('rejects an unknown role', function () {
    $this->actingAs($this->user)->post(route('threads.store'), startPayload([
        'repositories' => [['repo' => 'acme/web', 'role' => 'primary']],
    ]))->assertSessionHasErrors('repositories.0.role');
});

it('treats every extra as context in research mode', function () {
    $this->actingAs($this->user)->post(route('threads.store'), startPayload([
        'mode' => 'research',
        'repositories' => [['repo' => 'acme/web', 'role' => 'changes']],
    ]));

    expect(Thread::query()->latest('id')->firstOrFail()->repositories()->where('repo', 'acme/web')->value('role'))->toBe(RepositoryRole::Context);
});

it('keeps the redirect for a single repository', function () {
    $response = $this->actingAs($this->user)->post(route('threads.store'), startPayload());

    $response->assertRedirect(route('threads.show', Thread::query()->latest('id')->firstOrFail()));
});

it('answers the repository access check as JSON from what a job read, without asking GitHub', function () {
    Cache::flush();

    $sentBefore = count(Http::recorded());

    $this->actingAs($this->user)->getJson(route('threads.repository-access', ['repo' => 'acme/web']))
        ->assertOk()->assertExactJson(['allowed' => false, 'reason' => 'Yak is still checking whether it can reach acme/web. Try again in a moment.', 'state' => 'loading']);
    expect(Http::recorded())->toHaveCount($sentBefore);

    runRemoteReads();

    $this->actingAs($this->user)->getJson(route('threads.repository-access', ['repo' => 'acme/web']))
        ->assertOk()->assertExactJson(['allowed' => true, 'reason' => null, 'state' => 'ready']);

    $this->actingAs($this->user)->getJson(route('threads.repository-access', ['repo' => 'acme/hidden']))
        ->assertOk()->assertJson(['allowed' => false, 'reason' => 'Install the Yak GitHub app on acme/hidden, or ask an admin.']);
});

it('lets a registered repository nobody has checked yet through, without asking GitHub, and still refuses one GitHub cannot reach', function () {
    Repository::factory()->create(['slug' => 'acme/fresh']);

    $this->actingAs($this->user)->post(route('threads.store'), startPayload([
        'repositories' => [['repo' => 'acme/fresh', 'role' => 'changes']],
    ]))->assertSessionHasNoErrors();

    expect(Thread::query()->latest('id')->firstOrFail()->repositories()->pluck('repo')->all())->toContain('acme/fresh');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/repos/acme/fresh'));

    $this->actingAs($this->user)->post(route('threads.store'), startPayload([
        'repositories' => [['repo' => 'acme/hidden', 'role' => 'changes']],
    ]))->assertSessionHasErrors('repositories.0.repo');
});

it('brings in no repository that the person cannot open on GitHub', function () {
    askGitHubWhoOpensRepositories();
    letOpen(Repository::query()->where('slug', 'acme/app')->firstOrFail(), RepositoryPermission::Write, $this->user);
    letOpen(Repository::query()->where('slug', 'acme/web')->firstOrFail(), RepositoryPermission::Write, User::factory()->create());

    // Also without a signed-in person, as in a job, where no query hides the repository.
    expect(app(RepositoryAccess::class)->lookup('acme/web', RemoteAudience::forUser($this->user))['result']->allowed)->toBeFalse();

    $this->actingAs($this->user)->post(route('threads.store'), startPayload([
        'repositories' => [['repo' => 'acme/web', 'role' => 'context']],
    ]))->assertSessionHasErrors(['repo' => 'You cannot open acme/web on GitHub, or it is not on Yak.']);
    $this->post(route('threads.store'), startPayload(['repo' => 'acme/web']))->assertSessionHasErrors('repo');
    $this->getJson(route('threads.repository-access', ['repo' => 'acme/web']))->assertOk()->assertJsonPath('allowed', false);

    expect(Thread::query()->count())->toBe(0);
});
