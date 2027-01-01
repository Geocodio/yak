<?php

use App\Enums\RepositoryRole;
use App\Enums\ThreadOwnerSide;
use App\Jobs\Threads\MergeAllPullRequestsJob;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    Queue::fake();
    foreach (['example/api', 'example/web'] as $slug) {
        Repository::factory()->create(['slug' => $slug, 'github_full_name' => $slug]);
    }
    $this->owner = User::factory()->create(['name' => 'Test person']);
    $this->thread = threadWithChanges($this->owner);
    $this->headers = phoneHeadersFor($this->owner);
    $this->api = $this->thread->repositories()->where('repo', 'example/api')->firstOrFail();
    $this->api->update([
        'pull_request_number' => 41, 'pull_request_state' => 'open', 'pull_request_title' => 'Retry failed uploads',
        'pull_request_url' => 'https://github.com/example/api/pull/41', 'merge_position' => 1,
        'ci_status' => 'passing', 'ci_checks' => [['name' => 'tests', 'state' => 'passing', 'durationSeconds' => 182]],
    ]);
    $this->web = ThreadRepository::factory()->create([
        'thread_id' => $this->thread->id, 'repo' => 'example/web', 'role' => RepositoryRole::Changes, 'branch' => 'yak/retry-failed-uploads',
        'pull_request_number' => 12, 'pull_request_state' => 'open', 'pull_request_title' => 'Retry failed uploads',
        'pull_request_url' => 'https://github.com/example/web/pull/12', 'merge_position' => 2, 'merge_reason' => 'It uses the new upload endpoint.',
        'ci_status' => 'failing', 'ci_checks' => [['name' => 'lint', 'state' => 'failing', 'durationSeconds' => 40, 'excerpt' => 'src/uploads.ts:3 unused import']],
    ]);
    $this->path = fn (string $suffix = ''): string => appThreadPath($this->thread, '/pull-requests' . $suffix);
});

it('shows a blocked panel with two pull requests', function () {
    $response = $this->getJson(($this->path)(), $this->headers)->assertOk()
        ->assertJsonPath('state', 'blocked')
        ->assertJsonPath('pullRequests.1.canAskToFix', true)
        ->assertJsonPath('pullRequests.0.canAskToFix', false)
        ->assertJsonPath('pullRequests.1.mergeAfter.number', 41)
        ->assertJsonPath('pullRequests.1.mergeAll.mergesAfter', [$this->api->id])
        ->assertJsonPath('canDrive', true);

    ContractFixture::assertMatches('app', 'pull-requests', $response->json(), volatile: ['pullRequests.*.rowId', 'pullRequests.*.mergeAll.mergesAfter.*']);
});

it('shows an empty panel with a context repository', function () {
    $thread = threadWithChanges($this->owner, ['public_id' => 'b2c3d4e5']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'example/docs', 'role' => RepositoryRole::Context]);

    $response = $this->getJson(appThreadPath($thread, '/pull-requests'), $this->headers)->assertOk()
        ->assertJsonPath('state', 'none')
        ->assertJsonPath('pullRequests', [])
        ->assertJsonPath('withoutPullRequest.1.reason', 'context');

    ContractFixture::assertMatches('app', 'pull-requests-none', $response->json());
});

it('saves the merge order, answers a repeat the same and refuses an order that does not fit', function () {
    $order = [$this->web->id, $this->api->id];

    foreach ([1, 2] as $attempt) {
        $response = $this->putJson(($this->path)('/order'), ['order' => $order], $this->headers)->assertOk()->assertExactJson(['status' => 'updated']);
    }

    expect($this->web->refresh()->merge_position)->toBe(1)
        ->and($this->api->refresh()->merge_position)->toBe(2);
    ContractFixture::assertMatches('app', 'pull-requests-order', $response->json());

    $once = 'The order must list each pull request of this thread exactly once.';

    foreach ([
        'a missing id' => [['order' => [$this->api->id]], $once],
        'a duplicate' => [['order' => [1, 1]], $once],
        'fifty one ids' => [['order' => range(1, 51)], null],
        'not a list' => [['order' => 'x'], null],
        'nothing' => [[], null],
    ] as $case => [$body, $message]) {
        $refused = $this->putJson(($this->path)('/order'), $body, $this->headers)->assertStatus(422)->assertJsonPath('error', 'validation_failed');

        expect($refused->json('details.errors.order'))->not->toBeEmpty($case);
        $message === null || expect($refused->json('details.errors.order.0'))->toBe($message, $case);
    }

    expect($this->api->refresh()->merge_position)->toBe(2);
});

