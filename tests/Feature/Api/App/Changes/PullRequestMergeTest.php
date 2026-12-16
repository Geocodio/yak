<?php

use App\Jobs\Threads\MergeAllPullRequestsJob;
use App\Models\Repository;
use App\Models\User;
use App\Services\Threads\ThreadAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    Queue::fake();
    Http::preventStrayRequests();
    Repository::factory()->create(['slug' => 'example/api', 'github_full_name' => 'example/api']);
    $this->owner = User::factory()->create(['name' => 'Test person', 'github_access_token' => 'gho_person']);
    $this->thread = threadWithChanges($this->owner);
    $this->headers = phoneHeadersFor($this->owner);
    $this->api = $this->thread->repositories()->where('repo', 'example/api')->firstOrFail();
    $this->api->update([
        'pull_request_number' => 41, 'pull_request_state' => 'open', 'pull_request_title' => 'Retry failed uploads',
        'pull_request_url' => 'https://github.com/example/api/pull/41', 'merge_position' => 1, 'pull_request_head_sha' => 'abc123def',
        'pull_request_mergeable_state' => 'clean', 'ci_status' => 'passing',
    ]);
    $this->path = appThreadPath($this->thread, '/pull-requests/merge');
});

it('merges a clean pull request with the remembered method, as a run', function () {
    $response = $this->postJson($this->path, [], $this->headers)->assertStatus(202)
        ->assertJsonPath('status', 'merging')
        ->assertJsonPath('run.kind', 'pull-request.merge-all')
        ->assertJsonPath('run.status', 'pending');

    Queue::assertPushed(MergeAllPullRequestsJob::class, fn (MergeAllPullRequestsJob $job): bool => $job->method === null && $job->seenHeadShas === [$this->api->id => 'abc123def']);
    Http::assertNothingSent();
    ContractFixture::assertMatches('app', 'pull-request-merge', $response->json(), volatile: ['run.id', 'run.startedAt']);
});

it('refuses everything that is not clean with a reason and merges nothing', function (array $change, string $code) {
    $this->api->update($change);

    $response = $this->postJson($this->path, [], $this->headers)->assertStatus(409)->assertJsonPath('error', $code);

    Queue::assertNothingPushed();
    $code === 'merge_not_clean' && ContractFixture::assertMatches('app', 'error-merge-not-clean', $response->json());
})->with([
    'blocked' => [['pull_request_mergeable_state' => 'blocked'], 'merge_not_clean'],
    'conflicts' => [['pull_request_mergeable_state' => 'dirty'], 'merge_not_clean'],
    'a draft' => [['pull_request_is_draft' => true], 'merge_not_clean'],
    'failing required checks' => [['ci_status' => 'failing'], 'merge_not_clean'],
]);

it('refuses without a GitHub token and for a thread with no pull request', function () {
    $this->owner->forceFill(['github_access_token' => null])->save();
    $this->postJson($this->path, [], $this->headers)->assertStatus(409)->assertJsonPath('error', 'github_token_needed');

    $this->owner->forceFill(['github_access_token' => 'gho_person'])->save();
    $this->api->update(['pull_request_state' => 'merged']);
    $this->postJson($this->path, [], $this->headers)->assertStatus(409)->assertJsonPath('error', 'merge_not_clean');
    Queue::assertNothingPushed();
});

it('answers 403 to a person who can see the thread but not drive it', function () {
    $this->partialMock(ThreadAccess::class, fn ($mock) => $mock->shouldReceive('canDrive')->andReturnFalse());

    $this->postJson($this->path, [], $this->headers)->assertForbidden();

    Queue::assertNothingPushed();
});
