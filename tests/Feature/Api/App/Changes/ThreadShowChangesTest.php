<?php

use App\Enums\RepositoryRole;
use App\Enums\ThreadStatus;
use App\Http\Resources\ThreadDiffData;
use App\Models\CoOwnerRequest;
use App\Models\Thread;
use App\Models\ThreadDiffRepository;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\PullRequests\OpenPullRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\ContractFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    $this->owner = User::factory()->create(['name' => 'Test person']);
    $this->thread = threadWithChanges($this->owner);
});

it('shows diff totals and Open PR, then the pull request once it is open', function () {
    $volatile = ['thread.id', 'thread.rootThreadId', 'thread.preview.targets.*.threadId', 'messages.*.id', 'messages.*.uuid', 'question.taskId', 'teleport.command', 'teleport.link'];
    $headers = phoneHeadersFor($this->owner);

    $response = $this->getJson(appThreadPath($this->thread), $headers)->assertOk()
        ->assertJsonPath('diffTotals', ['additions' => 12, 'deletions' => 5, 'filesCount' => 3])
        ->assertJsonPath('canOpenPullRequest', true)
        ->assertJsonPath('publishWarning', false)
        ->assertJsonPath('pullRequests', []);
    ContractFixture::assertMatches('app', 'thread-with-changes', $response->json(), $volatile);

    $this->thread->repositories()->where('repo', 'example/api')->update(['pull_request_number' => 41, 'pull_request_url' => 'https://github.com/example/api/pull/41']);

    $response = $this->getJson(appThreadPath($this->thread), $headers)->assertOk()
        ->assertJsonPath('pullRequest', ['number' => 41, 'url' => 'https://github.com/example/api/pull/41'])
        ->assertJsonPath('thread.pullRequestCount', 1)
        ->assertJsonPath('canOpenPullRequest', false);
    ContractFixture::assertMatches('app', 'thread-with-pull-request', $response->json(), $volatile);
});

it('offers Open PR only when there is something this person may publish', function () {
    $canOpen = fn (Thread $thread, User $viewer): bool => app(OpenPullRequest::class)->canOpen($thread->fresh(), $viewer);

    expect($canOpen($this->thread, $this->owner))->toBeTrue();

    // Sharing makes the thread private: the recipient publishes only after the owner did once.
    $recipient = shareThreadWith($this->thread, $this->owner);
    expect($canOpen($this->thread, $recipient))->toBeFalse();
    $this->thread->update(['publish_acknowledged_at' => now()]);
    expect($canOpen($this->thread, $recipient))->toBeTrue();

    $states = [
        'closed' => [false, fn (Thread $thread) => $thread->update(['status' => ThreadStatus::Closed])],
        'pull request open' => [false, fn (Thread $thread) => $thread->repositories()->where('repo', 'example/api')->update(['pull_request_number' => 41, 'pull_request_url' => 'https://github.com/example/api/pull/41'])],
        'opening' => [false, fn (Thread $thread) => $thread->update(['pull_request_opening_state' => 'opening', 'pull_request_opening_at' => now()])],
        'failed opening' => [true, fn (Thread $thread) => $thread->update(['pull_request_opening_state' => 'failed', 'pull_request_opening_error' => 'Yak could not reach GitHub.', 'pull_request_opening_at' => now()])],
        'held' => [false, fn (Thread $thread) => CoOwnerRequest::factory()->create(['task_id' => $thread->pullRequestTask()->id, 'root_task_id' => $thread->pullRequestTask()->rootTask()->id])],
        'empty diff' => [false, function (Thread $thread) {
            $thread->diff->update(['files_count' => 0]);
            ThreadDiffRepository::query()->delete();
        }],
        'no diff' => [false, fn (Thread $thread) => $thread->diff->delete()],
        'scratch only' => [false, function (Thread $thread) {
            $thread->diff->update(['files_count' => 0]);
            ThreadDiffRepository::query()->update(['is_throwaway' => true]);
        }],
    ];

    foreach ($states as $state => [$expected, $arrange]) {
        DB::beginTransaction();
        $arrange($this->thread->fresh());

        expect($canOpen($this->thread, $this->owner))->toBe($expected, $state);

        if ($state === 'no diff') {
            expect(ThreadDiffData::totals($this->thread->fresh()))->toBeNull();
        }

        if ($state === 'scratch only') {
            expect(ThreadDiffData::totals($this->thread->fresh())['filesCount'])->toBe(1);
        }

        DB::rollBack();
    }
});

