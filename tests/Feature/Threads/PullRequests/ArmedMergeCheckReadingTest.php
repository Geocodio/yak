<?php

use App\Channels\GitHub\GitHubAsPerson;
use App\Enums\GitHubVisibility;
use App\Enums\TurnState;
use App\Events\ThreadEventBroadcast;
use App\Exceptions\GitHubNeedsToken;
use App\Exceptions\GitHubRequestFailed;
use App\Jobs\Threads\CheckArmedMergeJob;
use App\Models\ArmedMerge;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Services\Threads\PullRequests\ArmedMerges;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/MergeRuleHelpers.php';

beforeEach(function () {
    freezeTestClock();
    Event::fake([ThreadEventBroadcast::class]);
    Queue::fake();
    $this->notice = mergeRuleNotice();
    mergeRuleReview();
});

it('does nothing for a merge that is not armed', function (string $state) {
    ['armed' => $armed] = mergeRuleWorld(['state' => $state]);

    expect(mergeRuleRun($armed, false))->state->toBe($state)->checked_at->toBeNull();
})->with(['paused', 'held', 'merged', 'cancelled', 'failed']);

it('does nothing for a merge id that does not exist', function () {
    $github = Mockery::mock(GitHubAsPerson::class);
    $github->shouldNotReceive('pullRequest');

    (new CheckArmedMergeJob(999999))->handle($github, mergeRuleMerger(), app(ArmedMerges::class));

    expect(ArmedMerge::query()->count())->toBe(0);
});

it('leaves a pull request that another check holds for the next run', function () {
    ['armed' => $armed] = mergeRuleWorld();
    Cache::lock('armed-merge:acme/api#7', 120)->get();

    expect(mergeRuleRun($armed, false))->state->toBe('armed')->checked_at->toBeNull();
});

it('cancels an armed merge that names no pull request, without telling anybody', function () {
    ['armed' => $armed] = mergeRuleWorld(['thread_repository_id' => null, 'repo' => null, 'pull_request_number' => null]);

    expect(mergeRuleRun($armed, false))->state->toBe('cancelled')->reason->toBeNull();
    $this->notice->shouldNotHaveReceived('send');
});

it('leaves a stopped merge that names no pull request as it is', function () {
    ['armed' => $armed] = mergeRuleWorld(['thread_repository_id' => null, 'repo' => null, 'pull_request_number' => null, 'state' => 'held', 'reason' => 'draft']);

    expect(mergeRuleRun($armed, false))->state->toBe('held')->reason->toBe('draft')
        ->and(ThreadEvent::query()->where('type', 'armed_merge')->count())->toBe(0);
});

it('gives up after a day and not a second before', function (int $seconds, string $state, ?string $reason) {
    ['armed' => $armed] = mergeRuleWorld(['armed_at' => now()->subSeconds($seconds)]);

    $armed = mergeRuleRun($armed, $state === 'armed' ? mergeRuleState(['checks' => [mergeRuleCheck('tests', 'running')]]) : false);

    expect($armed)->state->toBe($state)->reason->toBe($reason)->checked_at->not->toBeNull();
    $state === 'armed' ? $this->notice->shouldNotHaveReceived('send') : $this->notice->shouldHaveReceived('send')->once();
})->with([
    'exactly a day' => [86400, 'armed', null],
    'past a day' => [86401, 'cancelled', 'expired'],
]);

it('fails or keeps waiting when GitHub does not answer the question', function (Closure $answer, string $state, ?string $reason, ?string $message) {
    ['armed' => $armed] = mergeRuleWorld();

    $armed = mergeRuleRun($armed, $answer());

    expect($armed)->state->toBe($state)->reason->toBe($reason)->and($armed->detail['message'] ?? null)->toBe($message);
    $state === 'armed' ? $this->notice->shouldNotHaveReceived('send') : $this->notice->shouldHaveReceived('send')->once();
})->with([
    'no token' => [fn () => new GitHubNeedsToken, 'failed', 'needs_token', 'Mathias needs to connect GitHub again.'],
    'forbidden' => [fn () => new GitHubRequestFailed('Resource not accessible', isForbidden: true), 'failed', 'refused', 'Resource not accessible'],
    'passing fault' => [fn () => new GitHubRequestFailed('Bad gateway'), 'armed', null, null],
    'not shown' => [fn () => null, 'failed', 'refused', "GitHub does not show acme/api#7 to Mathias, or Yak's GitHub app is not installed there."],
]);

