<?php

use App\Enums\ThreadVisibility;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\PullRequests\SiblingBlock;
use App\Services\Threads\PullRequests\SiblingBlockPublisher;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function siblingThread(): array
{
    Repository::factory()->create(['slug' => 'acme/api']);
    Repository::factory()->create(['slug' => 'acme/web']);
    $thread = Thread::factory()->create(['title' => 'Secret launch plan']);
    $api = ThreadRepository::factory()->for($thread)->withPullRequest(4)->create(['repo' => 'acme/api', 'pull_request_title' => 'Rename widget', 'merge_position' => 1]);
    $web = ThreadRepository::factory()->for($thread)->changes()->withPullRequest(9)->create(['repo' => 'acme/web', 'pull_request_title' => 'Use new widget', 'merge_position' => 2]);

    return [$thread, $api, $web];
}

it('renders a numbered order with this pull request marked', function () {
    [$thread, $api, $web] = siblingThread();

    $text = app(SiblingBlock::class)->render($thread, $web);

    expect($text)->toContain('### Related pull requests')
        ->toContain('This change spans 2 repositories. Merge in this order:')
        ->toContain('1. acme/api#4 Rename widget')
        ->toContain('2. acme/web#9 Use new widget (this pull request)')
        ->toContain('Merge after acme/api#4')
        ->toContain('Merge order is a suggestion. Yak does not merge pull requests.');
    expect(substr_count($text, 'Merge after'))->toBe(1);
});

it('omits the block for a single pull request', function () {
    [$thread, , $web] = siblingThread();
    $web->delete();

    expect(app(SiblingBlock::class)->render($thread, $web))->toBeNull();
});

it('lists context repos', function () {
    [$thread, $api] = siblingThread();
    ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/docs']);
    ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/infra']);

    expect(app(SiblingBlock::class)->render($thread, $api))->toContain('Also used as context, with no pull request: acme/docs, acme/infra.');
});

it('shows a merged pull request as merged', function () {
    [$thread, $api, $web] = siblingThread();
    $api->forceFill(['pull_request_state' => 'merged'])->save();

    expect(app(SiblingBlock::class)->render($thread, $web))->toContain('acme/api#4 Rename widget (merged)');
});

it('never names the thread title or the titles of a private thread', function () {
    [$thread, , $web] = siblingThread();
    $thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id])->save();

    $text = app(SiblingBlock::class)->render($thread, $web);

    expect($text)->not->toContain('Secret launch plan')->not->toContain('Rename widget')->toContain('acme/api#4');
});

function fakeBodies(array $bodies): void
{
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);
    config()->set('yak.channels.github.app_id', '12345');
    config()->set('yak.channels.github.private_key', $privateKey);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 't', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/api/pulls/4' => Http::response(['body' => $bodies['acme/api#4'] ?? '']),
        'api.github.com/repos/acme/api/pulls/5' => Http::response(['body' => $bodies['acme/api#5'] ?? '']),
        'api.github.com/repos/acme/web/pulls/9' => Http::response(['body' => $bodies['acme/web#9'] ?? '']),
    ]);
}

it('updates every open pull request body and appends once when markers are missing', function () {
    config()->set('yak.channels.github.installation_id', 1);
    [$thread] = siblingThread();
    fakeBodies(['acme/api#4' => "Intro\n\n<!-- yak:siblings -->\n\n<!-- /yak:siblings -->", 'acme/web#9' => 'Old body without markers']);

    RefreshSiblingBlocksJob::dispatchSync($thread->id);

    $patches = Http::recorded(fn ($request) => $request->method() === 'PATCH');
    expect($patches)->toHaveCount(2);
    $web = $patches->first(fn ($pair) => str_contains($pair[0]->url(), 'acme/web'))[0]->data()['body'];
    expect($web)->toStartWith('Old body without markers')->and(substr_count($web, '<!-- yak:siblings -->'))->toBe(1)->and($web)->toContain('(this pull request)');
    $api = $patches->first(fn ($pair) => str_contains($pair[0]->url(), 'acme/api'))[0]->data()['body'];
    expect($api)->toStartWith('Intro')->toContain('1. acme/api#4 Rename widget (this pull request)');
});

