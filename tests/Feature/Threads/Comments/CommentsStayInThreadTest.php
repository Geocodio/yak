<?php

use App\Channels\ChannelRegistry;
use App\Enums\NotificationType;
use App\Enums\ThreadSandboxState;
use App\Jobs\SendNotificationJob;
use App\Models\LinearOauthConnection;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Services\PullRequestDescription\PullRequestBodyBuilder;
use App\Services\Push\PushRecipients;
use App\Services\Threads\ThreadComments;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadRequesters;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

it('keeps a delivered comment out of the pull request, the channel replies, the thread list and the requesters', function (): void {
    config()->set('yak.channels.slack', ['driver' => 'slack', 'bot_token' => 'xoxb-test', 'signing_secret' => 'secret']);
    config()->set('yak.channels.linear.webhook_secret', 'test-secret');
    Http::fake([
        'slack.com/*' => Http::response(['ok' => true, 'ts' => '2.2']),
        'api.linear.app/*' => Http::response(['data' => ['success' => true]]),
    ]);
    [$thread, $task] = threadWithTask();
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'turn')->byDefault();
    [$priya, $jonas] = [User::factory()->create(['name' => 'Priya Nair']), User::factory()->create(['name' => 'Jonas Lund'])];
    $thread->forceFill(['title' => 'Rename the helper', 'sandbox_state' => ThreadSandboxState::Running])->save();
    $task->forceFill(['source' => 'dashboard', 'description' => 'Rename the helper', 'result_summary' => 'Renamed the helper.', 'started_by_user_id' => $priya->id, 'responsible_user_id' => $priya->id])->save();
    app(ThreadParticipants::class)->record($thread, $priya);
    app(ThreadComments::class)->add($thread, $jonas, 'Secret plan: rename the Won column');
    $run = app(ThreadTurns::class)->start($task, 'Rename the helper', $priya, null);
    $thread->refresh();
    $task->refresh();

    expect($run->prompt)->toContain('Secret plan');

    $body = app(PullRequestBodyBuilder::class)->build($task);
    expect($body)->not->toContain('Secret plan')->not->toContain('[Yak:')->not->toContain('Requested by')->not->toContain('Jonas')
        ->and(json_encode(ThreadList::rowFor($priya, $thread)))->not->toContain('Secret plan')
        ->and(ThreadList::for($priya, search: 'Secret plan')['threads'])->toBe([])
        ->and(app(ThreadRequesters::class)->everyoneWhoAskedIn($thread)->pluck('name')->all())->toBe(['Priya Nair'])
        ->and(app(ThreadRequesters::class)->since($thread)->pluck('name')->all())->toBe(['Priya Nair'])
        ->and(collect(app(PushRecipients::class)->forTurn($run))->pluck('id')->all())->toBe([$priya->id]);

    LinearOauthConnection::factory()->create();
    ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => '11111111-1111-4111-8111-111111111111', 'agent_session_id' => 'session-1', 'origin' => 'started_thread']);
    $channels = [
        'chat.postMessage' => ['source' => 'slack', 'slack_channel' => 'C1', 'slack_thread_ts' => '1.1', 'pr_url' => 'https://github.com/acme/widgets/pull/9'],
        'api.linear.app' => ['source' => 'linear', 'external_id' => '11111111-1111-4111-8111-111111111111', 'linear_agent_session_id' => 'session-1'],
    ];

    foreach ($channels as $url => $attributes) {
        $task->forceFill($attributes)->save();
        (new SendNotificationJob($task, NotificationType::Result, 'PR created: https://github.com/acme/widgets/pull/9', personalize: false))
            ->handle(app(ChannelRegistry::class));

        $posts = Http::recorded()->map(fn (array $pair) => $pair[0])->filter(fn ($request): bool => str_contains($request->url(), $url));
        expect($posts)->not->toBeEmpty();

        foreach ($posts as $post) {
            expect(json_encode($post->data()))->not->toContain('Secret plan')->not->toContain('[Yak:');
        }
    }
});
