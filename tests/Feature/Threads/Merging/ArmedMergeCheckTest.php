<?php

use App\Actions\RecordPullRequestOutcome;
use App\Channels\Slack\UserLookup;
use App\Console\Commands\CheckArmedMergesCommand;
use App\Enums\TurnState;
use App\Events\ThreadEventBroadcast;
use App\Jobs\ProcessWebhookJob;
use App\Jobs\Threads\CheckArmedMergeJob;
use App\Models\ArmedMerge;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Providers\ChannelServiceProvider;
use App\Services\Push\ThreadPush;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/merging_helpers.php';

function armedCheckRun(ArmedMerge $armed): ArmedMerge
{
    app()->call([new CheckArmedMergeJob($armed->id), 'handle']);

    return $armed->refresh();
}

/** Puts a merge back to waiting, as it was armed five minutes ago. */
function armedCheckReset(ArmedMerge $armed, array $attributes = []): ArmedMerge
{
    $armed->forceFill(['state' => 'armed', 'reason' => null, 'detail' => null, 'resolved_at' => null, 'head_sha' => 'abc123def', 'waits_for_push_from' => null, 'waits_for_review' => false, 'armed_at' => now()->subMinutes(5), ...$attributes])->save();

    return $armed;
}

/**
 * GitHub answers each read with the next entry of `$reads` and repeats the last one; a merge answers `$merge`.
 */
function armedCheckGitHub(array &$reads, mixed &$merge): void
{
    Http::fake(function (Request $request) use (&$reads, &$merge) {
        if (str_ends_with($request->url(), '/graphql')) {
            $next = count($reads) > 1 ? array_shift($reads) : $reads[0];

            return is_array($next) ? Http::response($next) : $next;
        }

        return str_ends_with($request->url(), '/merge') ? (is_array($merge) ? Http::response($merge) : $merge) : null;
    });
}

beforeEach(function () {
    Http::preventStrayRequests();
    Event::fake([ThreadEventBroadcast::class]);
    Mail::fake();
    Queue::fake();
});

it('merges the pinned commit as the person who armed it once the required checks pass', function () {
    [, $thread, $row] = prMergeWorld(number: 598);
    $teammate = prMergePerson(['github_access_token' => 'gho_teammate']);
    $armed = prMergeArmed($thread, $row, $teammate, ['keeps_open' => true]);
    $reads = [prMergeAnswer([], [prMergeCheck()])];
    $merge = ['merged' => true];
    armedCheckGitHub($reads, $merge);

    $armed = armedCheckRun($armed);
    prMergeCloseThreads();

    expect($armed->state)->toBe('merged')
        ->and($armed->detail)->toBe(['sha' => 'abc123def', 'branchDeleted' => true])
        ->and($row->refresh()->only('merge_keeps_open', 'merged_by_user_id'))->toBe(['merge_keeps_open' => true, 'merged_by_user_id' => $teammate->id])
        ->and($thread->refresh()->isOpen())->toBeTrue();
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/pulls/598/merge') && $request['sha'] === 'abc123def' && $request['merge_method'] === 'squash' && $request->hasHeader('Authorization', 'Bearer gho_teammate'));
});

