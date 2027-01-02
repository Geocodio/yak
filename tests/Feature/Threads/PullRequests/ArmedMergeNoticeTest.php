<?php

use App\Channels\Slack\UserLookup;
use App\Models\ArmedMerge;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Threads\PullRequests\ArmedMergeNotice;
use App\Services\Threads\ThreadNotificationGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/** An armed merge of #7 in its own thread, in memory only. */
function mergeNoticeArmed(string $state = 'held', ?string $reason = 'draft', array $detail = [], array $attributes = []): ArmedMerge
{
    $person = (new User)->forceFill(['id' => 1, 'name' => 'Mathias', 'email' => 'mathias@example.com', 'direct_messages_enabled' => true]);
    $thread = (new Thread)->forceFill(['id' => 1, 'public_id' => 'abc', 'title' => 'Export']);
    $row = (new ThreadRepository)->forceFill(['thread_id' => 1, 'repo' => 'acme/api', 'pull_request_number' => 7]);

    return (new ArmedMerge)->forceFill(['id' => 5, 'thread_id' => 1, 'user_id' => 1, 'state' => $state, 'reason' => $reason, 'detail' => $detail, 'tells_only' => false, ...$attributes])
        ->setRelation('user', $person)->setRelation('thread', $thread)->setRelation('threadRepository', $row);
}

function sendMergeNotice(ArmedMerge $armed, ?ThreadPush $push = null, ?string $slackId = 'U1', bool $maySee = true, bool $hides = false): void
{
    $guard = Mockery::mock(ThreadNotificationGuard::class);
    $guard->shouldReceive('mayNotify')->andReturn($maySee);
    $guard->shouldReceive('hidesContent')->andReturn($hides);
    $slack = Mockery::mock(UserLookup::class);
    $slack->shouldReceive('slackUserIdFor')->andReturn($slackId);

    (new ArmedMergeNotice($push ?? Mockery::spy(ThreadPush::class), $guard, $slack))->send($armed);
}

beforeEach(function () {
    config(['yak.channels.slack.bot_token' => 'xoxb-test']);
    $this->slackAnswer = fn () => Http::response(['ok' => true]);
    Http::fake(['slack.com/*' => fn () => ($this->slackAnswer)()]);
    Mail::fake();
});

/** What Mail::raw was given: the text, the address and the subject. */
function expectMergeMail(string $text, string $subject): void
{
    Mail::shouldReceive('raw')->once()->withArgs(function (string $body, Closure $build) use ($text, $subject): bool {
        $message = Mockery::mock(Message::class);
        $message->shouldReceive('to')->once()->with('mathias@example.com')->andReturnSelf();
        $message->shouldReceive('subject')->once()->with($subject)->andReturnSelf();
        $build($message);

        return $body === $text . ' ' . route('threads.show', mergeNoticeArmed()->thread);
    });
}

it('sends nothing without a person, a thread, or their right to see it', function (Closure $arrange, bool $maySee) {
    $armed = mergeNoticeArmed();
    $arrange($armed);
    $push = Mockery::mock(ThreadPush::class);
    $push->shouldNotReceive('send');

    sendMergeNotice($armed, $push, maySee: $maySee);

    Http::assertNothingSent();
})->with([
    'no person' => [fn (ArmedMerge $armed) => $armed->setRelation('user', null), true],
    'no thread' => [fn (ArmedMerge $armed) => $armed->setRelation('thread', null), true],
    'may not see it' => [fn (ArmedMerge $armed) => $armed, false],
]);

it('tells of a merge by push alone', function () {
    $push = Mockery::mock(ThreadPush::class);
    $push->shouldReceive('send')->once()->withArgs(fn (PushEvent $event, $thread, array $people, string $text, string $tag): bool => $event === PushEvent::Merged && $text === 'Merged #7 as Mathias.' && $tag === 'armed-merge-5' && $people[0]->id === 1);

    sendMergeNotice(mergeNoticeArmed('merged', 'merged'), $push);

    Http::assertNothingSent();
});

it('tells of a stop by push and Slack direct message, also when the push fails', function (bool $doesPushFail) {
    Exceptions::fake();
    $push = Mockery::mock(ThreadPush::class);
    $expectation = $push->shouldReceive('send')->once()->withArgs(fn (PushEvent $event): bool => $event === PushEvent::NeedsYou);
    $doesPushFail ? $expectation->andThrow(new RuntimeException('push down')) : $expectation->andReturn(1);

    sendMergeNotice($armed = mergeNoticeArmed(), $push, hides: true);

    Http::assertSent(fn ($request): bool => $request->url() === 'https://slack.com/api/chat.postMessage'
        && $request['channel'] === 'U1' && $request['text'] === 'Holding the merge of #7: it is a draft. ' . route('threads.show', $armed->thread));
    Http::assertSentCount(1);
    Mail::assertNothingOutgoing();
    Exceptions::assertReportedCount($doesPushFail ? 1 : 0);
})->with([false, true]);

