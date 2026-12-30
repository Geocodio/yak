<?php

use App\Enums\ThreadVisibility;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\PullRequests\SiblingBlock;
use App\Services\Threads\PullRequests\SiblingBlockPublisher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function relatedPullRequests(): array
{
    Repository::factory()->create(['slug' => 'acme/api']);
    Repository::factory()->create(['slug' => 'acme/web']);
    $thread = Thread::factory()->create(['title' => 'Secret launch plan']);
    $api = ThreadRepository::factory()->for($thread)->withPullRequest(4)->create(['repo' => 'acme/api', 'pull_request_title' => 'Rename widget', 'merge_position' => 1]);
    $web = ThreadRepository::factory()->for($thread)->changes()->withPullRequest(9)->create(['repo' => 'acme/web', 'pull_request_title' => 'Use new widget', 'merge_position' => 2]);

    return [$thread, $api, $web];
}

/** Fakes the bodies of the pull requests 4 and 5 of acme/api and 9 of acme/web. */
function fakeRelatedBodies(array $bodies = []): void
{
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/api/pulls/4' => Http::response(['body' => $bodies[4] ?? '']),
        'api.github.com/repos/acme/api/pulls/5' => Http::response(['body' => '']),
        'api.github.com/repos/acme/web/pulls/9' => Http::response(['body' => $bodies[9] ?? '']),
    ]);
}

/** @return Collection<int, string> the new body by pull request number */
function patchedBodies(): Collection
{
    return Http::recorded(fn ($request) => $request->method() === 'PATCH')->mapWithKeys(fn ($pair): array => [(int) basename($pair[0]->url()) => $pair[0]->data()['body']]);
}

it('renders the merge order with this pull request marked, merged ones and context repositories', function () {
    [$thread, $api, $web] = relatedPullRequests();
    $render = fn (): ?string => app(SiblingBlock::class)->render($thread, $web->refresh());

    expect($text = $render())->toContain('### Related pull requests')
        ->toContain('This change spans 2 repositories. Merge in this order:')
        ->toContain('1. acme/api#4 Rename widget')
        ->toContain('2. acme/web#9 Use new widget (this pull request)')
        ->toContain('Merge after acme/api#4')
        ->toContain('Merge order is a suggestion. Yak does not merge pull requests.')
        ->not->toContain('Also used as context')
        ->and(substr_count($text, 'Merge after'))->toBe(1);

    $api->forceFill(['pull_request_state' => 'merged'])->save();
    ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/docs']);
    ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/infra']);

    expect($render())->toContain('acme/api#4 Rename widget (merged)')
        ->toContain('Also used as context, with no pull request: acme/docs, acme/infra.');

    $web->delete();

    expect(app(SiblingBlock::class)->render($thread, $api))->toBeNull();
});

it('keeps the titles of a private thread out of the block', function () {
    [$thread, , $web] = relatedPullRequests();
    $thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id])->save();

    expect(app(SiblingBlock::class)->render($thread, $web))->toContain('acme/api#4')
        ->not->toContain('Secret launch plan')
        ->not->toContain('Rename widget');
});

it('tells a public repository nothing about private repositories, titles, context or the thread', function () {
    foreach (['acme/private' => 'private', 'acme/web' => 'public', 'acme/sdk' => 'public', 'acme/secret' => 'private'] as $slug => $visibility) {
        Repository::factory()->create(['slug' => $slug, 'github_full_name' => $slug, 'github_visibility' => $visibility]);
    }
    $root = Thread::factory()->create(['repo' => 'acme/private']);
    $part = Thread::factory()->child($root)->create(['repo' => 'acme/web']);
    ThreadRepository::factory()->for($root)->withPullRequest(1)->create(['repo' => 'acme/private', 'pull_request_title' => 'Hidden title']);
    ThreadRepository::factory()->for($root)->context()->create(['repo' => 'acme/secret']);
    $web = ThreadRepository::factory()->for($part)->withPullRequest(9)->create(['repo' => 'acme/web', 'pull_request_title' => 'Public title']);

    expect(app(SiblingBlock::class)->render($part, $web))->toBeNull();

    ThreadRepository::factory()->for($part)->changes()->withPullRequest(2)->create(['repo' => 'acme/sdk']);

    expect(app(SiblingBlock::class)->render($part, $web))->toContain('acme/web#9 (this pull request)')->toContain('acme/sdk#2')
        ->not->toContain('acme/private')
        ->not->toContain('acme/secret')
        ->not->toContain('Hidden title')
        ->not->toContain('Public title')
        ->not->toContain('a larger change in Yak');
});