it('waits, holds, fails or ends a merge by what GitHub says, and never sends it then', function () {
    [$owner, $thread, $row] = prMergeWorld(number: 598);
    $armed = prMergeArmed($thread, $row, $owner);
    $green = [prMergeCheck()];
    $running = [prMergeCheck(), prMergeCheck('build', true, null)];
    $approval = ['mergeStateStatus' => 'BLOCKED', 'reviewDecision' => 'REVIEW_REQUIRED'];
    $admin = ['viewerCanMergeAsAdmin' => true];
    $read = fn (array $pullRequest = [], ?array $checks = null, string $permission = 'WRITE'): array => prMergeAnswer($pullRequest, $checks ?? $green, $permission);
    $needed = ['approvals' => [], 'required' => null];
    $mayNot = ['message' => "{$owner->name} may not merge in acme/api."];
    $moved = ['fromSha' => 'abc123def', 'toSha' => 'fff999000'];

    // name => [GitHub's answers in turn, state, reason, detail, the merge as it was armed]
    $cases = [
        'a required check runs' => [[$read(['mergeStateStatus' => 'UNSTABLE'], $running)], 'armed', null, null],
        'nothing is required and a check runs' => [[$read(['mergeStateStatus' => 'UNSTABLE'], [prMergeCheck(isRequired: false), prMergeCheck('build', false, null)])], 'armed', null, null],
        'an approval is missing while checks run' => [[$read($approval, $running)], 'armed', null, null],
        'no check yet in the first minutes' => [[$read([], [])], 'armed', null, null, ['armed_at' => now()->subSeconds(CheckArmedMergeJob::FIRST_CHECK_GRACE_SECONDS - 1)]],
        'armed exactly a day ago' => [[$read([], $running)], 'armed', null, null, ['armed_at' => now()->subHours(24)]],
        'armed more than a day ago' => [[$read()], 'cancelled', 'expired', null, ['armed_at' => now()->subHours(24)->subSecond()]],
        'new commits' => [[$read(['headRefOid' => 'fff999000'])], 'paused', 'commit', $moved],
        'the head moves between the check and the merge' => [[$read(), $read(['headRefOid' => 'fff999000'])], 'paused', 'commit', $moved],
        'a failing check' => [[$read(['mergeStateStatus' => 'UNSTABLE'], [prMergeCheck(conclusion: 'FAILURE')])], 'held', 'check_failed', ['checks' => ['tests']]],
        'changes requested' => [[$read(['mergeStateStatus' => 'BLOCKED', 'latestOpinionatedReviews' => ['nodes' => [['state' => 'CHANGES_REQUESTED', 'author' => ['login' => 'sam']]]]])], 'held', 'changes_requested', ['by' => ['sam']]],
        'conflicts' => [[$read(['mergeStateStatus' => 'DIRTY'])], 'held', 'conflicts', []],
        'behind' => [[$read(['mergeStateStatus' => 'BEHIND'])], 'held', 'behind', []],
        'a draft' => [[$read(['isDraft' => true])], 'held', 'draft', []],
        'an approval is missing' => [[$read([...$approval, ...$admin, 'baseRef' => ['branchProtectionRule' => ['requiredApprovingReviewCount' => 1]]])], 'held', 'approval_needed', ['approvals' => [], 'required' => 1]],
        'an approval is missing for an admin with a clean state' => [[$read(['reviewDecision' => 'REVIEW_REQUIRED', ...$admin])], 'held', 'approval_needed', $needed],
        'the approval goes away between the two reads' => [[$read(['reviewDecision' => 'APPROVED', ...$admin]), $read(['reviewDecision' => 'REVIEW_REQUIRED', ...$admin])], 'held', 'blocked', ['blockers' => ['Approval needed']]],
        'a block of another rule' => [[$read(['mergeStateStatus' => 'BLOCKED', 'reviewDecision' => 'APPROVED', ...$admin])], 'held', 'blocked', ['blockers' => ['Blocked by the repository rules']]],
        'checks start to run between the two reads' => [[$read(), $read(['mergeStateStatus' => 'UNSTABLE'], $running)], 'armed', null, null],
        'closed' => [[$read(['state' => 'CLOSED'])], 'cancelled', 'closed', null],
        'merged elsewhere' => [[$read(['state' => 'MERGED'])], 'cancelled', 'merged_elsewhere', null],
        'read access' => [[$read(permission: 'READ')], 'failed', 'refused', $mayNot],
        'triage access' => [[$read(permission: 'TRIAGE')], 'failed', 'refused', $mayNot],
        'GitHub does not answer' => [[Http::response('', 502)], 'armed', null, null],
        'GitHub forbids the person' => [[Http::response(['errors' => [['type' => 'FORBIDDEN', 'message' => 'Nope']]])], 'failed', 'refused', ['message' => 'Nope']],
        'the token is refused' => [[Http::response(['message' => 'Bad credentials'], 401)], 'failed', 'needs_token', ['message' => "{$owner->name} needs to connect GitHub again."]],
    ];
    $reads = [];
    $merge = ['merged' => true];
    armedCheckGitHub($reads, $merge);
    $actual = $expected = [];

    foreach ($cases as $name => $case) {
        $reads = $case[0];
        armedCheckReset($armed, $case[4] ?? []);
        $armed = armedCheckRun($armed);
        $actual[$name] = [$armed->state, $armed->reason, $armed->detail];
        $expected[$name] = [$case[1], $case[2], $case[3]];
    }

    expect($actual)->toEqual($expected);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
});

