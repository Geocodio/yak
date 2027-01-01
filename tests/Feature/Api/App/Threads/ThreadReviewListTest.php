<?php

use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContractFixture;

/** @return array<string, mixed> */
function appPullRequestRow(string $repo, int $number, array $columns = []): array
{
    return [
        'repo' => $repo,
        'pull_request_state' => 'open',
        'pull_request_number' => $number,
        'pull_request_url' => "https://github.com/{$repo}/pull/{$number}",
        'pull_request_head_sha' => "head{$number}",
        'pull_request_opened_at' => now()->subDay(),
        ...$columns,
    ];
}

function appReviewThread(User $user, array $columns = [], array $thread = []): Thread
{
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'repo' => 'example/web', 'last_activity_at' => now()->subHour(), ...$thread]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id] + appPullRequestRow('example/web', 1, $columns));

    return $thread;
}

function appReviewRows(TestResponse $response, string $key): array
{
    return collect($response->json('reviewGroups'))->firstWhere('key', $key)['rows'];
}

it('answers the review tab in the four groups with one pull request line per row', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    $user = User::factory()->create(['name' => 'Test person', 'github_login' => 'test-person']);
    $commented = ['test-person' => ['state' => 'commented', 'commitSha' => 'head1']];
    $approvedOnHead = ['test-person' => ['state' => 'approved', 'commitSha' => 'head1'], 'other-person' => ['state' => 'approved', 'commitSha' => 'head1']];
    $backToYou = appReviewThread($user, ['pull_request_reviews' => $commented, 'pull_request_mergeable_state' => 'dirty', 'ci_status' => 'failing', 'pull_request_is_draft' => true], ['title' => 'Retry failed uploads']);
    $notReviewed = appReviewThread($user, ['ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean'], ['title' => 'Tidy the README']);
    $approved = appReviewThread($user, ['pull_request_reviews' => $approvedOnHead, 'ci_status' => 'running'], ['title' => 'Speed up the importer']);
    $withYak = appReviewThread($user, [], ['title' => 'Add a health check']);
    TaskRun::factory()->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $withYak->id])->id, 'thread_id' => $withYak->id, 'turn_state' => TurnState::Running]);

    $response = $this->getJson('/api/app/v1/threads?filter=review', phoneHeadersFor($user))->assertOk()
        ->assertJsonPath('reviewCount', 2)
        ->assertJsonPath('needsGitHubLink', false)
        ->assertJsonPath('gitHubLinkPath', '/settings/profile')
        ->assertJsonPath('threads', [])
        ->assertJsonPath('reviewGroups.0.label', 'Back to you')
        ->assertJsonPath('reviewGroups.1.label', 'Not reviewed')
        ->assertJsonPath('reviewGroups.2.label', 'With Yak')
        ->assertJsonPath('reviewGroups.3.label', 'Approved by you');

    expect(collect($response->json('reviewGroups'))->pluck('key')->all())->toBe(['back_to_you', 'not_reviewed', 'with_yak', 'approved'])
        ->and(appReviewRows($response, 'back_to_you')[0]['id'])->toBe($backToYou->public_id)
        ->and(appReviewRows($response, 'back_to_you')[0]['type'])->toBe('thread')
        ->and(appReviewRows($response, 'back_to_you')[0]['review'])->toBe([
            'pullRequests' => [['number' => 1, 'url' => 'https://github.com/example/web/pull/1', 'repository' => 'example/web', 'isDraft' => true, 'mergeability' => 'conflicts', 'checks' => 'failing', 'approvedByYou' => false]],
            'hasNewCommitsSinceApproval' => false,
            'otherApprovals' => 0,
        ])
        ->and(appReviewRows($response, 'not_reviewed')[0]['id'])->toBe($notReviewed->public_id)
        ->and(appReviewRows($response, 'not_reviewed')[0]['review']['pullRequests'][0])->toMatchArray(['mergeability' => 'no_conflicts', 'checks' => 'passing'])
        ->and(appReviewRows($response, 'with_yak')[0]['id'])->toBe($withYak->public_id)
        ->and(appReviewRows($response, 'with_yak')[0]['review']['pullRequests'][0])->toMatchArray(['mergeability' => 'unknown', 'checks' => null])
        ->and(appReviewRows($response, 'approved')[0]['id'])->toBe($approved->public_id)
        ->and(appReviewRows($response, 'approved')[0]['review']['pullRequests'][0])->toMatchArray(['approvedByYou' => true, 'checks' => 'pending'])
        ->and(appReviewRows($response, 'approved')[0]['review']['otherApprovals'])->toBe(1);

    ContractFixture::assertMatches('app', 'threads-review', $response->json(), ['reviewGroups.*.rows.*.id']);
});

it('sends the review count and the link flag on every filter, and groups on the review tab only', function () {
    $unlinked = User::factory()->create(['github_login' => null]);
    appReviewThread(User::factory()->create(['github_login' => 'other-person']));
    $linked = User::factory()->create(['github_login' => 'test-person']);
    appReviewThread($linked);
    $headers = phoneHeadersFor($linked);

    foreach (['', '?filter=mine', '?filter=yak', '?filter=everyone', '?filter=closed', '?search=zzz'] as $query) {
        $this->getJson('/api/app/v1/threads' . $query, $headers)->assertOk()
            ->assertJsonPath('reviewCount', 1)
            ->assertJsonPath('needsGitHubLink', false)
            ->assertJsonMissingPath('reviewGroups');
    }

    $this->getJson('/api/app/v1/threads?filter=review', phoneHeadersFor($unlinked))->assertOk()
        ->assertJsonPath('needsGitHubLink', true)
        ->assertJsonPath('reviewCount', 0)
        ->assertJsonCount(4, 'reviewGroups')
        ->assertJsonPath('reviewGroups.1.rows', []);
});