it('emails when there is no Slack direct message to send', function (bool $isEnabled, string $token, ?string $slackId) {
    config(['yak.channels.slack.bot_token' => $token]);
    $armed = mergeNoticeArmed();
    $armed->user->direct_messages_enabled = $isEnabled;
    expectMergeMail('Holding the merge of #7: it is a draft.', 'Yak did not merge yet');

    sendMergeNotice($armed, slackId: $slackId);

    Http::assertNothingSent();
})->with([
    'messages off' => [false, 'xoxb-test', 'U1'],
    'no bot token' => [true, '', 'U1'],
    'not found in Slack' => [true, 'xoxb-test', null],
]);

it('logs a Slack message that does not arrive, and emails instead', function (Closure $answer, ?string $error) {
    $this->slackAnswer = $answer;
    Log::shouldReceive('channel')->with('yak')->once()->andReturnSelf();
    Log::shouldReceive('warning')->once()->with('Armed merge notice Slack message was not delivered', ['armed_merge_id' => 5, 'error' => $error]);
    expectMergeMail('A merge you asked Yak for needs you.', 'Yak did not merge yet');

    sendMergeNotice(mergeNoticeArmed(), hides: true);
})->with([
    'refused' => [fn () => Http::response(['ok' => false, 'error' => 'channel_not_found']), 'channel_not_found'],
    'no usable answer' => [fn () => Http::response('', 503), null],
    'not reached' => [fn () => throw new ConnectionException('Slack is down'), 'Slack is down'],
]);

it('names nothing from a thread that hides its content, and has its own subject when ready', function (string $state, ?string $reason, bool $hides, string $text, string $subject) {
    expectMergeMail($text, $subject);

    sendMergeNotice(mergeNoticeArmed($state, $reason), slackId: null, hides: $hides);
})->with([
    'hidden' => ['held', 'draft', true, 'A merge you asked Yak for needs you.', 'Yak did not merge yet'],
    'hidden and ready' => ['cancelled', 'ready', true, 'A pull request you asked Yak to merge is ready.', 'Ready to merge'],
    'ready' => ['cancelled', 'ready', false, '#7 is ready to merge: Yak pushed fixes after you asked, so it did not merge. Look at them, then merge.', 'Ready to merge'],
]);

it('only logs a delivery that fails', function () {
    Mail::shouldReceive('raw')->andThrow(new RuntimeException('mail down'));
    Log::shouldReceive('channel')->with('yak')->once()->andReturnSelf();
    Log::shouldReceive('warning')->once()->with('Armed merge notice failed', ['armed_merge_id' => 5, 'error' => 'mail down']);

    sendMergeNotice(mergeNoticeArmed(), slackId: null);
});

it('words each state of a merge in one line', function (string $state, ?string $reason, array $detail, string $text, bool $tellsOnly = false) {
    expect(ArmedMergeNotice::text(mergeNoticeArmed($state, $reason, $detail, ['tells_only' => $tellsOnly])))->toBe($text);
})->with([
    ['paused', 'commit', [], 'Merge of #7 paused: new commits came in after you asked.'],
    ['paused', 'review', ['author' => 'sam'], 'Merge of #7 paused: sam reviewed it after you asked.'],
    ['paused', 'comment', ['author' => 'sam'], 'Merge of #7 paused: sam commented after you asked.'],
    ['paused', 'comment', [], 'Merge of #7 paused: someone commented after you asked.'],
    ['held', 'check_failed', ['checks' => ['tests', 'lint']], 'Holding the merge of #7: tests, lint failed. Address it first?'],
    ['held', 'changes_requested', [], 'Holding the merge of #7: changes were requested. Address them first?'],
    ['held', 'conflicts', [], 'Holding the merge of #7: the branch conflicts with its base.'],
    ['held', 'behind', [], 'Holding the merge of #7: the branch is behind its base.'],
    ['held', 'approval_needed', [], 'Holding the merge of #7: CI passed, but it needs an approval first.'],
    ['held', 'blocked', ['blockers' => ['Rules']], 'Holding the merge of #7: GitHub will not merge it yet (Rules).'],
    ['held', 'new_reason', [], 'Holding the merge of #7.'],
    ['failed', 'refused', ['message' => 'No.'], 'Could not merge #7: No.'],
    ['failed', 'refused', [], 'Could not merge #7: GitHub refused the merge.'],
    ['cancelled', 'ready', [], '#7 is ready to merge.', true],
    ['cancelled', 'expired', [], 'Stopped waiting to merge #7: nothing passed within a day.'],
    ['cancelled', 'by_person', [], 'The merge of #7 was cancelled.'],
    ['armed', null, [], 'Yak tells you when #7 is ready to merge.', true],
    ['armed', null, [], '#7 merges when its CI passes.'],
]);

it('names the repository of a pull request outside the thread', function () {
    $armed = mergeNoticeArmed(attributes: ['repo' => 'acme/web', 'pull_request_number' => 9])->setRelation('threadRepository', null);

    expect(ArmedMergeNotice::text($armed))->toBe('Holding the merge of acme/web#9: it is a draft.');
});
