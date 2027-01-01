<?php

use App\Enums\GitHubVisibility;
use App\Events\RepositoryBecamePublic;
use App\Events\RepositoryKnownNotPublic;
use App\Models\Repository;
use App\Models\User;
use App\Providers\ChannelServiceProvider;
use App\Services\Repositories\RepositoryVisibility;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * @param  array<string, mixed>|int|Closure  $repositoryResponse  A response body, a status for a failing answer, or a closure that gives one.
 */
function accessFakeVisibility(array|int|Closure $repositoryResponse): void
{
    $privateKey = testRsaKey();
    config()->set('yak.channels.github', [
        'app_id' => '123',
        'private_key' => $privateKey,
        'installation_id' => 99999,
        'webhook_secret' => 'secret',
        'app_bot_login' => 'yak-bot[bot]',
    ]);
    (new ChannelServiceProvider(app()))->boot();

    config()->set('tests.visibility_answer', $repositoryResponse);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 't', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/*' => function () {
            $answer = value(config('tests.visibility_answer'));

            return is_int($answer) ? Http::response([], $answer) : Http::response($answer);
        },
    ]);
}

function accessAcmeRepository(GitHubVisibility $visibility = GitHubVisibility::Private): Repository
{
    return Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'git_url' => 'https://github.com/acme/api.git', 'github_visibility' => $visibility]);
}

it('treats an unknown visibility as public, an internal repository as private and the workspace as never public', function (): void {
    expect(Repository::factory()->unknownVisibility()->create()->isPublicOnGitHub())->toBeTrue()
        ->and(Repository::factory()->create(['github_visibility' => 'internal'])->isPublicOnGitHub())->toBeFalse()
        ->and(Repository::workspace()->isPublicOnGitHub())->toBeFalse();
});

it('keeps the known value when GitHub does not answer', function (): void {
    accessFakeVisibility(500);
    $private = accessAcmeRepository();

    expect(app(RepositoryVisibility::class)->refresh($private))->toBeNull()
        ->and($private->fresh()->isPublicOnGitHub())->toBeFalse();
});

it('returns null without a call for a repo without a GitHub name', function (): void {
    accessFakeVisibility(['visibility' => 'public']);
    $repository = Repository::factory()->unknownVisibility()->create(['slug' => 'plain-slug', 'github_full_name' => null]);

    expect(app(RepositoryVisibility::class)->refresh($repository))->toBeNull();
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/repos/'));
});

it('sends the event once when an unknown repo becomes public, and none when public stays public', function (): void {
    accessFakeVisibility(['visibility' => 'public']);
    Event::fake([RepositoryBecamePublic::class]);
    $repository = Repository::factory()->unknownVisibility()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'git_url' => 'https://github.com/acme/api.git']);

    expect(app(RepositoryVisibility::class)->refresh($repository))->toBe(GitHubVisibility::Public);
    app(RepositoryVisibility::class)->refresh($repository);

    Event::assertDispatchedTimes(RepositoryBecamePublic::class, 1);
});

it('sends the known-not-public event only when an unknown value becomes private or internal', function (string $visibility, int $times): void {
    accessFakeVisibility(['visibility' => $visibility]);
    Event::fake([RepositoryKnownNotPublic::class]);
    $repository = Repository::factory()->unknownVisibility()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'git_url' => 'https://github.com/acme/api.git']);

    app(RepositoryVisibility::class)->refresh($repository);
    app(RepositoryVisibility::class)->refresh($repository);

    Event::assertDispatchedTimes(RepositoryKnownNotPublic::class, $times);
})->with([['private', 1], ['internal', 1], ['public', 0]]);

it('follows the publicized and privatized events of GitHub', function (): void {
    Event::fake([RepositoryBecamePublic::class]);
    $repository = accessAcmeRepository();

    $send = function (string $action, string $visibility) {
        accessFakeVisibility(['visibility' => $visibility]);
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
    accessFakeVisibility(['visibility' => 'public']);
    Event::fake([RepositoryBecamePublic::class]);
    $repository = accessAcmeRepository();

    $this->artisan('yak:sync-repository-visibility')->assertSuccessful();

    expect($repository->fresh()->github_visibility)->toBe(GitHubVisibility::Public);
    Event::assertDispatched(RepositoryBecamePublic::class);
});

it('asks inactive repos in the hourly run too', function (): void {
    accessFakeVisibility(['visibility' => 'public']);
    $inactive = Repository::factory()->create(['github_full_name' => 'acme/idle', 'git_url' => 'https://github.com/acme/idle.git', 'is_active' => false]);

    $this->artisan('yak:sync-repository-visibility')->assertSuccessful();

    expect($inactive->fresh()->github_visibility)->toBe(GitHubVisibility::Public);
});

it('asks only about unknown repos with --unknown', function (): void {
    accessFakeVisibility(['visibility' => 'public']);
    $known = Repository::factory()->create(['github_full_name' => 'acme/known', 'git_url' => 'https://github.com/acme/known.git']);
    $unknown = Repository::factory()->unknownVisibility()->create(['github_full_name' => 'acme/unknown', 'git_url' => 'https://github.com/acme/unknown.git']);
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
    accessFakeVisibility(['visibility' => 'public']);
    linkGitHubPerson();
    $this->actingAs($admin = User::factory()->create(['is_admin' => true]));
    offerRepositories($admin, 'acme/api');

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

it('falls back to the private flag when GitHub sends no visibility', function (array $body, ?GitHubVisibility $expected): void {
    accessFakeVisibility($body);
    $repository = accessAcmeRepository(GitHubVisibility::Internal);

    $result = app(RepositoryVisibility::class)->refresh($repository);

    expect($result)->toBe($expected)
        ->and($repository->fresh()->github_visibility)->toBe($expected ?? GitHubVisibility::Internal);
})->with([
    'private flag true' => [['private' => true], GitHubVisibility::Private],
    'private flag false' => [['private' => false], GitHubVisibility::Public],
    'no flag either' => [[], null],
    'unrecognised value' => [['visibility' => 'secret', 'private' => true], null],
]);

it('sends the event when an internal repo becomes public', function (): void {
    accessFakeVisibility(['visibility' => 'public']);
    Event::fake([RepositoryBecamePublic::class]);

    app(RepositoryVisibility::class)->refresh(accessAcmeRepository(GitHubVisibility::Internal));

    Event::assertDispatchedTimes(RepositoryBecamePublic::class, 1);
});

it('sends the event once when two refreshes hold the same stale value', function (): void {
    accessFakeVisibility(['visibility' => 'public']);
    Event::fake([RepositoryBecamePublic::class]);
    $first = accessAcmeRepository();
    $second = Repository::find($first->id);

    app(RepositoryVisibility::class)->refresh($first);
    app(RepositoryVisibility::class)->refresh($second);

    Event::assertDispatchedTimes(RepositoryBecamePublic::class, 1);
});

it('warns in the full run, not the unknown run, when a visibility cannot be learned', function (): void {
    accessFakeVisibility(500);
    Repository::factory()->unknownVisibility()->create(['github_full_name' => 'acme/api', 'git_url' => 'https://github.com/acme/api.git']);
    Log::spy();

    $this->artisan('yak:sync-repository-visibility --unknown')->assertSuccessful();
    Log::shouldNotHaveReceived('warning');

    $this->artisan('yak:sync-repository-visibility')->assertSuccessful();
    Log::shouldHaveReceived('warning')->once();
});

function accessSendRepositoryEvent(string $action, string $visibility, ?int $status = null): void
{
    accessFakeVisibility($status ?? ['visibility' => $visibility]);
    $payload = ['action' => $action, 'repository' => ['full_name' => 'acme/api']];

    test()->postJson('/webhooks/ci/github', $payload, [
        'X-GitHub-Event' => 'repository',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'secret'),
    ])->assertOk();
}

it('trusts a publicized event when GitHub does not answer', function (): void {
    Event::fake([RepositoryBecamePublic::class]);
    $repository = accessAcmeRepository();

    accessSendRepositoryEvent('publicized', 'public', 500);

    expect($repository->fresh()->github_visibility)->toBe(GitHubVisibility::Public);
    Event::assertDispatchedTimes(RepositoryBecamePublic::class, 1);
});

it('keeps the old value on a privatized event when GitHub does not answer', function (): void {
    $repository = accessAcmeRepository(GitHubVisibility::Public);

    accessSendRepositoryEvent('privatized', 'private', 500);

    expect($repository->fresh()->github_visibility)->toBe(GitHubVisibility::Public);
});

it('forgets the visibility when the clone URL or the GitHub name changes', function (): void {
    $repository = accessAcmeRepository(GitHubVisibility::Private);
    $repository->update(['git_url' => 'https://github.com/acme/other.git']);
    expect($repository->fresh()->github_visibility)->toBeNull();

    $repository->update(['github_visibility' => GitHubVisibility::Private]);
    $repository->update(['github_full_name' => 'acme/renamed', 'github_visibility' => GitHubVisibility::Public]);
    expect($repository->fresh()->github_visibility)->toBe(GitHubVisibility::Public);
});

it('asks about a clone URL only when it names the checked repository', function (): void {
    accessFakeVisibility(['visibility' => 'public']);
    $repository = accessAcmeRepository();
    $urls = [
        'https://github.com/acme/api.git' => true, 'https://GitHub.com/Acme/API' => true, 'git@github.com:acme/api.git' => true,
        'ssh://git@github.com/acme/api.git' => true, '' => true, 'https://github.com/acme/other.git' => false, 'https://example.com/acme/api.git' => false,
    ];

    foreach ($urls as $url => $isAsked) {
        $repository->forceFill(['git_url' => $url, 'github_visibility' => GitHubVisibility::Private])->saveQuietly();

        expect(app(RepositoryVisibility::class)->refresh($repository))->toBe($isAsked ? GitHubVisibility::Public : null, $url);
    }
});

it('sends the event when a later run learns public after a rename whose refresh failed', function (): void {
    accessFakeVisibility(500);
    Event::fake([RepositoryBecamePublic::class]);
    $repository = accessAcmeRepository(GitHubVisibility::Private);
    $repository->update(['github_full_name' => 'acme/api2', 'git_url' => 'https://github.com/acme/api2.git']);
    app(RepositoryVisibility::class)->ensureKnown($repository);
    expect($repository->fresh()->github_visibility)->toBeNull();
    Event::assertNotDispatched(RepositoryBecamePublic::class);

    accessFakeVisibility(['visibility' => 'public']);
    $this->artisan('yak:sync-repository-visibility --unknown')->assertSuccessful();

    expect($repository->fresh()->github_visibility)->toBe(GitHubVisibility::Public);
    Event::assertDispatchedTimes(RepositoryBecamePublic::class, 1);
});

it('stores public on a publicized event even when GitHub still answers private', function (): void {
    Event::fake([RepositoryBecamePublic::class]);
    $repository = accessAcmeRepository();

    accessSendRepositoryEvent('publicized', 'private');

    expect($repository->fresh()->github_visibility)->toBe(GitHubVisibility::Public);
    Event::assertDispatchedTimes(RepositoryBecamePublic::class, 1);
});

it('does not let a late answer overwrite a value stored while the request ran', function (): void {
    accessFakeVisibility(['visibility' => 'private']);
    $repository = accessAcmeRepository(GitHubVisibility::Internal);
    accessFakeVisibility(function () use ($repository): array {
        Repository::whereKey($repository->id)->update(['github_visibility' => 'public']);

        return ['visibility' => 'private'];
    });

    $result = app(RepositoryVisibility::class)->refresh($repository);

    expect($result)->toBe(GitHubVisibility::Public)
        ->and($repository->github_visibility)->toBe(GitHubVisibility::Public)
        ->and($repository->fresh()->github_visibility)->toBe(GitHubVisibility::Public);
});

it('refreshes after a rename through the webhook', function (): void {
    accessFakeVisibility(['visibility' => 'public']);
    Event::fake([RepositoryBecamePublic::class]);
    $repository = accessAcmeRepository(GitHubVisibility::Private);
    $payload = ['action' => 'renamed', 'repository' => ['full_name' => 'acme/api2', 'id' => 9, 'clone_url' => 'https://github.com/acme/api2.git']];
    $repository->update(['github_repo_id' => 9]);

    $this->postJson('/webhooks/ci/github', $payload, [
        'X-GitHub-Event' => 'repository',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'secret'),
    ])->assertOk();

    expect($repository->fresh()->github_visibility)->toBe(GitHubVisibility::Public);
    Event::assertDispatchedTimes(RepositoryBecamePublic::class, 1);
});

it('refuses a selected repo that is not a plain owner/name', function (): void {
    linkGitHubPerson();
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    foreach (['acme/..', '../api', 'acme/./x', 'acme', 'acme/api/extra', 'acme/a pi', 'acme/api?x=1'] as $name) {
        $this->post(route('repos.store'), [
            'name' => 'Api', 'selected_github_repo' => $name, 'git_url' => 'https://github.com/acme/api.git',
            'default_branch' => 'main', 'ci_system' => 'github_actions',
        ])->assertSessionHasErrors('selected_github_repo');
        session()->forget('errors');
    }
});
