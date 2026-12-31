<?php

use App\Channels\ChannelRegistry;
use App\Enums\NotificationType;
use App\Enums\RepositoryPermission;
use App\Jobs\SendNotificationJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('yak.channels.slack', ['driver' => 'slack', 'bot_token' => 'xoxb-test', 'signing_secret' => 'secret']);
    Http::fake([
        'slack.com/api/users.lookupByEmail*' => Http::response(['ok' => true, 'user' => ['id' => 'U_DM']]),
        'slack.com/api/chat.postMessage' => Http::response(['ok' => true]),
    ]);
});

/**
 * Sends the result notice of a new task in the thread.
 *
 * @param  array<string, mixed>  $task
 * @return list<array<string, mixed>> the Slack messages that this posted
 */
function privateThreadNoticePosts(Thread $thread, array $task): array
{
    $before = Http::recorded()->count();
    $task = YakTask::factory()->success()->create(['thread_id' => $thread->id, 'pr_url' => 'https://github.com/acme/web/pull/9', ...$task]);

    (new SendNotificationJob($task, NotificationType::Result, 'PR created: https://github.com/acme/web/pull/9', personalize: false))
        ->handle(app(ChannelRegistry::class));

    return Http::recorded()->slice($before)
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => str_contains($request->url(), 'chat.postMessage'))
        ->map(fn (Request $request): array => $request->data())
        ->values()
        ->all();
}

test('a task of a private thread posts to no channel, where the same task of a team thread does', function () {
    $task = ['source' => 'slack', 'slack_channel' => 'C1', 'slack_thread_ts' => '1.1', 'slack_user_id' => 'U_REQUESTER'];

    expect(privateThreadNoticePosts(Thread::factory()->private()->create(), $task))->toBe([])
        ->and(array_column(privateThreadNoticePosts(Thread::factory()->create(), $task), 'channel'))->toBe(['C1']);
});

test('a direct message about a private thread reaches only people who can see it, with the same text as for a team thread', function () {
    askGitHubWhoOpensRepositories();
    [$owner, $shared, $stranger, $outsider] = User::factory()->count(4)->create()->all();
    letOpen(Repository::factory()->create(['slug' => 'acme/widgets']), RepositoryPermission::Write, $owner, $shared, $stranger);
    $private = Thread::factory()->private($owner)->create();
    ThreadShare::factory()->create(['thread_id' => $private->id, 'user_id' => $shared->id]);
    ThreadShare::factory()->create(['thread_id' => $private->id, 'user_id' => $outsider->id]);
    $posts = fn (User $starter, Thread $thread): array => privateThreadNoticePosts($thread, ['source' => 'dashboard', 'description' => 'Rotate the Stripe key', 'started_by_user_id' => $starter->id, 'responsible_user_id' => $starter->id]);

    foreach ([$owner, $shared] as $person) {
        $sent = $posts($person, $private);

        expect($sent)->toHaveCount(1)
            ->and($sent[0]['text'])->toBe('PR ready: Rotate the Stripe key')
            ->and(json_encode($sent[0]))->not->toContain('Private thread');
    }

    // Not shared with, and shared with but unable to open the repository.
    expect($posts($stranger, $private))->toBe([])
        ->and($posts($outsider, $private))->toBe([])
        ->and(array_column($posts($stranger, Thread::factory()->create()), 'text'))->toBe(['PR ready: Rotate the Stripe key']);
});
