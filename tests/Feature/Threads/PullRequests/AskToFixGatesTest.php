<?php

use App\Channels\GitHub\AppService;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadVisibility;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\PullRequests\CiCheckDetails;
use App\Services\Threads\PullRequests\RepositoryCiRetry;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);
});

function failingRowToFix(array $thread = []): array
{
    $owner = User::factory()->create();
    $thread = Thread::factory()->create($thread + ['owner_user_id' => $owner->id, 'visibility' => ThreadVisibility::Team]);
    $row = ThreadRepository::factory()->for($thread)->changes()->withPullRequest(188)->create([
        'repo' => 'acme/web', 'ci_status' => 'failing', 'ci_retry_count' => 3, 'ci_checks' => [['name' => 'tests', 'state' => 'failing', 'excerpt' => 'boom']],
    ]);

    return [$thread, $owner, $row, "/threads/{$thread->public_id}/pull-requests/{$row->id}/fix"];
}

it('refuses with 409 to fix a thread that a device owns or that is closed', function (Closure $change) {
    [$thread, $owner, , $url] = failingRowToFix();
    $change($thread);

    $this->actingAs($owner)->postJson($url)->assertStatus(409);

    Queue::assertNothingPushed();
})->with([
    'device owned' => [fn (Thread $thread) => $thread->forceFill(['owner_side' => ThreadOwnerSide::Device])->save()],
    'closed' => [fn (Thread $thread) => $thread->forceFill(Thread::factory()->closed()->make()->only(['status', 'closed_at', 'close_reason']))->save()],
]);

it('refuses with 409 when CI is not failing', function (?string $ciStatus) {
    [, $owner, $row, $url] = failingRowToFix();
    $row->forceFill(['ci_status' => $ciStatus])->save();

    $this->actingAs($owner)->postJson($url)->assertStatus(409);

    Queue::assertNothingPushed();
})->with(['passing', null]);

it('queues one retry with the failing output, without spending the retry budget', function () {
    [, $owner, $row, $url] = failingRowToFix();

    $this->actingAs($owner)->postJson($url)->assertStatus(202)->assertJson(['ok' => true]);

    Queue::assertPushed(RetryRepositoryCiJob::class, 1);
    Queue::assertPushed(RetryRepositoryCiJob::class, fn (RetryRepositoryCiJob $job): bool => $job->threadRepositoryId === $row->id && str_contains((string) $job->output, 'boom'));
    expect($row->refresh()->ci_retry_count)->toBe(3);
});

it('asks GitHub for the check runs of a commit only with an installation and a commit', function (int $installation, string $sha, array $expected) {
    config()->set('yak.channels.github.installation_id', $installation);
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('getCheckRunSummaries')->times(count($expected))->with(7, 'acme/web', 'abc')->andReturn([['name' => 'build', 'conclusion' => 'success', 'durationSeconds' => 5, 'url' => null]]);

    expect(CiCheckDetails::collect($github, 'acme/web', $sha, null))->toBe($expected);
})->with([
    'both' => [7, 'abc', [['name' => 'build', 'state' => 'passing', 'durationSeconds' => 5, 'excerpt' => null, 'url' => null]]],
    'no installation' => [0, 'abc', []],
    'no commit' => [7, '', []],
]);

it('stores the check details on the row with a CI result', function () {
    [, , $row] = failingRowToFix();
    $checks = CiCheckDetails::build([['name' => 'build', 'conclusion' => 'success', 'durationSeconds' => 5, 'url' => null], ['name' => 'tests', 'conclusion' => 'failure', 'durationSeconds' => 9, 'url' => null]], "## tests (https://x/1)\n\nboom");

    app(RepositoryCiRetry::class)->handleResult($row, false, 'boom', 'abc', $checks);

    $stored = $row->refresh()->ci_checks;
    expect(array_column($stored, 'state', 'name'))->toBe(['build' => 'passing', 'tests' => 'failing'])->and($stored[1]['excerpt'])->toBe('boom');
});