it('updates the pull requests of the whole family when one in the repository of the main thread changes', function () {
    config()->set('yak.channels.github.installation_id', 1);
    Repository::factory()->create(['slug' => 'acme/api']);
    Repository::factory()->create(['slug' => 'acme/web']);
    $root = Thread::factory()->create(['repo' => 'acme/api']);
    ThreadRepository::factory()->for($root)->withPullRequest(4)->create(['repo' => 'acme/api']);
    $web = Thread::factory()->child($root)->create(['repo' => 'acme/web']);
    ThreadRepository::factory()->for($web)->withPullRequest(9)->create(['repo' => 'acme/web']);
    $sameRepository = Thread::factory()->child($root)->create(['repo' => 'acme/api']);
    ThreadRepository::factory()->for($sameRepository)->withPullRequest(5)->create(['repo' => 'acme/api']);
    fakeBodies([]);

    RefreshSiblingBlocksJob::dispatchSync($sameRepository->id);

    $bodies = Http::recorded(fn ($request) => $request->method() === 'PATCH')
        ->mapWithKeys(fn ($pair): array => [basename($pair[0]->url()) => $pair[0]->data()['body']]);
    expect($bodies->keys()->sort()->values()->all())->toBe([4, 5, 9])
        ->and($bodies[9])->toContain('acme/api#5')
        // Only the pull request of a sub-thread is a part of something larger.
        ->and($bodies[9])->toContain('a larger change in Yak')
        ->and($bodies[4])->not->toContain('a larger change in Yak');
});

it('does not rewrite a merged pull request', function () {
    config()->set('yak.channels.github.installation_id', 1);
    [$thread, $api] = siblingThread();
    $api->forceFill(['pull_request_state' => 'merged'])->save();
    fakeBodies([]);

    RefreshSiblingBlocksJob::dispatchSync($thread->id);

    expect(Http::recorded(fn ($request) => $request->method() === 'PATCH'))->toHaveCount(1);
});

it('gives each open pull request a job of its own, so one that GitHub refuses does not stop the others', function () {
    config()->set('yak.channels.github.installation_id', 1);
    Queue::fake();
    [$thread, $api, $web] = siblingThread();

    (new RefreshSiblingBlocksJob($thread->id))->handle(app(SiblingBlockPublisher::class));

    $jobs = Queue::pushed(RefreshSiblingBlocksJob::class);
    expect($jobs->pluck('rowId')->all())->toBe([$api->id, $web->id])
        ->and($jobs->map->uniqueId()->all())->toBe(["row:{$api->id}", "row:{$web->id}"]);

    fakeBodies([]);
    $jobs[1]->handle(app(SiblingBlockPublisher::class));

    $patches = Http::recorded(fn ($request) => $request->method() === 'PATCH');
    expect($patches)->toHaveCount(1)->and($patches->first()[0]->url())->toContain('acme/web/pulls/9');
});

it('writes nothing to a pull request that ended while its job waited', function () {
    [$thread, $api] = siblingThread();
    $api->forceFill(['pull_request_state' => 'closed'])->save();
    fakeBodies([]);

    RefreshSiblingBlocksJob::dispatchSync($thread->id, $api->id);

    Http::assertNothingSent();
});

it('runs a job that the previous release queued, which knows no pull request', function () {
    config()->set('yak.channels.github.installation_id', 1);
    [$thread] = siblingThread();
    fakeBodies([]);
    $job = new RefreshSiblingBlocksJob($thread->id);
    $payload = $job->__serialize();
    unset($payload['rowId']);
    $queued = (new ReflectionClass(RefreshSiblingBlocksJob::class))->newInstanceWithoutConstructor();
    $queued->__unserialize($payload);

    expect($queued->uniqueId())->toBe((string) $thread->id);
    app()->call([$queued, 'handle']);

    expect(Http::recorded(fn ($request) => $request->method() === 'PATCH'))->toHaveCount(2);
});
