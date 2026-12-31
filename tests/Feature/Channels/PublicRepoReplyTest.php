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

it('gives the sentence only for a repo known to be public, one line for each in a request across repos', function () {
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    Repository::factory()->public()->create(['slug' => 'acme/also-open']);
    Repository::factory()->create(['slug' => 'acme/closed']);
    Repository::factory()->unknownVisibility()->create(['slug' => 'acme/maybe']);
    Repository::factory()->public()->create(['slug' => 'acme/workspace', 'is_workspace' => true]);
    $sentenceFor = fn (string $repo, array $others = []): ?string => PublicRepoSentence::for(YakTask::factory()->create(['repo' => $repo]), $others);
    $line = fn (string $slug): string => "{$slug} is a public repo, so Yak works on it with limited access, and that pull request is public.";

    foreach (['acme/closed', 'acme/maybe', 'acme/ghost', 'acme/workspace'] as $repo) {
        expect($sentenceFor($repo))->toBeNull();
    }
    expect($sentenceFor('acme/open'))->toBe(PUBLIC_SENTENCE)
        ->and($sentenceFor('acme/open', ['acme/closed']))->toBe($line('acme/open'))
        ->and($sentenceFor('acme/open', ['acme/also-open']))->toBe($line('acme/open') . "\n" . $line('acme/also-open'));

    // Once the task has a thread, the thread's own flag decides.
    $task = YakTask::factory()->create(['repo' => 'acme/open']);
    Thread::withoutGlobalScopes()->whereKey($task->thread_id)->update(['has_public_repo_limits' => false]);

    expect(PublicRepoSentence::for($task->fresh()))->toBeNull();
});

it('adds the sentence to the first Slack reply of a request about a public repo', function (array $repositories, string $text, array $event, ?string $sentence) {
    $secret = enableSlackForReplies();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['ok' => true])]);
    foreach ($repositories as $slug => $state) {
        $factory = Repository::factory();
        ($state === 'public' ? $factory->public() : $factory)->create(['slug' => $slug, 'is_default' => count($repositories) === 1]);
    }

    slackMention($secret, $text, $event);

    expect(acknowledgmentSentence())->toBe($sentence);
})->with([
    'mention, public' => [['acme/open' => 'public'], 'fix the login bug', [], PUBLIC_SENTENCE],
    'mention, private' => [['acme/closed' => 'private'], 'fix the login bug', [], null],
    'direct message, public' => [['acme/open' => 'public'], 'fix the login bug', ['type' => 'message', 'channel_type' => 'im', 'text' => 'fix the login bug'], PUBLIC_SENTENCE],
    'across a public and a private repo' => [['acme/open' => 'public', 'acme/closed' => 'private'], 'fix the bug in acme/open and acme/closed', [], 'acme/open is a public repo, so Yak works on it with limited access, and that pull request is public.'],
]);

it('puts the fixed sentence after the generated text, which never sees it', function (bool $isModelDown, string $text) {
    config()->set('ai.providers.anthropic.key', 'test-api-key');
    enableSlackForReplies();
    Ai::fakeAgent(PersonalityAgent::class, $isModelDown ? fn () => throw new RuntimeException('timeout') : ['On it.']);
    Http::fake(['*' => Http::response(['ok' => true])]);
    $task = YakTask::factory()->create(['source' => 'slack', 'slack_channel' => 'C1', 'slack_thread_ts' => '1.1']);

    SendNotificationJob::dispatchSync($task, NotificationType::Acknowledgment, 'Task: fix it', publicRepoSentence: PUBLIC_SENTENCE);

    if (! $isModelDown) {
        PersonalityAgent::assertPrompted(fn ($prompt) => ! str_contains((string) $prompt->prompt, 'public repo'));
    }
    Http::assertSent(fn ($request) => str_contains($request->url(), 'chat.postMessage') && $request['text'] === $text . "\n\n" . PUBLIC_SENTENCE);
})->with([
    'the model answers' => [false, 'On it.'],
    'the model call fails' => [true, 'On it — Task: fix it 🐃'],
]);

it('sends the sentence after a repo pick only for a public repo and only to a chat channel', function (string $source, string $pick, bool $isSent) {
    Queue::fake()->except(ProcessWebhookJob::class);
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    Repository::factory()->create(['slug' => 'acme/closed']);
    $task = YakTask::factory()->create(['source' => $source, 'repo' => 'unknown', 'status' => TaskStatus::AwaitingClarification, 'clarification_options' => ['acme/open', 'acme/closed']]);

    RepoClarificationResolver::resolve($task, $pick);

    $sent = Queue::pushed(SendNotificationJob::class)->map(fn (SendNotificationJob $job): array => [$job->message, $job->personalize])->all();
    expect($sent)->toBe($isSent ? [[PUBLIC_SENTENCE, false]] : []);
})->with([
    'Slack, public' => ['slack', 'acme/open', true],
    'Slack, private' => ['slack', 'acme/closed', false],
    'web, public' => ['web', 'acme/open', false],
]);

it('adds the sentence to the first Linear reply only for a public repo, also when the personality call fails', function (string $visibility, bool $isSaid) {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    config()->set('ai.providers.anthropic.key', 'test-api-key');
    Ai::fakeAgent(PersonalityAgent::class, fn () => throw new RuntimeException('timeout'));
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    $factory = Repository::factory()->default();
    match ($visibility) {
        'public' => $factory->public()->create(['slug' => 'acme/open']),
        'private' => $factory->create(['slug' => 'acme/open']),
        'unknown' => $factory->unknownVisibility()->create(['slug' => 'acme/open']),
    };

    postLinearWebhook(agentSessionCreatedPayload(), $secret)->assertSuccessful();

    $replies = Http::recorded(fn ($request) => str_contains($request->url(), 'api.linear.app/graphql') && isset($request['variables']['input']['content']['body']))
        ->map(fn (array $pair): string => $pair[0]['variables']['input']['content']['body']);
    expect($replies)->not->toBeEmpty()
        ->and($replies->contains(fn (string $body): bool => str_contains($body, "\n\n" . PUBLIC_SENTENCE)))->toBe($isSaid)
        ->and($replies->contains(fn (string $body): bool => str_contains($body, 'is a public repo')))->toBe($isSaid);
})->with([['public', true], ['private', false], ['unknown', false]]);

it('gives the sentence its own escaped block after a long Slack reply, and still sends a job queued without it', function () {
    enableSlackForReplies();
    Http::fake(['*' => Http::response(['ok' => true])]);
    $task = YakTask::factory()->create(['source' => 'slack', 'slack_channel' => 'C1', 'slack_thread_ts' => '1.1']);
    $sentence = 'a&b is a public repo, so Yak works on it with limited access, and that pull request is public.';

    SendNotificationJob::dispatchSync($task, NotificationType::Progress, str_repeat('a', 2950), personalize: false, publicRepoSentence: $sentence);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'chat.postMessage')
        && mb_strlen($request['blocks'][0]['text']['text']) === 2950
        && $request['blocks'][1]['text']['text'] === str_replace('&', '&amp;', $sentence)
        && str_ends_with($request['text'], str_replace('&', '&amp;', $sentence)));

    $payload = serialize(new SendNotificationJob($task, NotificationType::Progress, 'Working.', personalize: false));
    expect($payload)->not->toContain('publicRepoSentence');

    unserialize($payload)->handle(app(ChannelRegistry::class));

    Http::assertSent(fn ($request) => str_contains($request->url(), 'chat.postMessage') && $request['text'] === 'Working.');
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