it('fails with what GitHub answers to the merge, and merges without a check after the first minutes', function () {
    [$owner, $thread, $row] = prMergeWorld(number: 598);
    $armed = prMergeArmed($thread, $row, $owner);
    $reads = [prMergeAnswer()];
    $merge = Http::response(['message' => 'Repository rule violations found'], 405);
    armedCheckGitHub($reads, $merge);

    $armed = armedCheckRun(armedCheckReset($armed, ['armed_at' => now()->subSeconds(CheckArmedMergeJob::FIRST_CHECK_GRACE_SECONDS)]));

    expect([$armed->state, $armed->reason, $armed->detail])->toBe(['failed', 'refused', ['message' => 'Repository rule violations found']]);
});

it('pauses on a comment or review that came after the merge was armed, and ignores older ones', function () {
    [$owner, $thread, $row] = prMergeWorld(number: 598);
    $armed = prMergeArmed($thread, $row, $owner);
    $at = now()->toIso8601String();
    $old = now()->subHour()->toIso8601String();
    $comment = fn (string $author, string $when): array => ['createdAt' => $when, 'url' => 'https://github.com/acme/api/pull/598#c1', 'bodyText' => 'Does this keep the bot refusal?', 'author' => ['login' => $author]];
    $review = ['submittedAt' => $at, 'state' => 'APPROVED', 'url' => null, 'bodyText' => '', 'author' => ['login' => 'ana']];
    $cases = [
        'a comment' => [[$comment('sam', $at)], [], 'comment', 'sam'],
        'a comment of Yak without a review loop' => [[$comment('yak-bot', $at)], [], 'comment', 'yak-bot'],
        'an approving review' => [[], [$review], 'review', 'ana'],
    ];
    $reads = [];
    $merge = ['merged' => true];
    armedCheckGitHub($reads, $merge);
    $mails = [];
    Mail::shouldReceive('raw')->andReturnUsing(function (string $text) use (&$mails): void {
        $mails[] = $text;
    });
    $actual = $expected = [];

    foreach ($cases as $name => [$comments, $reviews, $reason, $author]) {
        $reads = [prMergeAnswer(['comments' => ['nodes' => $comments], 'reviews' => ['nodes' => $reviews]], [prMergeCheck()])];
        $armed = armedCheckRun(armedCheckReset($armed));
        $actual[$name] = [$armed->state, $armed->reason, $armed->detail['author']];
        $expected[$name] = ['paused', $reason, $author];
    }

    $link = route('threads.show', $thread);

    expect($actual)->toBe($expected)
        ->and($mails)->toBe([
            "Merge of #598 paused: sam commented after you asked. {$link}",
            "Merge of #598 paused: yak-bot commented after you asked. {$link}",
            "Merge of #598 paused: ana reviewed it after you asked. {$link}",
        ]);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');

    $pending = ['submittedAt' => null, 'state' => 'PENDING', 'url' => null, 'bodyText' => '', 'author' => ['login' => 'ana']];
    $reads = [prMergeAnswer(['comments' => ['nodes' => [$comment('sam', $old)]], 'reviews' => ['nodes' => [$pending]]], [prMergeCheck()])];

    expect(armedCheckRun(armedCheckReset($armed))->state)->toBe('merged');
});

it('waits for the next push and pins to it, or to the same head when the turn ends without one', function () {
    [$owner, $thread, $row] = prMergeWorld(number: 598);
    $armed = prMergeArmed($thread, $row, $owner, ['head_sha' => null, 'waits_for_push_from' => 'abc123def']);
    $spoken = ['comments' => ['nodes' => [['createdAt' => now()->toIso8601String(), 'url' => null, 'bodyText' => 'Fixed it', 'author' => ['login' => 'sam']]]]];
    $reads = [prMergeAnswer()];
    $merge = ['merged' => true];
    armedCheckGitHub($reads, $merge);

    TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Completed, 'finished_at' => now()->addMinute()]);
    $this->travel(1)->minutes();
    $this->travel(CheckArmedMergeJob::PUSH_GRACE_SECONDS)->seconds();

    expect(armedCheckRun($armed)->head_sha)->toBeNull();

    $this->travel(1)->seconds();

    expect(armedCheckRun($armed)->only('state', 'head_sha', 'waits_for_push_from'))->toBe(['state' => 'armed', 'head_sha' => 'abc123def', 'waits_for_push_from' => null]);

    $armed = armedCheckReset($armed, ['head_sha' => null, 'waits_for_push_from' => 'abc123def', 'armed_at' => now()]);
    $reads = [prMergeAnswer(['headRefOid' => 'fff999000', ...$spoken], [prMergeCheck(conclusion: null)])];
    $this->travel(1)->minutes();

    expect(armedCheckRun($armed)->only('state', 'head_sha', 'waits_for_push_from'))->toBe(['state' => 'armed', 'head_sha' => 'fff999000', 'waits_for_push_from' => null])
        ->and(armedCheckRun($armed)->state)->toBe('armed');
});

