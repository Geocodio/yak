<?php

use App\Enums\SandboxServerState;
use App\Enums\TemplateCopyStatus;
use App\Enums\ThreadSandboxState;
use App\Jobs\Threads\HandOutSandboxPlacesJob;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\WaitingPlace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    Process::preventStrayProcesses();
    Http::preventStrayRequests();
    Queue::fake();
    $this->freezeSecond();
    config(['yak.sandbox.servers' => 'runner-1', 'yak.threads.awake_cap' => 10]);
    reachableServer('runner-1');
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

function controlledServer(): ?SandboxServer
{
    return SandboxServer::query()->where('name', 'runner-1')->first();
}

function controlsProps(Closure $assert): void
{
    test()->get(route('servers.show', 'runner-1'))->assertOk()->assertInertia($assert);
}

$settings = ['accepts_threads' => true, 'awake_cap' => 14, 'review_cap' => 6];

it('saves the three settings at once, and hands out the line', function () use ($settings): void {
    $this->put(route('servers.settings.update', 'runner-1'), $settings)->assertRedirect()->assertSessionHasNoErrors();

    expect(controlledServer())->accepts_threads->toBeTrue()->awake_cap->toBe(14)->review_cap->toBe(6);
    Queue::assertPushed(HandOutSandboxPlacesJob::class, 1);

    $this->put(route('servers.settings.update', 'runner-1'), ['accepts_threads' => false, 'awake_cap' => null, 'review_cap' => null])->assertSessionHasNoErrors();

    expect(controlledServer())->accepts_threads->toBeFalse()->awake_cap->toBeNull()->review_cap->toBeNull();
});

it('takes a limit from 1 to 100', function (mixed $limit, bool $isValid) use ($settings): void {
    foreach (['awake_cap', 'review_cap'] as $field) {
        $response = $this->put(route('servers.settings.update', 'runner-1'), [...$settings, $field => $limit]);

        $isValid ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors([$field => 'Choose a number from 1 to 100, or leave it empty.']);
    }

    if (! $isValid) {
        expect(controlledServer())->toBeNull();
        Queue::assertNothingPushed();
    }
})->with([[1, true], [100, true], [0, false], [101, false], ['many', false]]);

it('drains and uses the server again, however often it is pressed', function (): void {
    foreach ([1, 2] as $press) {
        $this->post(route('servers.drain.store', 'runner-1'))->assertRedirect();
        expect(controlledServer()->state)->toBe(SandboxServerState::Draining);
    }

    Queue::assertNothingPushed();

    foreach ([1, 2] as $press) {
        $this->delete(route('servers.drain.destroy', 'runner-1'))->assertRedirect();
        expect(controlledServer())->state->toBe(SandboxServerState::Active)->draining_since->toBeNull();
    }

    Queue::assertPushed(HandOutSandboxPlacesJob::class);
});

it('refuses members, the main server and a name that is no server', function () use ($settings): void {
    $answers = fn (string $server): array => [
        $this->put(route('servers.settings.update', $server), $settings)->status(),
        $this->post(route('servers.drain.store', $server))->status(),
        $this->delete(route('servers.drain.destroy', $server))->status(),
    ];

    expect($answers('local'))->toBe([404, 404, 404])->and($answers('runner-9'))->toBe([404, 404, 404]);

    $this->actingAs(User::factory()->create());

    expect($answers('runner-1'))->toBe([403, 403, 403])->and(controlledServer())->toBeNull();
});

it('hands out the line in the job', function (): void {
    $this->mock(WaitingPlace::class)->shouldReceive('handOut')->once();

    app()->call([new HandOutSandboxPlacesJob, 'handle']);
});

it('sends the settings to an admin', function (): void {
    controlsProps(fn (Assert $page) => $page->where('controls', [
        'sandboxes' => 0,
        'settings' => ['acceptsThreads' => false, 'awakeLimit' => null, 'reviewLimit' => null, 'defaultAwakeLimit' => 10],
        'drain' => null,
    ]));

    SandboxServer::factory()->create(['name' => 'runner-1', 'accepts_threads' => true, 'awake_cap' => 14, 'review_cap' => 6]);

    controlsProps(fn (Assert $page) => $page->where('controls.settings', ['acceptsThreads' => true, 'awakeLimit' => 14, 'reviewLimit' => 6, 'defaultAwakeLimit' => 10]));
    $this->get(route('servers.index'))->assertInertia(fn (Assert $page) => $page->where('controls', null));
    $this->get(route('servers.show', 'local'))->assertInertia(fn (Assert $page) => $page->where('controls', null));
});

it('says draining, then empty, and unreachable before both', function (): void {
    SandboxServer::factory()->draining()->create(['name' => 'runner-1']);
    $thread = Thread::factory()->create(['sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-1', 'sandbox_state' => ThreadSandboxState::Stopped]);
    // A failed copy does not hide the drain.
    SandboxTemplateCopy::factory()->create(['server' => 'runner-1', 'status' => TemplateCopyStatus::Failed]);

    controlsProps(fn (Assert $page) => $page
        ->where('servers.1.state', 'draining')
        ->where('servers.1.problem', null)
        ->where('controls', ['sandboxes' => 1, 'settings' => null, 'drain' => ['working' => 0, 'idle' => 1, 'reviews' => 0, 'held' => []]]));

    $thread->update(['sandbox_host' => null]);
    controlsProps(fn (Assert $page) => $page->where('servers.1.state', 'empty'));

    Cache::forever('sandbox-server-answered:runner-1', now()->getTimestamp());
    app('test.reachable-servers')->offsetUnset('broker:host@runner-1');
    controlsProps(fn (Assert $page) => $page->where('servers.1.state', 'unreachable')->has('controls.drain'));
});

it('gives a member the badge, and no settings and no thread', function (): void {
    SandboxServer::factory()->draining()->create(['name' => 'runner-1']);
    $thread = Thread::factory()->create([
        'title' => 'Buy the competitor', 'sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-1', 'sandbox_state' => ThreadSandboxState::Stopped,
        'visibility' => 'private', 'owner_user_id' => User::factory()->create(['name' => 'Jane Cooper'])->id, 'unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE,
    ]);

    $response = $this->get(route('servers.show', 'runner-1'));
    // The admin reads the name of a private thread, and gets no link, because only its people can open it.
    $response->assertInertia(fn (Assert $page) => $page->where('controls.drain.held.0.title', 'Buy the competitor')->where('controls.drain.held.0.url', null));
    expect($response->getContent())->not->toContain($thread->public_id);

    $response = $this->actingAs(User::factory()->create())->get(route('servers.show', 'runner-1'));
    $response->assertInertia(fn (Assert $page) => $page->where('servers.1.state', 'draining')->where('controls', null));
    expect($response->getContent())->not->toContain('Buy the competitor')->not->toContain($thread->public_id);
});

it('refuses "Try again" on a copy while the server drains', function (): void {
    SandboxServer::factory()->draining()->create(['name' => 'runner-1']);
    $copy = SandboxTemplateCopy::factory()->create(['server' => 'runner-1', 'status' => TemplateCopyStatus::Failed, 'repository_id' => null]);

    $this->post(route('servers.copies.retry', ['runner-1', $copy]))->assertSessionHasErrors(['copy' => 'runner-1 is draining, so Yak copies nothing to it.']);

    Queue::assertNothingPushed();
});