it('ends quietly when the pull request was merged or closed elsewhere, keeping the choice only for a merge', function (string $state, ?bool $keepsOpen, array $row, string $reason, ?bool $expected, bool $isByArmer) {
    ['armed' => $armed, 'row' => $pullRequest, 'user' => $user] = mergeRuleWorld(['keeps_open' => $keepsOpen]);
    $other = User::factory()->create();
    $pullRequest->forceFill(array_map(fn (mixed $value): mixed => $value === 'other' ? $other->id : $value, $row))->save();

    $armed = mergeRuleRun($armed, mergeRuleState(['state' => $state]));

    $pullRequest->refresh();
    expect($armed)->state->toBe('cancelled')->reason->toBe($reason)
        ->and($pullRequest->merge_keeps_open)->toBe($expected)
        ->and($pullRequest->merged_by_user_id)->toBe($isByArmer ? $user->id : (isset($row['merged_by_user_id']) ? $other->id : null));
    $this->notice->shouldNotHaveReceived('send');
})->with([
    'merged, keeps open' => ['MERGED', true, [], 'merged_elsewhere', true, true],
    'merged, closes' => ['MERGED', false, [], 'merged_elsewhere', false, true],
    'merged, no choice' => ['MERGED', null, [], 'merged_elsewhere', null, false],
    'closed' => ['CLOSED', true, [], 'closed', null, false],
    'another choice stands' => ['MERGED', true, ['merge_keeps_open' => false], 'merged_elsewhere', false, false],
    'another merger stands' => ['MERGED', true, ['merged_by_user_id' => 'other'], 'merged_elsewhere', null, false],
]);

it('fails a person who may only read, unless they only asked to be told', function (string $permission, bool $tellsOnly, string $state, string $reason) {
    ['armed' => $armed] = mergeRuleWorld(['tells_only' => $tellsOnly]);
    mergeRuleReview(['state' => 'reviewed']);

    $armed = mergeRuleRun($armed, mergeRuleState(['viewerPermission' => $permission]), $state === 'merged' ? mergeRuleMerger('merged') : null);

    expect($armed)->state->toBe($state)->reason->toBe($reason);
    if ($state === 'failed') {
        expect($armed->detail['message'])->toBe('Mathias may not merge in acme/api.');
    }
})->with([
    'read' => ['READ', false, 'failed', 'refused'],
    'triage' => ['TRIAGE', false, 'failed', 'refused'],
    'write' => ['WRITE', false, 'merged', 'merged'],
    'read, tells only' => ['READ', true, 'cancelled', 'ready'],
]);

it('pins a pull request that no thread holds and goes on in the same check', function () {
    ['armed' => $armed] = mergeRuleWorld(['thread_repository_id' => null, 'head_sha' => null, 'armed_at' => now()->subHour()]);

    $armed = mergeRuleRun($armed, mergeRuleState(), mergeRuleMerger('merged'));

    expect($armed)->state->toBe('merged')->head_sha->toBe('abc123')->and($armed->armed_at->equalTo(now()->subHour()))->toBeTrue();
});

it('keeps the seen head of a pull request that no thread holds, and pauses when it moves', function () {
    ['armed' => $armed] = mergeRuleWorld(['thread_repository_id' => null]);

    $armed = mergeRuleRun($armed, mergeRuleState(['headSha' => 'fff999']));

    expect($armed)->state->toBe('paused')->reason->toBe('commit')->head_sha->toBe('abc123');
});

it('pins to the pushed head without merging in the same check', function (?string $waitsFor) {
    ['armed' => $armed] = mergeRuleWorld(['head_sha' => null, 'waits_for_push_from' => $waitsFor, 'armed_at' => now()->subHour()]);

    $armed = mergeRuleRun($armed, mergeRuleState(['headSha' => 'fff999']));

    expect($armed)->state->toBe('armed')->head_sha->toBe('fff999')->waits_for_push_from->toBeNull()
        ->and($armed->armed_at->equalTo(now()))->toBeTrue()
        ->and(ThreadEvent::query()->where('type', 'armed_merge')->count())->toBe(1);
})->with(['the head moved' => ['abc123'], 'a held row that knew no head' => [null]]);