it('tells the person who armed it about a stop, naming nothing of a sensitive connection by mail', function () {
    [$owner, $thread, $row] = prMergeWorld(number: 598);
    $owner->forceFill(['direct_messages_enabled' => true])->save();
    $armed = prMergeArmed($thread, $row, $owner);
    config(['yak.channels.slack.bot_token' => 'xoxb-test']);
    $this->mock(UserLookup::class)->shouldReceive('slackUserIdFor')->andReturn('U123');
    $mails = [];
    Mail::shouldReceive('raw')->andReturnUsing(function (string $text) use (&$mails): void {
        $mails[] = $text;
    });
    $reads = [prMergeAnswer([], [prMergeCheck(conclusion: 'FAILURE')])];
    $merge = ['merged' => true];
    armedCheckGitHub($reads, $merge);
    Http::fake(['slack.com/api/chat.postMessage' => Http::response(['ok' => true])]);

    foreach (['team', 'private'] as $visibility) {
        $thread->forceFill(['visibility' => $visibility])->save();
        armedCheckRun(armedCheckReset($armed));
    }

    $slack = Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'chat.postMessage'));
    $link = route('threads.show', $thread);

    expect($slack->map(fn (array $pair): array => [$pair[0]['channel'], $pair[0]['text']])->all())->each->toBe(['U123', "Holding the merge of #598: tests failed. Address it first? {$link}"])
        ->and($slack)->toHaveCount(2)
        ->and($mails)->toBe([]);

    $owner->forceFill(['direct_messages_enabled' => false])->save();
    armedCheckRun(armedCheckReset($armed));
    readsSensitiveConnection($thread);
    armedCheckRun(armedCheckReset($armed));

    expect($mails)->toHaveCount(2)
        ->and($mails[0])->toContain('tests failed')
        ->and($mails[1])->toBe("A merge you asked Yak for needs you. {$link}");
});

it('sends nothing to a person who can no longer see the thread', function () {
    [, $thread, $row] = prMergeWorld(number: 598);
    $gone = prMergePerson(['direct_messages_enabled' => true]);
    $armed = prMergeArmed($thread, $row, $gone);
    $thread->forceFill(['visibility' => 'private'])->save();
    config(['yak.channels.slack.bot_token' => 'xoxb-test']);
    $this->mock(UserLookup::class)->shouldNotReceive('slackUserIdFor');
    $this->mock(ThreadPush::class)->shouldNotReceive('send');
    Mail::shouldReceive('raw')->never();
    $reads = [prMergeAnswer([], [prMergeCheck(conclusion: 'FAILURE')])];
    $merge = ['merged' => true];
    armedCheckGitHub($reads, $merge);

    expect(armedCheckRun($armed)->state)->toBe('held');
});

it('keeps the thread open when somebody merges on GitHub before the armed merge that chose so', function (bool $isCheckedFirst, ?bool $keepsOpen, bool $isOpen) {
    [$owner, $thread, $row] = prMergeWorld(number: 598);
    $armed = prMergeArmed($thread, $row, $owner, ['keeps_open' => $keepsOpen]);
    Http::fake(['api.github.com/graphql' => Http::response(prMergeAnswer(['state' => 'MERGED']))]);

    if ($isCheckedFirst) {
        expect(armedCheckRun($armed)->reason)->toBe('merged_elsewhere')
            ->and($row->refresh()->merged_by_user_id)->toBe($owner->id);
    }

    app(RecordPullRequestOutcome::class)->record($row->pull_request_url, merged: true);
    prMergeCloseThreads();

    expect($thread->refresh()->isOpen())->toBe($isOpen);
})->with([
    'the webhook comes first' => [false, true, true],
    'the check comes first' => [true, true, true],
    'no choice' => [false, null, false],
]);

