<?php

use App\Enums\ThreadVisibility;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Support\VisibilityWorld;

function twoPullRequestPanel(): array
{
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['owner_user_id' => $owner->id, 'visibility' => ThreadVisibility::Team]);
    $api = ThreadRepository::factory()->for($thread)->withPullRequest(412)->create(['repo' => 'acme/api', 'ci_status' => 'passing', 'merge_position' => 1]);
    $web = ThreadRepository::factory()->for($thread)->changes()->withPullRequest(188)->create(['repo' => 'acme/web', 'ci_status' => 'running', 'merge_position' => 2, 'merge_reason' => 'This web app calls the new API.']);

    return [$thread, $owner, $api, $web, fn (): array => test()->actingAs($owner)->getJson("/threads/{$thread->public_id}/pull-requests")->assertOk()->json()];
}

it('lists repositories without a pull request as pending or unchanged', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['owner_user_id' => $owner->id, 'visibility' => ThreadVisibility::Team]);
    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/api', 'branch' => 'yak/x', 'ci_status' => 'running']);
    ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web']);

    $body = $this->actingAs($owner)->getJson("/threads/{$thread->public_id}/pull-requests")->assertOk()->json();

    expect($body['state'])->toBe('none')->and($body['banner']['title'])->toBe('No pull requests yet')
        ->and(array_column($body['withoutPullRequest'], 'reason', 'repo'))->toBe(['acme/api' => 'pending', 'acme/web' => 'unchanged']);
});

it('waits for CI, chains merge after, and counts a context repository apart', function () {
    [$thread, , , , $panel] = twoPullRequestPanel();
    ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/docs']);

    $body = $panel();

    expect($body['state'])->toBe('waiting_for_ci')->and($body['banner']['title'])->toBe('Waiting for CI')
        ->and([$body['openCount'], $body['totalCount']])->toBe([2, 2])
        ->and($body['pullRequests'][0]['repoInitials'])->toBe('AP')->and($body['pullRequests'][0]['mergeAfter'])->toBeNull()
        ->and($body['pullRequests'][1]['mergeAfter'])->toBe(['repo' => 'acme/api', 'number' => 412, 'reason' => 'This web app calls the new API.'])
        ->and(array_column($body['withoutPullRequest'], 'reason', 'repo'))->toBe(['acme/docs' => 'context']);
});

it('is partial when one pull request merged, and blocked when an open one has failing CI', function () {
    [, , $api, $web, $panel] = twoPullRequestPanel();
    $api->forceFill(['pull_request_state' => 'merged'])->save();

    $body = $panel();
    expect($body['state'])->toBe('partial')->and($body['openCount'])->toBe(1)
        ->and($body['pullRequests'][0]['state'])->toBe('merged')->and($body['pullRequests'][1]['mergeAfter'])->toBeNull();

    $web->forceFill(['ci_status' => 'failing', 'ci_checks' => [
        ['name' => 'tests', 'state' => 'failing', 'durationSeconds' => 160, 'excerpt' => 'boom'],
        ['name' => 'lint', 'state' => 'passing', 'durationSeconds' => 28, 'excerpt' => null],
    ]])->save();

    $body = $panel();
    expect($body['state'])->toBe('blocked')->and($body['banner']['tone'])->toBe('danger')->and($body['banner']['title'])->toBe('Blocked: CI is failing in acme/web')
        ->and(array_column($body['pullRequests'], 'canAskToFix'))->toBe([false, true])
        ->and($body['pullRequests'][1]['ci']['passedChecks'])->toBe(1)->and($body['pullRequests'][1]['ci']['totalChecks'])->toBe(2);
});

it('does not call a pull request ready when its checks never answered', function () {
    [, , , $web, $panel] = twoPullRequestPanel();
    Repository::query()->update(['ci_system' => 'github_actions']);
    $web->forceFill(['ci_status' => null, 'ci_finished_at' => now()])->save();

    $body = $panel();
    expect($body['state'])->toBe('no_answer')
        ->and($body['banner'])->toBe(['title' => 'No answer from CI', 'body' => 'No check answered for the last commit in acme/web. Look at CI before you merge.', 'tone' => 'danger'])
        ->and(array_column($body['pullRequests'], 'hasUnansweredChecks'))->toBe([false, true])
        ->and($body['pullRequests'][1]['ci'])->toBeNull();

    Repository::query()->where('slug', 'acme/web')->update(['ci_system' => 'none']);

    $body = $panel();
    expect($body['state'])->toBe('ready')->and($body['banner']['body'])->toBe('Merge in the order below.')
        ->and(array_column($body['pullRequests'], 'hasUnansweredChecks'))->toBe([false, false]);
});

it('rewrites the merge order and refreshes the sibling blocks, and rejects bad input', function () {
    Queue::fake();
    [$thread, $owner, $api, $web] = twoPullRequestPanel();
    $order = fn (array $ids) => $this->actingAs($owner)->putJson("/threads/{$thread->public_id}/pull-requests/order", ['order' => $ids]);

    $order([$web->id, $api->id])->assertOk();

    expect([$web->refresh()->merge_position, $api->refresh()->merge_position])->toBe([1, 2]);
    Queue::assertPushed(RefreshSiblingBlocksJob::class, fn (RefreshSiblingBlocksJob $job): bool => $job->threadId === $thread->id);

    $order([$api->id, 999999])->assertUnprocessable();
    $order([$api->id])->assertUnprocessable();
    $order(range(1, 51))->assertUnprocessable()->assertJsonValidationErrors(['order' => 'more than 50']);
    expect($web->refresh()->merge_position)->toBe(1);
});

it('lets a person with whom a private thread is shared reorder and ask to fix', function () {
    Queue::fake();
    [$thread, , $api, $web] = twoPullRequestPanel();
    $viewer = User::factory()->create();
    $thread->forceFill(['visibility' => ThreadVisibility::Private])->save();
    ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $viewer->id]);
    $web->forceFill(['ci_status' => 'failing'])->save();

    $this->actingAs($viewer)->getJson("/threads/{$thread->public_id}/pull-requests")->assertOk()->assertJsonPath('canDrive', true);
    $this->actingAs($viewer)->putJson("/threads/{$thread->public_id}/pull-requests/order", ['order' => [$web->id, $api->id]])->assertOk();
    $this->actingAs($viewer)->postJson("/threads/{$thread->public_id}/pull-requests/{$web->id}/fix")->assertStatus(202);

    Queue::assertPushed(RetryRepositoryCiJob::class, 1);
});

it('answers a private thread like a missing one for another user and an admin', function (string $stranger) {
    Queue::fake();
    $world = VisibilityWorld::build();
    $row = $world->pullRequestRow->id;

    foreach ([['GET', '/threads/%s/pull-requests', []], ['PUT', '/threads/%s/pull-requests/order', ['order' => [$row]]], ['POST', "/threads/%s/pull-requests/{$row}/fix", []]] as [$method, $uri, $payload]) {
        $hidden = $this->actingAs($world->{$stranger})->json($method, sprintf($uri, $world->thread->id), $payload);

        expect($hidden->getStatusCode())->toBe(404)->and($hidden->json('message'))->toContain('No query results for model')->and($hidden->getContent())->not->toContain(VisibilityWorld::TITLE);
    }
})->with(['other', 'admin']);
