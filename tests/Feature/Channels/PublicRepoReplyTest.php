<?php

use App\Ai\Agents\PersonalityAgent;
use App\Channels\ChannelRegistry;
use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\Enums\ThreadKind;
use App\Jobs\SendNotificationJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use App\Services\RepoClarificationResolver;
use App\Services\Threads\PublicRepos\PublicRepoSentence;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Ai\Ai;

const PUBLIC_SENTENCE = 'acme/open is a public repo, so Yak works with limited access: private repos and connections are off, and the pull request is public.';

function enableSlackForReplies(): string
{
    $secret = 'test-slack-signing-secret';
    config()->set('yak.channels.slack', ['driver' => 'slack', 'bot_token' => 'xoxb-test-token', 'signing_secret' => $secret]);
    (new ChannelServiceProvider(app()))->boot();

    return $secret;
}

function slackMention(string $secret, string $text = 'fix the login bug', array $event = []): void
{
    $body = (string) json_encode(['type' => 'event_callback', 'event_id' => 'Ev' . Str::random(10), 'event' => $event + ['type' => 'app_mention', 'text' => '<@U_BOT_ID> ' . $text, 'channel' => 'C12345678', 'ts' => '1234567890.123456', 'user' => 'U_USER_ID']]);
    $headers = signSlackPayload($body, $secret);

    test()->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ])->assertSuccessful();
}

function acknowledgmentSentence(): ?string
{
    $sentence = null;
    Queue::assertPushed(SendNotificationJob::class, function (SendNotificationJob $job) use (&$sentence): bool {
        if ($job->type !== NotificationType::Acknowledgment) {
            return false;
        }
        $sentence = $job->publicRepoSentence;

        return true;
    });

    return $sentence;
}

// --- The sentence ---

it('says nothing for a private repo, an unknown visibility or a repo Yak does not know', function () {
    $private = YakTask::factory()->create(['repo' => Repository::factory()->create(['slug' => 'acme/closed'])->slug]);
    $unknown = YakTask::factory()->create(['repo' => Repository::factory()->unknownVisibility()->create(['slug' => 'acme/maybe'])->slug]);
    $missing = YakTask::factory()->create(['repo' => 'acme/ghost']);

    expect(PublicRepoSentence::for($private))->toBeNull()
        ->and(PublicRepoSentence::for($unknown))->toBeNull()
        ->and(PublicRepoSentence::for($missing))->toBeNull();
});

it('gives the full sentence for a public repo and one line per public repo for a request across repos', function () {
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    Repository::factory()->create(['slug' => 'acme/closed']);
    $task = YakTask::factory()->create(['repo' => 'acme/open']);

    expect(PublicRepoSentence::for($task))->toBe(PUBLIC_SENTENCE)
        ->and(PublicRepoSentence::for($task, ['acme/closed']))->toBe('acme/open is a public repo, so Yak works on it with limited access, and that pull request is public.');
});

it('follows the flag of the thread once there is one', function () {
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    $task = YakTask::factory()->create(['repo' => 'acme/open']);
    Thread::withoutGlobalScopes()->whereKey($task->thread_id)->update(['has_public_repo_limits' => false]);

    expect(PublicRepoSentence::for($task->fresh()))->toBeNull();
});

// --- Slack ---

it('adds the sentence to the first reply of a Slack mention for a public repo', function () {
    $secret = enableSlackForReplies();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['ok' => true])]);
    Repository::factory()->public()->default()->create(['slug' => 'acme/open']);

    slackMention($secret);

    expect(acknowledgmentSentence())->toBe(PUBLIC_SENTENCE);
});

it('adds no sentence to the first reply of a Slack mention for a private repo', function () {
    $secret = enableSlackForReplies();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['ok' => true])]);
    Repository::factory()->default()->create(['slug' => 'acme/closed']);

    slackMention($secret);

    expect(acknowledgmentSentence())->toBeNull();
});

it('puts the sentence after the text in Slack even when the personality call fails', function () {
    config()->set('ai.providers.anthropic.key', 'test-api-key');
    enableSlackForReplies();
    Ai::fakeAgent(PersonalityAgent::class, function () {
        throw new RuntimeException('timeout');
    });
    Http::fake(['*' => Http::response(['ok' => true])]);
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    $task = YakTask::factory()->create(['source' => 'slack', 'repo' => 'acme/open', 'slack_channel' => 'C1', 'slack_thread_ts' => '1.1']);

    SendNotificationJob::dispatchSync($task, NotificationType::Acknowledgment, 'Task: fix it', publicRepoSentence: PublicRepoSentence::for($task));

    Http::assertSent(fn ($request) => str_contains($request->url(), 'chat.postMessage')
        && $request['text'] === "On it — Task: fix it 🐃\n\n" . PUBLIC_SENTENCE);
});

