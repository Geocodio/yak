<?php

use App\Enums\GitHubVisibility;
use App\Events\RepositoryBecamePublic;
use App\Models\Repository;
use App\Models\User;
use App\Providers\ChannelServiceProvider;
use App\Services\Repositories\RepositoryVisibility;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/**
 * @param  array<string, mixed>|int  $repositoryResponse  A response body, or a status for a failing answer.
 */
function fakeGitHubVisibility(array|int $repositoryResponse): void
{
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);
    config()->set('yak.channels.github', [
        'app_id' => '123',
        'private_key' => $privateKey,
        'installation_id' => 99999,
        'webhook_secret' => 'secret',
        'app_bot_login' => 'yak-bot[bot]',
    ]);
    (new ChannelServiceProvider(app()))->boot();

    Http::swap(new HttpFactory);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 't', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/*' => is_int($repositoryResponse) ? Http::response([], $repositoryResponse) : Http::response($repositoryResponse),
    ]);
}

function acmeRepository(GitHubVisibility $visibility = GitHubVisibility::Private): Repository
{
    return Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'github_visibility' => $visibility]);
}

it('treats an unknown visibility as public', fn () => expect(Repository::factory()->unknownVisibility()->create()->isPublicOnGitHub())->toBeTrue());
it('treats an internal repo as private', fn () => expect(Repository::factory()->create(['github_visibility' => 'internal'])->isPublicOnGitHub())->toBeFalse());
it('never treats the workspace as public', fn () => expect(Repository::workspace()->isPublicOnGitHub())->toBeFalse());

it('keeps the known value when GitHub does not answer', function (): void {
    fakeGitHubVisibility(500);
    $private = acmeRepository();

    expect(app(RepositoryVisibility::class)->refresh($private))->toBeNull()
        ->and($private->fresh()->isPublicOnGitHub())->toBeFalse();
});

it('returns null without a call for a repo without a GitHub name', function (): void {
    fakeGitHubVisibility(['visibility' => 'public']);
    $repository = Repository::factory()->unknownVisibility()->create(['slug' => 'plain-slug', 'github_full_name' => null]);

    expect(app(RepositoryVisibility::class)->refresh($repository))->toBeNull();
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/repos/'));
});

it('does not announce a repo that was unknown and is public now', function (): void {
    fakeGitHubVisibility(['visibility' => 'public']);
    Event::fake([RepositoryBecamePublic::class]);
    $repository = Repository::factory()->unknownVisibility()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);

    expect(app(RepositoryVisibility::class)->refresh($repository))->toBe(GitHubVisibility::Public);
    Event::assertNotDispatched(RepositoryBecamePublic::class);
});

it('follows the publicized and privatized events of GitHub', function (): void {
    Event::fake([RepositoryBecamePublic::class]);
    $repository = acmeRepository();

    $send = function (string $action, string $visibility) {
        fakeGitHubVisibility(['visibility' => $visibility]);
        $payload = ['action' => $action, 'repository' => ['full_name' => 'acme/api']];

        return $this->postJson('/webhooks/ci/github', $payload, [
            'X-GitHub-Event' => 'repository',
            'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'secret'),
        ])->assertOk();
    };

    $send('publicized', 'public');
    expect($repository->fresh()->isPublicOnGitHub())->toBeTrue();
    Event::assertDispatchedTimes(RepositoryBecamePublic::class, 1);

    $send('privatized', 'private');
    expect($repository->fresh()->isPublicOnGitHub())->toBeFalse();
    Event::assertDispatchedTimes(RepositoryBecamePublic::class, 1);
});

it('finds a missed change in the hourly run', function (): void {
    fakeGitHubVisibility(['visibility' => 'public']);
    Event::fake([RepositoryBecamePublic::class]);
    $repository = acmeRepository();

    $this->artisan('yak:sync-repository-visibility')->assertSuccessful();

    expect($repository->fresh()->github_visibility)->toBe(GitHubVisibility::Public);
    Event::assertDispatched(RepositoryBecamePublic::class);
});

it('asks only about unknown repos with --unknown', function (): void {
    fakeGitHubVisibility(['visibility' => 'public']);
    $known = Repository::factory()->create(['github_full_name' => 'acme/known']);
    $unknown = Repository::factory()->unknownVisibility()->create(['github_full_name' => 'acme/unknown']);
    $workspace = Repository::workspace();

    $this->artisan('yak:sync-repository-visibility --unknown')->assertSuccessful();

    expect($unknown->fresh()->github_visibility)->toBe(GitHubVisibility::Public)
        ->and($known->fresh()->github_visibility)->toBe(GitHubVisibility::Private)
        ->and($workspace->fresh()->github_visibility)->toBeNull();
});

it('schedules the full run hourly and the unknown run every minute', function (): void {
    $expressions = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'yak:sync-repository-visibility'))
        ->map(fn ($event) => $event->expression)->sort()->values()->all();

    expect($expressions)->toBe(['* * * * *', '0 * * * *']);
});

it('stores the visibility when a repo is added', function (): void {
    fakeGitHubVisibility(['visibility' => 'public']);
    linkGitHubPerson();
    $this->actingAs(User::factory()->create());

    $this->post(route('repos.store'), [
        'name' => 'Api',
        'selected_github_repo' => 'acme/api',
        'selected_github_repo_id' => 42,
        'git_url' => 'https://github.com/acme/api.git',
        'default_branch' => 'main',
        'ci_system' => 'github_actions',
    ])->assertRedirect();

    expect(Repository::where('slug', 'acme/api')->first()->github_visibility)->toBe(GitHubVisibility::Public);
});
