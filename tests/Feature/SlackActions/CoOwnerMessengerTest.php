<?php

use App\Channels\Slack\CoOwnerMessenger;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\NotificationType;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Jobs\SendNotificationJob;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadEventPublisher;
use App\Support\ChannelCard;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

const SLACK_ACTIONS_THREAD = ['slack_channel' => 'C1', 'slack_thread_ts' => '55.66'];

const SLACK_ACTIONS_NO_THREAD = ['slack_channel' => null, 'slack_thread_ts' => null];

beforeEach(function (): void {
    config()->set('yak.channels.slack.bot_token', 'xoxb-test');
});

/** Slack accepts every message, except a direct message to UBAD. */
function slackActionsFakePosts(): void
{
    $counter = 0;
    Http::fake([
        'slack.com/api/*' => function (Request $request) use (&$counter) {
            $counter++;

            return Http::response($request['channel'] === 'UBAD'
                ? ['ok' => false, 'error' => 'channel_not_found']
                : ['ok' => true, 'channel' => 'D' . $request['channel'], 'ts' => "100.{$counter}"]);
        },
        'hooks.slack.com/*' => Http::response('ok'),
    ]);
}

it('posts the thread reply and one direct message to each person asked, when the job runs', function (): void {
    slackActionsFakePosts();
    $ada = User::factory()->create(['slack_user_id' => 'UADA']);
    $sam = User::factory()->create(['slack_user_id' => 'USAM']);
    $request = heldRequest(['asked_user_ids' => [$sam->id, $ada->id]], SLACK_ACTIONS_THREAD);

    SendCoOwnerMessagesJob::dispatchSync($request, 'held');
    // A repeated run posts nothing again.
    SendCoOwnerMessagesJob::dispatchSync($request->refresh(), 'held');

    Http::assertSent(fn (Request $sent): bool => str_ends_with($sent->url(), 'chat.postMessage') && $sent['channel'] === 'C1' && $sent['thread_ts'] === '55.66');
    Http::assertSentCount(3);
    expect($request->refresh()->thread_message_ts)->toBe('100.1')
        ->and($request->direct_messages)->toBe([
            ['userId' => $sam->id, 'channel' => 'DUSAM', 'ts' => '100.2'],
            ['userId' => $ada->id, 'channel' => 'DUADA', 'ts' => '100.3'],
        ]);
});

it('logs a failed direct message, sends the others and posts nothing without a Slack thread', function (): void {
    slackActionsFakePosts();
    Log::shouldReceive('channel->warning')->once();
    $this->mock(ThreadEventPublisher::class)->shouldReceive('appendThreadState')->zeroOrMoreTimes();
    $bad = User::factory()->create(['slack_user_id' => 'UBAD']);
    $good = User::factory()->create(['slack_user_id' => 'UGOOD']);
    $request = heldRequest(['asked_user_ids' => [$bad->id, $good->id]], SLACK_ACTIONS_NO_THREAD);

    app(CoOwnerMessenger::class)->held($request);

    Http::assertSentCount(2);
    expect($request->refresh()->thread_message_ts)->toBeNull()
        ->and(array_column($request->direct_messages, 'userId'))->toBe([$good->id]);
});

it('updates each direct message in place and notes the outcome in the thread', function (): void {
    slackActionsFakePosts();
    $sam = User::factory()->create(['name' => 'Sam Lee']);
    $request = heldRequest([
        'status' => CoOwnerRequestStatus::Rejected,
        'decided_by_user_id' => $sam->id,
        'decided_at' => now(),
        'direct_messages' => [['userId' => $sam->id, 'channel' => 'D123', 'ts' => '9.9']],
    ], SLACK_ACTIONS_THREAD);

    app(CoOwnerMessenger::class)->resolved($request);

    Http::assertSent(fn (Request $sent): bool => str_ends_with($sent->url(), 'chat.update')
        && $sent['channel'] === 'D123' && $sent['ts'] === '9.9'
        && str_starts_with($sent['blocks'][0]['text']['text'], 'Rejected by Sam Lee'));
    Http::assertSent(fn (Request $sent): bool => str_ends_with($sent->url(), 'chat.postMessage') && $sent['thread_ts'] === '55.66'
        && str_contains($sent['blocks'][0]['text']['text'], 'rejected this change'));
});

