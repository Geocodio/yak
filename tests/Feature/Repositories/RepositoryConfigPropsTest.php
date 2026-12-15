<?php

use App\DataTransferObjects\ConfigFile;
use App\DataTransferObjects\ConfigSnapshot;
use App\Http\Resources\YakConfigData;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\Repository;
use App\Models\User;
use App\Services\ConfigPullRequests;
use App\Services\Remote\RemoteRead;
use App\Services\Repositories\RepositoryRemoteReads;
use App\Services\RepositoryConfig;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

/**
 * The first request queues the read (the test queue runs it at once); the second shows what it stored.
 */
function primedGet(User $user, string $url): TestResponse
{
    test()->actingAs($user)->get($url);

    return test()->actingAs($user)->get($url);
}

it('reads the .yak/ config in the background and shows it on the edit page', function () {
    $user = User::factory()->create();
    $repository = Repository::factory()->create(['description' => 'db']);
    fakeYakFiles(['config.yml' => "version: 1\ndescription: From file\n", 'AGENTS.md' => "# Rules\n"]);

    primedGet($user, route('repos.edit', $repository))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Repositories/Settings/General')
            ->where('yakConfig.state', 'ready')
            ->where('yakConfig.data.state', 'read')
            ->where('yakConfig.data.values.description', 'From file')
            ->where('yakConfig.data.values.agentInstructions', "# Rules\n")
            ->where('yakConfig.data.values.ciSystem', null)
            ->where('yakConfig.data.files.0.valid', true));
});

it('reports an invalid file with the last valid value still locked', function () {
    $user = User::factory()->create();
    $repository = Repository::factory()->create();
    $pullRequest = ['number' => 1482, 'title' => 'Fix config', 'url' => 'https://github.com/o/r/pull/1482'];
    $file = new ConfigFile('config.yml', ['version' => 1, 'description' => 'Last good'], "ci: nope\n", str_repeat('1', 40),
        'ci: The selected ci is invalid.', str_repeat('2', 40), $pullRequest);
    bindConfigSnapshot(new ConfigSnapshot('read', str_repeat('2', 40), CarbonImmutable::now(), null, ['config.yml' => $file]));

    primedGet($user, route('repos.edit', $repository))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('yakConfig.state', 'ready')
            ->where('yakConfig.data.values.description', 'Last good')
            ->where('yakConfig.data.files.0.valid', false)
            ->where('yakConfig.data.files.0.error', 'ci: The selected ci is invalid.')
            ->where('yakConfig.data.files.0.errorPullRequest.number', 1482));
});

it('reports an unreachable read', function () {
    $user = User::factory()->create();
    $repository = Repository::factory()->create();
    bindConfigSnapshot(new ConfigSnapshot('unreachable', null, null, 'GitHub returned 503', []));

    primedGet($user, route('repos.edit', $repository))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('yakConfig.state', 'ready')
            ->where('yakConfig.data.state', 'unreachable')
            ->where('yakConfig.data.readError', 'GitHub returned 503')
            ->where('yakConfig.data.files', [])
            ->where('yakConfig.data.values.description', null));
});

it('sends no HTTP request while rendering the edit page', function () {
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);
    config()->set('yak.channels.github.app_id', '12345');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 99999);
    app()->forgetInstance(RepositoryConfig::class);
    Queue::fake();
    Http::preventStrayRequests();
    Http::fake();

    $this->actingAs(User::factory()->create())->get(route('repos.settings.show', ['repository' => Repository::factory()->create(), 'section' => 'review']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Repositories/Settings/Review')
            ->has('repository.slug')
            ->where('yakConfig.state', 'loading')
            ->where('coOwnerGate.state', 'loading')
            ->where('requiredChecks.state', 'loading'));

    Http::assertNothingSent();
    Queue::assertPushed(RefreshRemoteReadJob::class);
});

it('exposes the raw review approval block next to the merged policy', function () {
    $repository = Repository::factory()->create();
    fakeYakFiles(['config.yml' => "version: 1\nreview:\n  approval:\n    mode: shadow\n"]);

    $values = YakConfigData::from($repository, $repository->settings()->snapshot)['values'];

    expect($values['reviewApproval'])->toBe(['mode' => 'shadow'])
        ->and($values['reviewPolicy']['max_files'])->toBe(5);
});

it('exposes the open config pull request while no .yak/ files exist', function () {
    $user = User::factory()->create();
    $repository = Repository::factory()->create();
    $this->mock(ConfigPullRequests::class)->shouldReceive('openPullRequest')->andReturn(['number' => 1490, 'title' => 'Add Yak config in .yak/', 'url' => 'https://github.com/o/r/pull/1490']);

    primedGet($user, route('repos.edit', $repository))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('yakConfig.state', 'ready')
            ->where('yakConfig.data.configPullRequest.number', 1490));
});

it('gives a null config pull request when none is open or GitHub fails', function () {
    $user = User::factory()->create();
    $repository = Repository::factory()->create();
    $this->mock(ConfigPullRequests::class)->shouldReceive('openPullRequest')->andThrow(new RuntimeException('GitHub App is not configured'));

    primedGet($user, route('repos.edit', $repository))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('yakConfig.state', 'ready')
            ->where('yakConfig.data.configPullRequest', null));
});

it('flags a version 2 concerns file', function () {
    $repository = Repository::factory()->create();
    fakeYakFiles(['risk-profile.yml' => "version: 2\nconcerns:\n  - name: Billing\n    approval: always_human\n    description: Money moves here.\n"]);

    primedGet(User::factory()->create(), route('repos.edit', $repository))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('yakConfig.state', 'ready')
            ->where('yakConfig.data.values.hasConcernsFile', true));

    fakeYakFiles([]);
    RemoteRead::forget(RepositoryRemoteReads::key($repository, 'yak-config'));

    primedGet(User::factory()->create(), route('repos.edit', $repository))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('yakConfig.state', 'ready')
            ->where('yakConfig.data.values.hasConcernsFile', false));
});