it('counts files the same way the Changes view does', function () {
    ThreadDiffRepository::factory()->create(['thread_diff_id' => $this->thread->diff->id, 'repo' => 'example/scratch', 'is_throwaway' => true, 'files_count' => 4, 'additions' => 40, 'deletions' => 9]);

    $header = ThreadDiffData::build($this->thread)['diff'];
    $totals = ThreadDiffData::totals($this->thread);

    expect($totals)->toBe([
        'additions' => $header['additions'],
        'deletions' => $header['deletions'],
        'filesCount' => $header['filesCount'] + $header['throwawayFilesCount'],
        'pullRequestFilesCount' => $header['filesCount'],
    ])->and($totals['filesCount'])->toBe(7)->and($totals['pullRequestFilesCount'])->toBe(3);
});

it('lists every pull request in merge order with its state and checks', function () {
    $headers = phoneHeadersFor($this->owner);
    $api = $this->thread->repositories()->where('repo', 'example/api')->firstOrFail();
    $api->update(['pull_request_number' => 41, 'pull_request_url' => 'https://github.com/example/api/pull/41', 'pull_request_state' => 'open', 'merge_position' => 2, 'ci_status' => 'running']);
    $web = ThreadRepository::factory()->create([
        'thread_id' => $this->thread->id, 'repo' => 'example/web', 'role' => RepositoryRole::Changes,
        'pull_request_number' => 12, 'pull_request_url' => 'https://github.com/example/web/pull/12', 'pull_request_state' => 'merged',
        'merge_position' => 1, 'ci_status' => 'failing',
    ]);
    ThreadRepository::factory()->create([
        'thread_id' => $this->thread->id, 'repo' => 'example/docs', 'role' => RepositoryRole::Context,
        'pull_request_number' => 3, 'pull_request_url' => 'https://github.com/example/docs/pull/3',
    ]);
    $list = fn () => $this->getJson(appThreadPath($this->thread), $headers)->assertOk();

    $response = $list()
        ->assertJsonCount(2, 'pullRequests')
        ->assertJsonPath('pullRequests.0.repository', 'example/web')
        ->assertJsonPath('pullRequests.0.state', 'merged')
        ->assertJsonPath('pullRequests.0.checks', 'failing')
        ->assertJsonPath('pullRequests.1.number', 41)
        ->assertJsonPath('pullRequests.1.state', 'open')
        ->assertJsonPath('pullRequests.1.checks', 'pending');
    ContractFixture::assertMatches('app', 'thread-pull-requests', ['pullRequests' => $response->json('pullRequests')]);

    // Only an open pull request can show as a draft.
    $api->update(['pull_request_is_draft' => true, 'ci_status' => null]);
    $web->update(['pull_request_is_draft' => true, 'ci_status' => null]);
    $response = $list()
        ->assertJsonPath('pullRequests.0.state', 'merged')
        ->assertJsonPath('pullRequests.1.state', 'draft');
    ContractFixture::assertMatches('app', 'thread-pull-requests-draft', ['pullRequests' => $response->json('pullRequests')]);

    $api->update(['pull_request_is_draft' => false, 'pull_request_state' => null]);
    $list()->assertJsonPath('pullRequests.1.state', 'open')->assertJsonPath('pullRequests.1.checks', null);
});