it('leaves the row to a person who merges in Yak while GitHub answers the check', function () {
    [$owner, $thread, $row] = prMergeWorld(number: 598);
    $armed = prMergeArmed($thread, $row, $owner, ['keeps_open' => true]);
    $other = prMergePerson();
    Http::fake(['api.github.com/graphql' => function () use ($row, $other) {
        $row->newQuery()->whereKey($row->id)->update(['merged_by_user_id' => $other->id]);

        return Http::response(prMergeAnswer(['state' => 'MERGED']));
    }]);

    expect(armedCheckRun($armed)->reason)->toBe('merged_elsewhere')
        ->and($row->refresh()->only('merged_by_user_id', 'merge_keeps_open'))->toBe(['merged_by_user_id' => $other->id, 'merge_keeps_open' => null]);
});

it('ends a stopped merge when its pull request ends, so its choice does not reach the next one', function (string $state) {
    [$owner, $thread, $row] = prMergeWorld(['last_pushed_sha' => 'abc123def'], number: 598);
    $armed = prMergeArmed($thread, $row, $owner, ['keeps_open' => false, 'state' => $state]);

    app(ThreadPullRequestSync::class)->recordOutcome($row, merged: true);

    expect($armed->refresh()->only('state', 'reason'))->toBe(['state' => 'cancelled', 'reason' => 'merged_elsewhere'])
        ->and($row->refresh()->merge_keeps_open)->toBeFalse();

    // The next work goes to a pull request of its own on the same row.
    $row->recordPush($thread, 'fff999000');
    $thread->forceFill(['remaining_work' => 'the docs'])->save();
    $row->forceFill(['pull_request_url' => 'https://github.com/acme/api/pull/599', 'pull_request_number' => 599, 'pull_request_state' => 'open'])->save();
    app(RecordPullRequestOutcome::class)->record('https://github.com/acme/api/pull/599', merged: true);
    prMergeCloseThreads();

    expect($thread->refresh()->isOpen())->toBeTrue();
})->with(['paused', 'held']);

it('looks at a waiting merge at once when its pull request ends, and leaves the end of it to that check', function () {
    [$owner, $thread, $row] = prMergeWorld(number: 598);
    $armed = prMergeArmed($thread, $row, $owner);

    app(ThreadPullRequestSync::class)->recordOutcome($row, merged: true);

    expect($armed->refresh()->state)->toBe('armed');
    Queue::assertPushed(CheckArmedMergeJob::class, fn (CheckArmedMergeJob $job): bool => $job->armedMergeId === $armed->id);
});

it('queues a check when GitHub reports a comment on the pull request of a waiting merge', function () {
    [$owner, $thread, $row] = prMergeWorld(number: 598);
    $armed = prMergeArmed($thread, $row, $owner);
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'app_bot_login' => 'yak-bot[bot]', 'installation_id' => 0]);
    (new ChannelServiceProvider(app()))->boot();
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    Queue::fake([CheckArmedMergeJob::class, ProcessWebhookJob::class]);
    $payload = ['action' => 'created', 'issue' => ['number' => 598, 'pull_request' => ['url' => 'x']], 'comment' => ['id' => 1, 'body' => 'hm', 'user' => ['login' => 'sam']], 'repository' => ['full_name' => 'acme/api']];

    $this->postJson('/webhooks/github', $payload, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'), 'X-GitHub-Event' => 'issue_comment'])->assertOk();

    Queue::assertPushed(CheckArmedMergeJob::class, fn (CheckArmedMergeJob $job): bool => $job->armedMergeId === $armed->id);
});

it('checks again every waiting merge that was not checked in the last two minutes', function () {
    [$owner, $thread, $row] = prMergeWorld(number: 598);
    $limit = CheckArmedMergesCommand::RECHECK_AFTER_SECONDS;
    $stale = prMergeArmed($thread, $row, $owner, ['checked_at' => now()->subSeconds($limit + 1)]);
    $never = prMergeArmed($thread, $row, $owner);
    prMergeArmed($thread, $row, $owner, ['checked_at' => now()->subSeconds($limit)]);
    prMergeArmed($thread, $row, $owner, ['state' => 'paused']);

    $this->artisan('yak:armed-merges:check')->assertSuccessful();

    expect(Queue::pushed(CheckArmedMergeJob::class)->map->armedMergeId->sort()->values()->all())->toBe([$stale->id, $never->id]);
});