it('does not hand the sentence to the personality model', function () {
    config()->set('ai.providers.anthropic.key', 'test-api-key');
    enableSlackForReplies();
    Ai::fakeAgent(PersonalityAgent::class, ['On it.']);
    Http::fake(['*' => Http::response(['ok' => true])]);
    $task = YakTask::factory()->create(['source' => 'slack', 'slack_channel' => 'C1', 'slack_thread_ts' => '1.1']);

    SendNotificationJob::dispatchSync($task, NotificationType::Acknowledgment, 'Task: fix it', publicRepoSentence: PUBLIC_SENTENCE);

    PersonalityAgent::assertPrompted(fn ($prompt) => ! str_contains((string) $prompt->prompt, 'public repo'));
    Http::assertSent(fn ($request) => str_contains($request->url(), 'chat.postMessage') && $request['text'] === "On it.\n\n" . PUBLIC_SENTENCE);
});

it('names a mix of repos in the reply to a Slack request across repos', function () {
    $secret = enableSlackForReplies();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['ok' => true])]);
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    Repository::factory()->create(['slug' => 'acme/closed']);

    slackMention($secret, 'fix the bug in acme/open and acme/closed');

    expect(acknowledgmentSentence())->toBe('acme/open is a public repo, so Yak works on it with limited access, and that pull request is public.');
});

it('adds the sentence in the reply after a person picked the public repo', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    Repository::factory()->create(['slug' => 'acme/closed']);
    $task = YakTask::factory()->create(['source' => 'slack', 'repo' => 'unknown', 'status' => TaskStatus::AwaitingClarification, 'clarification_options' => ['acme/open', 'acme/closed']]);

    RepoClarificationResolver::resolve($task, 'acme/open');

    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->message === PUBLIC_SENTENCE && ! $job->personalize);
});

it('adds nothing after a person picked a private repo', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    Repository::factory()->create(['slug' => 'acme/closed']);
    $task = YakTask::factory()->create(['source' => 'slack', 'repo' => 'unknown', 'status' => TaskStatus::AwaitingClarification, 'clarification_options' => ['acme/open', 'acme/closed']]);

    RepoClarificationResolver::resolve($task, 'acme/closed');

    Queue::assertNotPushed(SendNotificationJob::class);
});

// --- Linear ---

it('adds the sentence to the first Linear reply for a public repo, also when the personality call times out', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    config()->set('ai.providers.anthropic.key', 'test-api-key');
    Ai::fakeAgent(PersonalityAgent::class, function () {
        throw new RuntimeException('timeout');
    });
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    Repository::factory()->public()->default()->create(['slug' => 'acme/open']);

    postLinearWebhook(agentSessionCreatedPayload(), $secret)->assertSuccessful();

    Http::assertSent(fn ($request) => str_contains($request->url(), 'api.linear.app/graphql')
        && str_contains((string) ($request['variables']['input']['content']['body'] ?? ''), "\n\n" . PUBLIC_SENTENCE));
});

it('adds no sentence to the first Linear reply for a private repo', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    Repository::factory()->default()->create(['slug' => 'acme/closed']);

    postLinearWebhook(agentSessionCreatedPayload(), $secret)->assertSuccessful();

    Http::assertNotSent(fn ($request) => str_contains($request->body(), 'is a public repo'));
});

it('adds nothing for a repo of unknown visibility in Linear', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    Repository::factory()->unknownVisibility()->default()->create(['slug' => 'acme/maybe']);

    postLinearWebhook(agentSessionCreatedPayload(), $secret)->assertSuccessful();

    Http::assertNotSent(fn ($request) => str_contains($request->body(), 'is a public repo'));
});

// --- Fix round 1 ---

it('handles a job that was queued before the sentence existed', function () {
    enableSlackForReplies();
    Http::fake(['*' => Http::response(['ok' => true])]);
    $task = YakTask::factory()->create(['source' => 'slack', 'slack_channel' => 'C1', 'slack_thread_ts' => '1.1']);
    $payload = serialize(new SendNotificationJob($task, NotificationType::Progress, 'Working.', personalize: false));
    expect($payload)->not->toContain('publicRepoSentence');

    $job = unserialize($payload);
    $job->handle(app(ChannelRegistry::class));

    Http::assertSent(fn ($request) => str_contains($request->url(), 'chat.postMessage'));
});

it('puts one line per public repo in the reply to a request across two public repos', function () {
    $secret = enableSlackForReplies();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['ok' => true])]);
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    Repository::factory()->public()->create(['slug' => 'acme/also-open']);

    slackMention($secret, 'fix the bug in acme/open and acme/also-open');

    $lines = explode("\n", (string) acknowledgmentSentence());

    expect($lines)->toHaveCount(2)
        ->and($lines)->toContain('acme/open is a public repo, so Yak works on it with limited access, and that pull request is public.')
        ->and($lines)->toContain('acme/also-open is a public repo, so Yak works on it with limited access, and that pull request is public.');
});

