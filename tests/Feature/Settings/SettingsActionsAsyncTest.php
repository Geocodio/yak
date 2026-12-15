<?php

use App\Jobs\Settings\CheckConnectionToolsJob;
use App\Jobs\Settings\RefreshGitHubKeysJob;
use App\Jobs\Settings\SendPushTestJob;
use App\Models\ActionRun;
use App\Models\Connection;
use App\Models\ConnectionCredential;
use App\Models\PushDevice;
use App\Models\User;
use App\Services\Connections\ConnectionToolsChecker;
use App\Services\Remote\ActionRuns;
use App\Services\Ssh\GitHubKeyDirectory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../../Support/ConnectionHelpers.php';

beforeEach(function () {
    resolveHostsPublicly();
    $this->admin = User::factory()->create(['is_admin' => true]);
});

it('checks a connection in a job and shows the run on the page', function () {
    Queue::fake();
    Http::fake();
    $connection = Connection::factory()->create();

    $this->actingAs($this->admin)->post(route('connections.check', $connection))->assertRedirect();

    Http::assertNothingSent();
    Queue::assertPushed(CheckConnectionToolsJob::class, fn ($job) => $job->connectionId === $connection->id);
    $runs = $this->get(route('connections.index'))->viewData('page')['props']['userActionRuns'];
    expect($runs["connection.check:{$connection->id}"]['status'])->toBe('pending');
});

it('joins a second click on Check to the pending run', function () {
    Queue::fake();
    $connection = Connection::factory()->create();

    $this->actingAs($this->admin)->post(route('connections.check', $connection));
    $this->post(route('connections.check', $connection));

    expect(ActionRun::query()->where('kind', "connection.check:{$connection->id}")->count())->toBe(1);
});

it('saves a new connection at once and lists its tools in the job', function () {
    Queue::fake();
    Http::fake();

    $this->actingAs($this->admin)->post(route('connections.store'), [
        'name' => 'Analytics', 'description' => null, 'url' => 'https://mcp.example.com/mcp', 'auth' => 'token', 'token' => 'tok-1',
        'account_mode' => 'shared', 'access' => 'everyone', 'is_sensitive' => false,
    ])->assertRedirect();

    Http::assertNothingSent();
    expect(Connection::query()->count())->toBe(1);
    Queue::assertPushed(CheckConnectionToolsJob::class);
});

it('the check job reads the tools and allows the ones that only read', function () {
    fakeMcpServer();
    $connection = Connection::factory()->create(['allowed_tools' => null]);
    ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => null, 'secret' => ['token' => 'tok-abcdef']]);
    $run = ActionRuns::start($this->admin, CheckConnectionToolsJob::runKind($connection), $this->admin);

    (new CheckConnectionToolsJob($connection->id, $this->admin->id, $run->id))->handle(app(ConnectionToolsChecker::class));

    expect($run->fresh()->status)->toBe('done')->and($run->fresh()->result)->toBe(['toolCount' => 2])
        ->and($connection->fresh()->allowed_tools)->toBe(['read_report']);
});

it('the check job fails the run with the connection error', function () {
    Http::fake(['*' => Http::response('nope', 500)]);
    $connection = Connection::factory()->create();
    $run = ActionRuns::start($this->admin, CheckConnectionToolsJob::runKind($connection), $this->admin);

    (new CheckConnectionToolsJob($connection->id, $this->admin->id, $run->id))->handle(app(ConnectionToolsChecker::class));

    expect($run->fresh()->status)->toBe('failed')->and($run->fresh()->message)->toBe($connection->fresh()->last_error)->and($run->fresh()->message)->not->toBeEmpty();
});

it('refreshes GitHub keys in a job', function () {
    Queue::fake();
    Http::fake();
    $user = User::factory()->withGitHub()->create();

    $this->actingAs($user)->post(route('settings.ssh-keys.refresh'))->assertRedirect();

    Http::assertNothingSent();
    Queue::assertPushed(RefreshGitHubKeysJob::class, fn ($job) => $job->userId === $user->id);
});

it('the key refresh job succeeds', function () {
    $user = User::factory()->withGitHub(4242, 'amorgan')->create();
    Http::fake([
        'api.github.com/user/4242' => Http::response(['login' => 'amorgan']),
        'github.com/amorgan.keys' => Http::response("ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGq8Z1lKN0Cz3v8Ywq1z0Rk9yQ6m7bFQ3XzH2sJ4tN5p\n"),
    ]);
    $run = ActionRuns::start($user, RefreshGitHubKeysJob::RUN_KIND, $user);
    (new RefreshGitHubKeysJob($user->id, $run->id))->handle(app(GitHubKeyDirectory::class));
    expect($run->fresh()->status)->toBe('done');

});

it('the key refresh job fails the run when GitHub cannot be reached', function () {
    $user = User::factory()->withGitHub(4242, 'amorgan')->create();
    Http::fake(['*' => Http::response('down', 503)]);
    $run = ActionRuns::start($user, RefreshGitHubKeysJob::RUN_KIND, $user);

    (new RefreshGitHubKeysJob($user->id, $run->id))->handle(app(GitHubKeyDirectory::class));

    expect($run->fresh()->status)->toBe('failed');
});

it('queues the browser test push and reports it on the run', function () {
    Queue::fake();
    $user = User::factory()->create();
    $device = PushDevice::factory()->create(['subscribable_id' => $user->id]);

    $this->actingAs($user)->post(route('settings.notifications.devices.test', $device))->assertRedirect();

    Queue::assertPushed(SendPushTestJob::class, fn ($job) => $job->pushDeviceId === $device->id);
    expect(ActionRun::query()->where('kind', "push.test:{$device->id}")->firstOrFail()->status)->toBe('pending');
});

it('sends a null userActionRuns while a person has no recent runs and drops old ones', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page->where('userActionRuns', null));

    $run = ActionRuns::start($user, 'github.connect', $user);
    $run->forceFill(['created_at' => now()->subHour()])->save();
    $this->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page->where('userActionRuns', null));

    ActionRuns::start($user, 'linear.connect', $user);
    $runs = $this->get(route('profile.edit'))->viewData('page')['props']['userActionRuns'];
    expect(array_keys($runs))->toBe(['linear.connect']);
});
