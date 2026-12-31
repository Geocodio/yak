<?php

use App\Enums\TurnState;
use App\Events\ThreadEventBroadcast;
use App\Http\Resources\ReviewStatusData;
use App\Jobs\Threads\CheckArmedMergeJob;
use App\Models\ArmedMerge;
use App\Models\Repository;
use App\Models\ReviewAddressRound;
use App\Models\ReviewQuestionCard;
use App\Models\TaskRun;
use App\Services\Threads\PullRequests\ArmedMerges;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/merging_helpers.php';
require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

/**
 * A merge armed on abc123def, and Yak's review loop on the pull request: an approving review of `$pushed`, which a fix
 * turn pushed. GitHub answers the pull request from `$answer` and its commit list from `$commits`.
 *
 * @return array<string, mixed>
 */
function reviewMergeWorld(array &$answer, array &$commits, string $pushed = 'fff999000'): array
{
    [$owner, $thread, $row] = prMergeWorld(['ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean'], number: 598);
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);
    $armed = prMergeArmed($thread, $row, $owner);
    ReviewAddressRound::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'pr_number' => 598, 'pr_url' => $row->pull_request_url, 'pushed_shas' => [$pushed], 'state' => 'done']);
    $review = addressReview(598, ['commit_sha_reviewed' => $pushed, 'verdict' => 'Approve'], 'acme/api');
    $row->update(['pull_request_head_sha' => $pushed]);
    useGitHubAppKey();
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/api/pulls/598/commits*' => function () use (&$commits) {
            return $commits === [] ? Http::response('', 500) : Http::response(array_map(fn (string $sha): array => ['sha' => $sha], $commits));
        },
        'api.github.com/graphql' => function () use (&$answer) {
            return Http::response($answer);
        },
        'api.github.com/repos/acme/api/pulls/598/merge' => Http::response(['merged' => true]),
    ]);

    return ['thread' => $thread, 'owner' => $owner, 'row' => $row, 'armed' => $armed, 'review' => $review];
}

/** Checks the merge as it was armed, with these changes. */
function reviewMergeCheck(ArmedMerge $armed, array $attributes = []): ArmedMerge
{
    $armed->forceFill(['state' => 'armed', 'reason' => null, 'detail' => null, 'head_sha' => 'abc123def', 'waits_for_review' => false, 'tells_only' => false, 'armed_at' => now()->subSecond(), ...$attributes])->save();
    app()->call([new CheckArmedMergeJob($armed->id), 'handle']);

    return $armed->refresh();
}

/** GitHub's answer at `$head` with one later comment. */
function reviewMergeAnswer(string $head, ?string $commenter = null, bool $isBot = false): array
{
    $comment = ['createdAt' => now()->addMinute()->toIso8601String(), 'author' => ['__typename' => $isBot ? 'Bot' : 'User', 'login' => $commenter], 'url' => 'https://github.com/c', 'bodyText' => 'Fixed'];

    return prMergeAnswer(['headRefOid' => $head, 'comments' => ['nodes' => $commenter === null ? [] : [$comment]]], [prMergeCheck()]);
}

beforeEach(function () {
    Http::preventStrayRequests();
    Event::fake([ThreadEventBroadcast::class]);
    Mail::fake();
    Queue::fake();
});

it('never merges a head that Yak pushed after the person armed the merge', function () {
    $answer = $commits = [];
    ['armed' => $armed] = reviewMergeWorld($answer, $commits);
    $bot = str_replace('[bot]', '', (string) config('yak.channels.github.app_bot_login'));
    $fixes = ['abc123def', 'fff999000'];
    $mixed = ['abc123def', 'eee111000', 'fff999000'];

    // name => [commits, commenter, is a bot, the merge only tells, state, reason]
    $cases = [
        'only fix commits, and Yak says so' => [$fixes, $bot, true, false, 'cancelled', 'ready'],
        'a commit of a person among them' => [$mixed, null, false, false, 'paused', 'commit'],
        'the list does not hold the seen commit' => [['fff999000'], null, false, false, 'paused', 'commit'],
        'the commits cannot be read' => [[], null, false, false, 'paused', 'commit'],
        'a comment of a person while Yak fixes' => [$fixes, 'priya', false, false, 'paused', 'comment'],
        'only telling, after a comment and a commit of a person' => [$mixed, 'priya', false, true, 'cancelled', 'ready'],
    ];
    $actual = $expected = [];

    foreach ($cases as $name => [$list, $commenter, $isBot, $tellsOnly, $state, $reason]) {
        $commits = $list;
        $answer = reviewMergeAnswer('fff999000', $commenter, $isBot);
        $armed = reviewMergeCheck($armed, ['tells_only' => $tellsOnly]);
        $actual[$name] = [$armed->state, $armed->reason];
        $expected[$name] = [$state, $reason];

        if ($reason === 'ready' && $armed->reason === 'ready') {
            expect($armed->detail)->toBe(['sha' => 'fff999000'], $name);
        }
    }

    expect($actual)->toBe($expected);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
});