it('reminds the person asked and the thread, or only the thread when nobody was asked', function (bool $isSomebodyAsked, int $requests, string $note): void {
    slackActionsFakePosts();
    $asked = $isSomebodyAsked ? [User::factory()->create(['slack_user_id' => 'USAM'])->id] : [];

    app(CoOwnerMessenger::class)->remind(heldRequest(['asked_user_ids' => $asked], SLACK_ACTIONS_THREAD));

    Http::assertSentCount($requests);
    Http::assertSent(fn (Request $sent): bool => $sent['channel'] === 'C1' && str_contains($sent['blocks'][0]['text']['text'], $note));
    if ($isSomebodyAsked) {
        Http::assertSent(fn (Request $sent): bool => $sent['channel'] === 'USAM' && str_contains((string) json_encode($sent['blocks']), 'has been held for 2 days'));
    }
})->with([
    'somebody asked' => [true, 2, 'Still waiting for a co-owner. I asked'],
    'nobody asked' => [false, 1, 'Nobody could be asked yet'],
]);

it('sends the thread text as a Progress notification for work that did not come from Slack', function (): void {
    Queue::fake();

    app(CoOwnerMessenger::class)->held(heldRequest(['asked_user_ids' => []], ['source' => 'linear']));

    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Progress
        && $job->personalize === false
        && str_contains($job->message, 'It needs a co-owner before I open a PR.'));
    Http::assertNothingSent();
});

it('tells a GitHub issue about a held change and its end, without names or risks', function (): void {
    Queue::fake();
    slackActionsFakePosts();
    $sam = User::factory()->create(['name' => 'Sam Lee', 'slack_user_id' => 'USAM']);
    $request = heldRequest(['asked_user_ids' => [$sam->id]], [
        'source' => 'github', 'external_id' => 'acme/web#12', 'external_url' => 'https://github.com/acme/web/issues/12',
        'channel_card' => ChannelCard::gitHubIssue(12, 'CSV export stops', 'https://github.com/acme/web/issues/12'),
    ]);

    app(CoOwnerMessenger::class)->held($request);
    $request->update(['status' => CoOwnerRequestStatus::Rejected, 'decided_by_user_id' => $sam->id, 'decided_at' => now()]);
    app(CoOwnerMessenger::class)->resolved($request->refresh());

    expect(Queue::pushed(SendNotificationJob::class)->map(fn (SendNotificationJob $job): array => [$job->type, $job->message])->all())->toBe([
        [NotificationType::Reminder, 'Your change is built and CI passed. It needs a co-owner before I open a PR.'],
        [NotificationType::Cancelled, 'A co-owner rejected this change, so no PR was opened. The branch was deleted.'],
    ]);
});

it('answers a click through response_url as a message only the clicker sees', function (): void {
    slackActionsFakePosts();

    app(CoOwnerMessenger::class)->ephemeral('https://hooks.slack.com/actions/T/1/x', 'Already decided.');

    Http::assertSent(fn (Request $sent): bool => $sent->url() === 'https://hooks.slack.com/actions/T/1/x'
        && $sent['response_type'] === 'ephemeral' && $sent['replace_original'] === false && $sent['text'] === 'Already decided.');
});

it('rewrites the early warning in place, from the stored message or the clicked one', function (): void {
    slackActionsFakePosts();
    $task = YakTask::factory()->create(['early_warning' => [
        'state' => 'declined', 'areas' => [['name' => 'Billing', 'risk' => 'critical']],
        'slackChannel' => 'C9', 'slackTs' => '9.9', 'taggedAt' => null,
    ]]);

    app(CoOwnerMessenger::class)->updateEarlyWarning($task);
    app(CoOwnerMessenger::class)->updateEarlyWarning($task, 'C1', '1.1');

    Http::assertSent(fn (Request $sent): bool => str_ends_with($sent->url(), 'chat.update') && $sent['channel'] === 'C9' && $sent['ts'] === '9.9'
        && str_contains($sent['blocks'][0]['text']['text'], 'if the change is held.') && count($sent['blocks']) === 2);
    Http::assertSent(fn (Request $sent): bool => $sent['channel'] === 'C1' && $sent['ts'] === '1.1');
});