it('lists every pull request of a thread in merge order with the approval of each', function () {
    $user = User::factory()->create(['github_login' => 'test-person']);
    $approval = ['test-person' => ['state' => 'approved', 'commitSha' => 'head1']];
    $thread = appReviewThread($user, ['merge_position' => 2, 'pull_request_reviews' => $approval]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id] + appPullRequestRow('example/api', 9, ['merge_position' => 1]));

    $response = $this->getJson('/api/app/v1/threads?filter=review', phoneHeadersFor($user))->assertOk();
    $rows = appReviewRows($response, 'not_reviewed') ?: appReviewRows($response, 'back_to_you');
    $pullRequests = collect($rows[0]['review']['pullRequests']);

    expect($pullRequests->map(fn (array $pullRequest): string => $pullRequest['repository'] . '#' . $pullRequest['number'])->all())->toBe(['example/api#9', 'example/web#1'])
        ->and($pullRequests->pluck('approvedByYou')->all())->toBe([false, true]);
});

it('puts an approval of an older commit back to the viewer with new commits', function () {
    $user = User::factory()->create(['github_login' => 'test-person']);
    appReviewThread($user, ['pull_request_head_sha' => 'head2', 'pull_request_reviews' => ['test-person' => ['state' => 'approved', 'commitSha' => 'head1']]]);

    $row = appReviewRows($this->getJson('/api/app/v1/threads?filter=review', phoneHeadersFor($user))->assertOk(), 'back_to_you')[0];

    expect($row['review']['hasNewCommitsSinceApproval'])->toBeTrue()
        ->and($row['review']['pullRequests'][0]['approvedByYou'])->toBeFalse();
});

it('lists open pull requests of visible threads, and those of a sub-thread on its main row', function () {
    $user = User::factory()->create(['github_login' => 'test-person']);
    $own = appReviewThread($user);

    foreach (['merged' => 2, 'closed' => 3] as $state => $number) {
        ThreadRepository::factory()->create(['thread_id' => $own->id] + appPullRequestRow("example/{$state}", $number, ['pull_request_state' => $state]));
    }

    $hidden = privateThreadOf(User::factory()->create(), ['created_by_user_id' => $user->id]);
    ThreadRepository::factory()->create(['thread_id' => $hidden->id] + appPullRequestRow('example/web', 4));
    $root = Thread::factory()->create(['created_by_user_id' => $user->id, 'repo' => 'example/web']);
    $child = Thread::factory()->child($root)->create(['created_by_user_id' => $user->id, 'repo' => 'example/api']);
    ThreadRepository::factory()->create(['thread_id' => $child->id] + appPullRequestRow('example/api', 5));

    $response = $this->getJson('/api/app/v1/threads?filter=review', phoneHeadersFor($user))->assertOk()->assertJsonPath('reviewCount', 2);
    $rows = collect(appReviewRows($response, 'not_reviewed'))->keyBy('id');

    expect($rows->keys()->sort()->values()->all())->toBe(collect([$own->public_id, $root->public_id])->sort()->values()->all())
        ->and(array_column($rows[$own->public_id]['review']['pullRequests'], 'number'))->toBe([1])
        ->and($rows[$root->public_id]['review']['pullRequests'][0])->toMatchArray(['number' => 5, 'repository' => 'example/api']);
});

it('keeps the review count when the review tab is searched, and adds no task items there', function () {
    $user = User::factory()->create(['github_login' => 'test-person']);
    appReviewThread($user, [], ['title' => 'Retry failed uploads']);
    appReviewThread($user, ['pull_request_number' => 2], ['title' => 'Tidy the README']);
    YakTask::factory()->create(['thread_id' => null, 'status' => TaskStatus::AwaitingClarification, 'started_by_user_id' => $user->id, 'description' => 'Pick the upload limit']);

    $response = $this->getJson('/api/app/v1/threads?filter=review&search=upload', phoneHeadersFor($user))->assertOk()
        ->assertJsonPath('reviewCount', 2)
        ->assertJsonPath('needsYou', []);

    expect(appReviewRows($response, 'not_reviewed'))->toHaveCount(1);
});

it('reads the review tab without calls to GitHub and with a flat query count', function () {
    Http::fake([]);
    $user = User::factory()->create(['github_login' => 'test-person']);
    $headers = phoneHeadersFor($user);
    $countQueries = function () use ($headers): int {
        DB::flushQueryLog();
        $this->getJson('/api/app/v1/threads?filter=review', $headers)->assertOk();

        return count(DB::getQueryLog());
    };
    appReviewThread($user);
    $countQueries();
    DB::enableQueryLog();
    $oneRow = $countQueries();

    foreach (range(2, 6) as $number) {
        appReviewThread($user, ['pull_request_number' => $number]);
    }

    expect($countQueries())->toBe($oneRow);
    Http::assertNothingSent();
});