it('asks Yak to fix failing CI once, also on the pull request of a sub-thread', function () {
    foreach ([1, 2] as $attempt) {
        $response = $this->postJson(($this->path)("/{$this->web->id}/fix"), [], $this->headers)->assertOk()->assertExactJson(['status' => 'sent']);
    }

    Queue::assertPushed(RetryRepositoryCiJob::class, 1);
    ContractFixture::assertMatches('app', 'pull-request-fix', $response->json());

    $child = Thread::factory()->create(['repo' => $this->thread->repo, 'parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id, 'owner_user_id' => $this->owner->id, 'created_by_user_id' => $this->owner->id]);
    $row = ThreadRepository::factory()->for($child)->withPullRequest(43)->create(['repo' => $this->thread->repo, 'ci_status' => 'failing', 'ci_checks' => [['name' => 'lint', 'state' => 'failing']]]);
    $listed = collect($this->getJson(($this->path)(), $this->headers)->json('pullRequests'))->firstWhere('rowId', $row->id);
    expect($listed['canAskToFix'])->toBeTrue();

    $this->postJson(($this->path)("/{$row->id}/fix"), [], $this->headers)->assertOk();
    Queue::assertPushed(RetryRepositoryCiJob::class, fn (RetryRepositoryCiJob $job): bool => $job->threadRepositoryId === $row->id);
});

it('refuses a fix that does not apply', function () {
    $response = $this->postJson(($this->path)("/{$this->api->id}/fix"), [], $this->headers)->assertStatus(409)
        ->assertJsonPath('error', 'ci_not_failing')
        ->assertJsonPath('message', 'CI is not failing on this pull request.');
    ContractFixture::assertMatches('app', 'error-ci-not-failing', $response->json());

    $failingElsewhere = ['repo' => 'example/web', 'role' => RepositoryRole::Changes, 'ci_status' => 'failing', 'pull_request_number' => 12, 'pull_request_state' => 'open', 'pull_request_url' => 'https://github.com/example/web/pull/12'];
    $closed = threadWithChanges($this->owner, ['public_id' => 'c3d4e5f6', 'name' => 'closed-work', 'status' => 'closed']);
    $closedRow = ThreadRepository::factory()->create(['thread_id' => $closed->id, ...$failingElsewhere]);
    $this->postJson(appThreadPath($closed, "/pull-requests/{$closedRow->id}/fix"), [], $this->headers)->assertStatus(409)->assertJsonPath('error', 'thread_closed');

    $withoutPullRequest = ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'example/lib', 'role' => RepositoryRole::Primary]);

    foreach (['another thread' => $closedRow->id, 'no pull request' => $withoutPullRequest->id, 'unknown' => 9999999999] as $case => $id) {
        expect($this->postJson(($this->path)("/{$id}/fix"), [], $this->headers)->status())->toBe(404, $case);
    }

    $this->thread->update(['owner_side' => ThreadOwnerSide::Device]);
    $this->postJson(($this->path)("/{$this->web->id}/fix"), [], $this->headers)->assertStatus(409)->assertJsonPath('error', 'thread_owned_by_device');
    Queue::assertNothingPushed();
});

it('merges only what is clean, with the remembered method, as a run', function () {
    Http::preventStrayRequests();
    $this->owner->forceFill(['github_access_token' => 'gho_person'])->save();
    $this->web->delete();
    $clean = ['pull_request_head_sha' => 'abc123def', 'pull_request_mergeable_state' => 'clean', 'pull_request_is_draft' => false, 'pull_request_state' => 'open', 'ci_status' => 'passing'];

    foreach ([
        'blocked' => ['pull_request_mergeable_state' => 'blocked'],
        'conflicts' => ['pull_request_mergeable_state' => 'dirty'],
        'a draft' => ['pull_request_is_draft' => true],
        'failing required checks' => ['ci_status' => 'failing'],
        'nothing open' => ['pull_request_state' => 'merged'],
    ] as $case => $change) {
        $this->api->update([...$clean, ...$change]);
        $refused = $this->postJson(($this->path)('/merge'), [], $this->headers)->assertStatus(409);

        expect($refused->json('error'))->toBe('merge_not_clean', $case);
        $case === 'blocked' && ContractFixture::assertMatches('app', 'error-merge-not-clean', $refused->json());
    }

    $this->api->update($clean);
    $this->owner->forceFill(['github_access_token' => null])->save();
    $this->postJson(($this->path)('/merge'), [], $this->headers)->assertStatus(409)->assertJsonPath('error', 'github_token_needed');
    Queue::assertNothingPushed();

    $this->owner->forceFill(['github_access_token' => 'gho_person'])->save();
    $response = $this->postJson(($this->path)('/merge'), [], $this->headers)->assertStatus(202)
        ->assertJsonPath('status', 'merging')
        ->assertJsonPath('run.kind', 'pull-request.merge-all')
        ->assertJsonPath('run.status', 'pending');

    Queue::assertPushed(MergeAllPullRequestsJob::class, fn (MergeAllPullRequestsJob $job): bool => $job->method === null && $job->seenHeadShas === [$this->api->id => 'abc123def']);
    Http::assertNothingSent();
    ContractFixture::assertMatches('app', 'pull-request-merge', $response->json(), volatile: ['run.id', 'run.startedAt']);
});