it('patches every open pull request from a job of its own, and keeps the rest of each body', function () {
    Queue::fake();
    [$thread, $api, $web] = relatedPullRequests();

    (new RefreshSiblingBlocksJob($thread->id))->handle(app(SiblingBlockPublisher::class));

    $jobs = Queue::pushed(RefreshSiblingBlocksJob::class);
    expect($jobs->pluck('rowId')->all())->toBe([$api->id, $web->id])
        ->and($jobs->map->uniqueId()->all())->toBe(["row:{$api->id}", "row:{$web->id}"]);

    fakeRelatedBodies([4 => "Intro\n\n<!-- yak:siblings -->\n\n<!-- /yak:siblings -->", 9 => 'Old body without markers']);
    $jobs[1]->handle(app(SiblingBlockPublisher::class));

    expect(patchedBodies()->keys()->all())->toBe([9]);

    $jobs[0]->handle(app(SiblingBlockPublisher::class));
    $bodies = patchedBodies();

    expect($bodies[9])->toStartWith('Old body without markers')->toContain('(this pull request)')
        ->and(substr_count($bodies[9], '<!-- yak:siblings -->'))->toBe(1)
        ->and($bodies[4])->toStartWith('Intro')->toContain('1. acme/api#4 Rename widget (this pull request)')
        ->and(substr_count($bodies[4], '<!-- yak:siblings -->'))->toBe(1);
});

it('updates the whole family, and only the pull requests of sub-threads point to the larger change', function () {
    Repository::factory()->create(['slug' => 'acme/api']);
    Repository::factory()->create(['slug' => 'acme/web']);
    $root = Thread::factory()->create(['repo' => 'acme/api']);
    ThreadRepository::factory()->for($root)->withPullRequest(4)->create(['repo' => 'acme/api']);
    $web = Thread::factory()->child($root)->create(['repo' => 'acme/web']);
    ThreadRepository::factory()->for($web)->withPullRequest(9)->create(['repo' => 'acme/web']);
    $sameRepository = Thread::factory()->child($root)->create(['repo' => 'acme/api']);
    ThreadRepository::factory()->for($sameRepository)->withPullRequest(5)->create(['repo' => 'acme/api']);
    fakeRelatedBodies();

    RefreshSiblingBlocksJob::dispatchSync($sameRepository->id);

    $bodies = patchedBodies();
    expect($bodies->keys()->sort()->values()->all())->toBe([4, 5, 9])
        ->and($bodies[9])->toContain('acme/api#5')->toContain('a larger change in Yak')
        ->and($bodies[4])->not->toContain('a larger change in Yak');
});

it('writes nothing to a pull request that ended', function () {
    [$thread, $api] = relatedPullRequests();
    $api->forceFill(['pull_request_state' => 'closed'])->save();

    RefreshSiblingBlocksJob::dispatchSync($thread->id, $api->id);
    Http::assertNothingSent();

    fakeRelatedBodies();
    RefreshSiblingBlocksJob::dispatchSync($thread->id);

    expect(patchedBodies()->keys()->all())->toBe([9]);
});

it('runs a job that the previous release queued, which knows no pull request', function () {
    [$thread] = relatedPullRequests();
    fakeRelatedBodies();
    $payload = (new RefreshSiblingBlocksJob($thread->id))->__serialize();
    unset($payload['rowId']);
    $queued = (new ReflectionClass(RefreshSiblingBlocksJob::class))->newInstanceWithoutConstructor();
    $queued->__unserialize($payload);

    expect($queued->uniqueId())->toBe((string) $thread->id);
    app()->call([$queued, 'handle']);

    expect(patchedBodies())->toHaveCount(2);
});
