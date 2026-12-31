<?php

use App\Enums\ClaudeAccountWork;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadKind;
use App\Enums\ThreadSource;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use App\Services\ConcernsDraft;
use App\Services\RepoClarificationResolver;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadOrigin;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function threadRuntimeSlackMention(string $text): void
{
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['slack.com/api/*' => Http::response(['ok' => true])]);
    $secret = 'test-slack-signing-secret';
    config()->set('yak.channels.slack', ['driver' => 'slack', 'bot_token' => 'xoxb-test-token', 'signing_secret' => $secret]);
    (new ChannelServiceProvider(app()))->boot();

    $body = (string) json_encode([
        'type' => 'event_callback',
        'event_id' => 'Ev' . Str::random(10),
        'event' => ['type' => 'app_mention', 'text' => '<@U_BOT_ID> ' . $text, 'channel' => 'C12345678', 'ts' => '1234567890.123456', 'user' => 'U_USER_ID'],
    ]);
    $headers = signSlackPayload($body, $secret);

    test()->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ]);
}

it('creates a slack thread for a slack task with a known repository', function (): void {
    Repository::factory()->default()->create(['slug' => 'acme/api']);

    threadRuntimeSlackMention('fix the login bug');

    $thread = Thread::query()->sole();
    expect(YakTask::query()->sole()->thread_id)->toBe($thread->id)
        ->and($thread->source)->toBe(ThreadSource::Slack)
        ->and($thread->repo)->toBe('acme/api')
        ->and($thread->hasRepository())->toBeTrue();
});

it('creates a thread without a repository for a slack task that must ask, and attaches the answer', function (): void {
    Repository::factory()->create(['slug' => 'other-repo']);
    Repository::factory()->default()->create(['slug' => 'default-repo']);

    threadRuntimeSlackMention('fix something');

    $task = YakTask::query()->sole();
    $thread = Thread::query()->findOrFail($task->thread_id);
    expect($task->repo)->toBe('unknown')
        ->and($thread->repo)->toBe(Thread::UNKNOWN_REPOSITORY)
        ->and($thread->hasRepository())->toBeFalse()
        ->and($thread->source)->toBe(ThreadSource::Slack);

    RepoClarificationResolver::resolve($task, 'other-repo');

    $thread->refresh();
    expect($thread->repo)->toBe('other-repo')
        ->and($thread->hasRepository())->toBeTrue()
        ->and($thread->repositories()->pluck('repo')->all())->toBe(['other-repo'])
        ->and(app(ThreadFactory::class)->forTask($task->refresh())->id)->toBe($thread->id)
        ->and(Thread::query()->count())->toBe(1);
});

it('gives each root task one thread, and none to setup and review tasks', function (): void {
    foreach ([TaskMode::Setup, TaskMode::Review] as $mode) {
        expect(YakTask::factory()->create(['mode' => $mode])->refresh()->thread_id)->toBeNull($mode->value);
    }
    expect(Thread::query()->count())->toBe(0);

    $research = YakTask::factory()->create(['mode' => TaskMode::Research, 'source' => 'cli', 'external_id' => 'CLI-1'])->refresh();
    expect($research->thread->source)->toBe(ThreadSource::Cli);

    $root = YakTask::factory()->create(['status' => TaskStatus::Success, 'branch_name' => 'yak/x', 'source' => 'slack', 'author_name' => 'Ada', 'started_by_user_id' => null]);
    $followUp = YakTask::factory()->create(['parent_task_id' => $root->id, 'repo' => $root->repo]);
    expect($followUp->refresh()->thread_id)->toBeNull()
        ->and(app(ThreadFactory::class)->forTask($followUp)->id)->toBe($root->thread_id)
        ->and($root->thread->source)->toBe(ThreadSource::Slack)
        ->and($root->thread->starter_name)->toBe('Ada');

    $stale = YakTask::query()->findOrFail($research->id);
    $stale->setRawAttributes(array_merge($stale->getAttributes(), ['thread_id' => null]), true);
    expect(app(ThreadFactory::class)->forTask($stale)->id)->toBe($research->thread_id)
        ->and(Thread::query()->count())->toBe(2);

    YakTask::factory()->create(['thread_id' => Thread::factory()->create()->id]);
    expect(Thread::query()->count())->toBe(3);
});