it('keeps the sentence in its own block after a very long reply in Slack', function () {
    enableSlackForReplies();
    Http::fake(['*' => Http::response(['ok' => true])]);
    $task = YakTask::factory()->create(['source' => 'slack', 'slack_channel' => 'C1', 'slack_thread_ts' => '1.1']);

    SendNotificationJob::dispatchSync($task, NotificationType::Progress, str_repeat('a', 2950), personalize: false, publicRepoSentence: PUBLIC_SENTENCE);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'chat.postMessage')
        && mb_strlen($request['blocks'][0]['text']['text']) === 2950
        && $request['blocks'][1]['text']['text'] === PUBLIC_SENTENCE);
});

it('escapes the sentence for Slack only', function () {
    enableSlackForReplies();
    Http::fake(['*' => Http::response(['ok' => true])]);
    $task = YakTask::factory()->create(['source' => 'slack', 'slack_channel' => 'C1', 'slack_thread_ts' => '1.1']);

    SendNotificationJob::dispatchSync($task, NotificationType::Progress, 'Working.', personalize: false, publicRepoSentence: 'a&b is a public repo, so Yak works on it with limited access, and that pull request is public.');

    Http::assertSent(fn ($request) => str_contains($request->url(), 'chat.postMessage') && str_contains($request['text'], 'a&amp;b is a public repo'));
});

it('sends nothing after a repo pick on a request from the web', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    $task = YakTask::factory()->create(['source' => 'web', 'repo' => 'unknown', 'status' => TaskStatus::AwaitingClarification, 'clarification_options' => ['acme/open']]);

    RepoClarificationResolver::resolve($task, 'acme/open');

    Queue::assertNotPushed(SendNotificationJob::class);
});

it('puts the sentence in the Linear reply after a repo pick, after the working text', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    Repository::factory()->create(['slug' => 'acme/closed']);
    $task = YakTask::factory()->create(['source' => 'linear', 'repo' => 'unknown', 'status' => TaskStatus::AwaitingClarification, 'clarification_options' => ['acme/open', 'acme/closed'], 'linear_agent_session_id' => 'sess-pick']);
    $payload = (string) json_encode(['type' => 'AgentSessionEvent', 'action' => 'prompted', 'organizationId' => TEST_WORKSPACE_ID, 'agentSession' => ['id' => 'sess-pick'], 'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'body' => 'acme/open']]);

    postLinearWebhook($payload, $secret)->assertSuccessful();

    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->message === 'Working in acme/open now.' && $job->publicRepoSentence === PUBLIC_SENTENCE);
    Queue::assertNotPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->message === PUBLIC_SENTENCE);
});

it('gives sub-thread rows of the list their own flag and a research sub-thread the flag of its parent', function () {
    $user = User::factory()->create();
    $root = Thread::factory()->create(['repo' => 'acme/closed', 'created_by_user_id' => $user->id]);
    $limited = Thread::factory()->create(['repo' => 'acme/open', 'parent_thread_id' => $root->id, 'created_by_user_id' => $user->id]);
    Thread::withoutGlobalScopes()->whereKey($limited->id)->update(['has_public_repo_limits' => true]);
    $limitedRoot = Thread::factory()->create(['repo' => 'acme/open', 'created_by_user_id' => $user->id]);
    Thread::withoutGlobalScopes()->whereKey($limitedRoot->id)->update(['has_public_repo_limits' => true]);
    $research = Thread::factory()->create(['repo' => 'acme/open', 'parent_thread_id' => $limitedRoot->id, 'kind' => ThreadKind::Research, 'created_by_user_id' => $user->id]);
    Thread::withoutGlobalScopes()->whereKey($research->id)->update(['has_public_repo_limits' => false]);

    $rows = collect($this->getJson('/api/app/v1/threads', phoneHeadersFor($user))->assertOk()->json('threads'))->keyBy('id');

    expect($rows[$root->public_id]['isPublicRepo'])->toBeFalse()
        ->and($rows[$root->public_id]['children'][0]['isPublicRepo'])->toBeTrue()
        ->and($rows[$limitedRoot->public_id]['children'][0]['isPublicRepo'])->toBeTrue()
        ->and($rows[$limitedRoot->public_id]['children'][0]['isPublic'])->toBeTrue();
});

it('adds the sentence to the first reply of a Slack direct message for a public repo', function () {
    $secret = enableSlackForReplies();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['ok' => true])]);
    Repository::factory()->public()->default()->create(['slug' => 'acme/open']);

    slackMention($secret, 'fix the login bug', ['type' => 'message', 'channel_type' => 'im', 'text' => 'fix the login bug']);

    expect(acknowledgmentSentence())->toBe(PUBLIC_SENTENCE);
});