it('pins the unmoved head only once the turn that was to push has ended long enough', function (?int $finishedSecondsAgo, bool $isActive, int $armedSecondsAgo, bool $isPinned) {
    ['armed' => $armed, 'thread' => $thread] = mergeRuleWorld(['head_sha' => null, 'waits_for_push_from' => 'abc123', 'armed_at' => now()->subSeconds($armedSecondsAgo)]);
    if ($finishedSecondsAgo !== null) {
        TaskRun::factory()->create(['thread_id' => $thread->id, 'finished_at' => now()->subSeconds($finishedSecondsAgo), 'turn_state' => TurnState::Completed]);
    }
    if ($isActive) {
        TaskRun::factory()->create(['thread_id' => $thread->id, 'finished_at' => null, 'turn_state' => TurnState::Running]);
    }

    expect(mergeRuleRun($armed, mergeRuleState())->head_sha)->toBe($isPinned ? 'abc123' : null);
})->with([
    'no turn' => [null, false, 1000, false],
    'ended over five minutes ago' => [301, false, 1000, true],
    'ended five minutes ago' => [300, false, 1000, false],
    'another turn runs' => [301, true, 1000, false],
    'ended before the merge was armed' => [900, false, 600, false],
]);

it('pauses on what was said after the merge was armed and names the latest', function (string $kind) {
    ['armed' => $armed] = mergeRuleWorld();

    $armed = mergeRuleRun($armed, mergeRuleState(['activity' => [mergeRuleActivity('sam'), mergeRuleActivity('priya', kind: $kind)]]));

    expect($armed)->state->toBe('paused')->reason->toBe($kind)
        ->and($armed->detail)->toBe(['author' => 'priya', 'excerpt' => 'Wait', 'url' => 'https://github.com/priya', 'reviewState' => $kind === 'review' ? 'COMMENTED' : null, 'count' => 2]);
    $this->notice->shouldHaveReceived('send')->once();
})->with(['comment', 'review']);

it('ignores what was said up to the moment the merge was armed', function () {
    ['armed' => $armed] = mergeRuleWorld();
    $activity = [mergeRuleActivity('sam', now()->subMinute()), mergeRuleActivity('priya', now())];

    expect(mergeRuleRun($armed, mergeRuleState(['activity' => $activity]), mergeRuleMerger('merged'))->state)->toBe('merged');
});

it('does not pause a merge that only tells', function () {
    ['armed' => $armed] = mergeRuleWorld(['tells_only' => true]);

    expect(mergeRuleRun($armed, mergeRuleState(['activity' => [mergeRuleActivity('sam')]])))->state->toBe('cancelled')->reason->toBe('ready');
});

it('skips what Yak said itself only while its review is part of the merge', function (bool $isLoop, array $authors, string $state, ?int $count) {
    config(['yak.channels.github.app_bot_login' => 'yak-bot[bot]']);
    ['armed' => $armed] = mergeRuleWorld(['waits_for_review' => $isLoop]);
    mergeRuleReview(['state' => 'reviewed']);

    $armed = mergeRuleRun($armed, mergeRuleState(['activity' => array_map(mergeRuleActivity(...), $authors)]), $state === 'merged' ? mergeRuleMerger('merged') : null);

    expect($armed->state)->toBe($state)->and($state === 'paused' ? $armed->detail['count'] : null)->toBe($count);
})->with([
    'its own reply' => [true, ['Yak-Bot[bot]'], 'merged', null],
    'its own and a person' => [true, ['sam', 'yak-bot[bot]'], 'paused', 1],
    'no review loop' => [false, ['yak-bot[bot]'], 'paused', 1],
]);

it('shows the words of a comment only to readers who may open its repository', function (bool $isOutside, string $askingRepo, bool $isPublic, string $excerpt) {
    ['armed' => $armed] = mergeRuleWorld(thread: $isOutside ? [] : ['repo' => $askingRepo]);
    if ($isOutside) {
        $armed->update(['thread_id' => Thread::factory()->create(['repo' => $askingRepo])->id]);
    }
    if ($isPublic) {
        Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'github_visibility' => GitHubVisibility::Public]);
    }

    $armed = mergeRuleRun($armed, mergeRuleState(['activity' => [mergeRuleActivity('sam')]]));

    expect($armed->detail['excerpt'])->toBe($excerpt)->and($armed->detail['author'])->toBe('sam');
})->with([
    'outside, another private repository' => [true, 'acme/widgets', false, ''],
    'outside, the same repository' => [true, 'acme/api', false, 'Wait'],
    'outside, a public repository' => [true, 'acme/widgets', true, 'Wait'],
    'its own pull request in another repository' => [false, 'acme/widgets', false, 'Wait'],
]);