it('keeps the task and reports the error when its thread cannot be created', function (): void {
    Exceptions::fake();
    $this->mock(ThreadFactory::class)->shouldReceive('forTask')->andThrow(new RuntimeException('no thread'));

    $task = YakTask::factory()->create(['mode' => TaskMode::Fix]);

    expect(YakTask::query()->findOrFail($task->id)->thread_id)->toBeNull();
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'no thread');
});

it('works out the origin of a thread from the request that created it', function (): void {
    $of = fn (array $attributes, ThreadSource $fallback = ThreadSource::Dashboard): array => app(ThreadOrigin::class)->forRequest(YakTask::factory()->make($attributes), $fallback);

    expect($of(['source' => 'linear', 'external_id' => 'LINEAR-ENG-42', 'external_url' => 'https://linear.app/x/issue/ENG-42', 'author_name' => 'Ada', 'started_by_user_id' => null]))->toMatchArray([
        'source' => ThreadSource::Linear, 'source_reference' => 'ENG-42', 'source_url' => 'https://linear.app/x/issue/ENG-42', 'starter_name' => 'Ada',
    ])
        ->and($of(['source' => 'ci-failure', 'external_url' => 'https://github.com/acme/app/actions/runs/1/job/2']))->toMatchArray([
            'source' => ThreadSource::Github, 'source_url' => 'https://github.com/acme/app/actions/runs/1/job/2',
        ])
        ->and($of(['source' => 'slack', 'author_name' => 'Ada', 'started_by_user_id' => 7])['starter_name'])->toBeNull()
        ->and($of(['source' => 'something-else'], ThreadSource::Cli)['source'])->toBe(ThreadSource::Cli)
        ->and($of(['source' => 'cli', 'mode' => TaskMode::Research, 'external_id' => 'CLI-1'])['source'])->toBe(ThreadSource::Cli)
        ->and(app(ThreadOrigin::class)->forRequest(null))->toMatchArray(['source' => ThreadSource::Dashboard, 'source_reference' => null, 'source_url' => null, 'starter_name' => null]);

    foreach (['preview-repair' => ThreadSource::PreviewRepair, 'flaky-test' => ThreadSource::Github, 'manual' => ThreadSource::Cli, 'system' => ThreadSource::Cli] as $taskSource => $source) {
        expect($of(['source' => $taskSource])['source'])->toBe($source, $taskSource);
    }
});

it('marks risk profile research and sub-threads with their own sources', function (): void {
    Queue::fake();
    $repository = Repository::factory()->create();
    foreach (['cli', 'dashboard'] as $from) {
        $task = app(ConcernsDraft::class)->start($repository, $from);
        expect(app(ThreadOrigin::class)->forRequest($task)['source'])->toBe(ThreadSource::RepositoryResearch, $from);
    }

    $parent = Thread::factory()->create(['sandbox_container' => 'yak-thread-parent']);
    $child = app(ChildSpawner::class)->spawn($parent, 'helper', 'Find callers.', ThreadKind::Research, null);
    expect($child->fresh()->source)->toBe(ThreadSource::Stack);
});

it('opens only the threads that Yak starts by itself on the account of the observations route', function (): void {
    $shared = ClaudeAccount::factory()->system()->default()->create();
    $routed = ClaudeAccount::factory()->create();
    Repository::factory()->create(['slug' => 'acme/web']);
    ClaudeAccountRoute::factory()->create(['repo' => 'acme/web', 'work' => ClaudeAccountWork::Observations, 'claude_account_id' => $routed->id]);
    $accountOf = fn (string $source): ?int => app(ThreadFactory::class)->forTask(YakTask::factory()->create(['source' => $source, 'repo' => 'acme/web', 'started_by_user_id' => null]))->claude_account_id;

    expect($accountOf('sentry'))->toBe($routed->id)
        ->and($accountOf('slack'))->toBe($shared->id);
});