it('judges a head that a fix turn pushes only after the turn has ended', function () {
    $answer = reviewMergeAnswer('fff999000');
    $commits = ['abc123def', 'fff999000'];
    ['armed' => $armed, 'row' => $row, 'thread' => $thread] = reviewMergeWorld($answer, $commits);
    ReviewAddressRound::query()->update(['pushed_shas' => null]);
    $row->update(['review_fix_run_id' => TaskRun::factory()->create(['thread_id' => $thread->id])->id]);

    expect(reviewMergeCheck($armed)->state)->toBe('armed');

    $row->update(['review_fix_run_id' => null]);

    expect(reviewMergeCheck($armed)->only('state', 'reason'))->toBe(['state' => 'paused', 'reason' => 'commit']);
});

it('waits for open review work, also after the fix turn stopped, and merges the seen head once it is done', function () {
    $answer = reviewMergeAnswer('abc123def');
    $commits = ['abc123def'];
    ['armed' => $armed, 'row' => $row, 'thread' => $thread, 'review' => $review] = reviewMergeWorld($answer, $commits, 'abc123def');
    $finding = addressFinding($review, 'must_fix');

    expect(reviewMergeCheck($armed)->only('state', 'waits_for_review'))->toBe(['state' => 'armed', 'waits_for_review' => true]);

    ReviewAddressRound::query()->delete();

    foreach (['failed', 'no_push', 'person', 'rounds'] as $stop) {
        $row->update(['review_stopped_for' => $stop]);

        expect(reviewMergeCheck($armed, ['waits_for_review' => true])->state)->toBe('armed', $stop);
    }

    $row->update(['review_stopped_for' => null]);
    $finding->delete();
    $question = addressFinding($review, 'should_fix', ['is_question' => true]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Completed]);
    $card = ReviewQuestionCard::factory()->create(['thread_id' => $thread->id, 'task_run_id' => $run->id, 'state' => 'open', 'steps' => [reviewStep("finding:{$question->id}")]]);

    expect(reviewMergeCheck($armed)->only('state', 'waits_for_review'))->toBe(['state' => 'armed', 'waits_for_review' => true]);

    $card->delete();
    $question->delete();
    $review->update(['commit_sha_reviewed' => 'old000']);
    $row->forceFill(['pull_request_head_moved_at' => now()])->saveQuietly();

    expect(reviewMergeCheck($armed)->only('state', 'waits_for_review'))->toBe(['state' => 'armed', 'waits_for_review' => true]);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');

    $review->update(['commit_sha_reviewed' => 'abc123def']);

    expect(reviewMergeCheck($armed, ['waits_for_review' => true])->state)->toBe('merged');
});

it('never merges when the person only asked to be told', function () {
    $answer = reviewMergeAnswer('abc123def');
    $commits = ['abc123def'];
    ['row' => $row, 'thread' => $thread, 'owner' => $owner] = reviewMergeWorld($answer, $commits, 'abc123def');

    $this->actingAs($owner)->postJson(route('threads.pull-requests.armed-merge.store', ['thread' => $thread, 'row' => $row->id]), ['head_sha' => 'abc123def', 'tells_only' => true])
        ->assertCreated()->assertJsonPath('tellsOnly', true);
    $armed = ArmedMerge::query()->open()->sole();
    app()->call([new CheckArmedMergeJob($armed->id), 'handle']);

    expect($armed->refresh()->only('state', 'reason'))->toBe(['state' => 'cancelled', 'reason' => 'ready']);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
});

it('keeps the wait for the review when Yak addresses what stopped the merge', function () {
    $answer = $commits = [];
    ['armed' => $armed, 'row' => $row, 'thread' => $thread, 'owner' => $owner] = reviewMergeWorld($answer, $commits, 'abc123def');
    $armed->update(['state' => 'paused', 'reason' => 'comment', 'waits_for_review' => true]);

    expect(app(ArmedMerges::class)->arm($thread, $row, $owner, null, null, 'menu')->waits_for_review)->toBeTrue();
});

it('tells the person once the checks pass when no review of the pull request will come', function (bool $isReviewed, string $status) {
    [$owner, $thread, $row] = prMergeWorld(number: 598);
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => $isReviewed]);
    $armed = prMergeArmed($thread, $row, $owner, ['tells_only' => true]);
    Http::fake(['api.github.com/graphql' => Http::response(prMergeAnswer([], [prMergeCheck()]))]);

    expect(ReviewStatusData::for($row)['key'])->toBe($status);
    app()->call([new CheckArmedMergeJob($armed->id), 'handle']);

    expect($armed->refresh()->only('state', 'reason'))->toBe(['state' => 'cancelled', 'reason' => 'ready']);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
})->with([
    'reviews are off' => [false, 'off'],
    'not reviewed yet' => [true, 'not_reviewed'],
]);
