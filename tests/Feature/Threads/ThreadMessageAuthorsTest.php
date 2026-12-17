<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadVisibility;
use App\Enums\TurnMessageKind;
use App\Http\Resources\ThreadMessagesData;
use App\Http\Resources\ThreadPageData;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\CoOwner\TaskRequester;
use App\Services\DirectMessageRecipients;
use App\Services\FollowUpTaskFactory;
use App\Services\Threads\SteeringDelivery;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadSharing;
use App\Services\Threads\ThreadTurns;
use App\Support\Backfills\BackfillThreadTurnMessageAuthors;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Helpers/SlackHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/LiveQuestionHelpers.php';

function messageFor(YakTask $task, array $runAttributes = []): ThreadTurnMessage
{
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $task->thread_id, ...$runAttributes]);

    return ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => $task->description]);
}

it('names a Slack requester who maps to a Yak user and credits the Slack source', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['ok' => true])]);
    config()->set('yak.channels.slack', ['driver' => 'slack', 'bot_token' => 'xoxb-test-token', 'signing_secret' => 'test-slack-signing-secret']);
    (new ChannelServiceProvider(app()))->boot();
    Repository::factory()->create(['slug' => 'only-repo']);
    $ada = User::factory()->create(['name' => 'Ada Lovelace', 'slack_user_id' => 'U_MAPPED']);

    $body = (string) json_encode(['type' => 'event_callback', 'event_id' => 'Ev1', 'event' => ['type' => 'app_mention', 'text' => '<@U_BOT_ID> fix it', 'channel' => 'C1', 'ts' => '1.1', 'user' => 'U_MAPPED']]);
    $headers = signSlackPayload($body, 'test-slack-signing-secret');
    $this->call('POST', '/webhooks/slack', content: $body, server: ['HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'], 'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'], 'CONTENT_TYPE' => 'application/json'])->assertSuccessful();

    $task = YakTask::query()->where('source', 'slack')->firstOrFail();
    expect($task->started_by_user_id)->toBe($ada->id)->and($task->author_user_id)->toBe($ada->id);

    messageFor($task);
    $message = ThreadMessagesData::for(Thread::query()->findOrFail($task->thread_id))[0];

    expect($message)->toMatchArray(['authorName' => 'Ada Lovelace', 'authorInitials' => 'AL', 'isReply' => false, 'isRetry' => false, 'retryNumber' => null])
        ->and($message['via'])->toMatchArray(['key' => 'slack', 'label' => 'Slack']);
});

it('shows an unmapped Slack requester by name, never a question mark', function () {
    $task = YakTask::factory()->create(['source' => 'slack', 'author_name' => 'Grace Hopper', 'started_by_user_id' => null]);
    messageFor($task);

    $message = ThreadMessagesData::for(Thread::query()->findOrFail($task->thread_id))[0];

    expect($message)->toMatchArray(['authorName' => 'Grace Hopper', 'authorInitials' => 'GH'])
        ->and($message['via']['key'])->toBe('slack');
});

it('falls back to Yak when nobody is known', function () {
    $task = YakTask::factory()->create(['source' => 'sentry', 'author_name' => null, 'started_by_user_id' => null]);
    messageFor($task);

    expect(ThreadMessagesData::for(Thread::query()->findOrFail($task->thread_id))[0])->toMatchArray(['authorName' => 'Yak', 'authorInitials' => 'Y']);
});

it('has no via for a dashboard message', function () {
    $task = YakTask::factory()->create(['source' => 'dashboard']);
    messageFor($task);

    expect(ThreadMessagesData::for(Thread::query()->findOrFail($task->thread_id))[0]['via'])->toBeNull();
});

it('credits a Linear reply to the person who replied, not the starter', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $starter = User::factory()->create(['name' => 'Starter Person']);
    $replier = User::factory()->create(['name' => 'Second Person', 'email' => 'second@example.com']);
    $root = YakTask::factory()->success()->create([
        'source' => 'linear', 'pr_url' => 'https://github.com/acme/web/pull/9', 'branch_name' => 'yak/x',
        'started_by_user_id' => $starter->id, 'author_name' => 'Starter Person', 'linear_agent_session_id' => 'sess-1',
    ]);

    $child = app(FollowUpTaskFactory::class)->create($root, 'one more thing', 'linear', authorName: 'Second Person', replier: $replier);
    messageFor($child, ['driver_user_id' => $replier->id]);

    expect($child->started_by_user_id)->toBe($starter->id)->and($child->author_user_id)->toBe($replier->id)->and($child->author_name)->toBe('Second Person')
        ->and(app(TaskRequester::class)->for($child)?->id)->toBe($starter->id);

    $message = ThreadMessagesData::for(Thread::query()->findOrFail($child->thread_id))[0];

    expect($message)->toMatchArray(['authorName' => 'Second Person', 'isReply' => true])
        ->and($message['via']['key'])->toBe('linear');
});

it('stores the replier name only when no Yak user matches', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $starter = User::factory()->create();
    $root = YakTask::factory()->success()->create([
        'source' => 'linear', 'pr_url' => 'https://github.com/acme/web/pull/9', 'branch_name' => 'yak/x', 'started_by_user_id' => $starter->id,
    ]);

    $child = app(FollowUpTaskFactory::class)->create($root, 'hello', 'linear', authorName: 'Outside Person');

    expect($child->started_by_user_id)->toBe($starter->id)->and($child->author_user_id)->toBeNull()->and($child->author_name)->toBe('Outside Person')
        ->and(app(DirectMessageRecipients::class)->for($child, NotificationType::Result))->toHaveCount(1);
    messageFor($child);
    expect(ThreadMessagesData::for(Thread::query()->findOrFail($child->thread_id))[0]['authorName'])->toBe('Outside Person');
    Queue::assertPushed(RunFollowUpJob::class);
});

it('does not mark a dashboard follow-up as a reply', function () {
    $root = YakTask::factory()->success()->create(['source' => 'slack']);
    $child = YakTask::factory()->create(['source' => 'dashboard', 'parent_task_id' => $root->id, 'thread_id' => $root->thread_id]);
    messageFor($child);

    $message = ThreadMessagesData::for(Thread::query()->findOrFail($child->thread_id))[0];

    expect($message['isReply'])->toBeFalse()->and($message['via'])->toBeNull();
});

it('shows the request when a task first runs as a retry', function () {
    $root = YakTask::factory()->success()->create(['source' => 'github']);
    $child = YakTask::factory()->create(['source' => 'github', 'parent_task_id' => $root->id, 'thread_id' => $root->thread_id, 'author_name' => 'robin', 'description' => 'The FK failure still happens']);
    foreach ([1, 2] as $attempt) {
        $run = TaskRun::factory()->create(['yak_task_id' => $child->id, 'thread_id' => $child->thread_id, 'kind' => TaskRunKind::Retry]);
        ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => null]);
    }

    $messages = ThreadMessagesData::for(Thread::query()->findOrFail($child->thread_id));

    expect($messages[0])->toMatchArray(['isRetry' => false, 'retryNumber' => null, 'text' => 'The FK failure still happens', 'authorName' => 'robin'])
        ->and($messages[1])->toMatchArray(['isRetry' => true, 'retryNumber' => 1, 'text' => '']);
});

it('shows a retry as a slim row without the request text', function () {
    $task = YakTask::factory()->create(['description' => 'Fix the login bug']);
    messageFor($task);
    messageFor($task, ['kind' => TaskRunKind::Retry]);
    messageFor($task, ['kind' => TaskRunKind::Retry]);

    $messages = ThreadMessagesData::for(Thread::query()->findOrFail($task->thread_id));

    expect($messages[0]['isRetry'])->toBeFalse()
        ->and($messages[1])->toMatchArray(['isRetry' => true, 'retryNumber' => 1, 'text' => '', 'bodyHtml' => ''])
        ->and($messages[2])->toMatchArray(['isRetry' => true, 'retryNumber' => 2, 'text' => '']);
});

it('shows what a person sends during a retry instead of folding it into the retry row', function () {
    $task = YakTask::factory()->create(['description' => 'Fix the CI audit failure']);
    messageFor($task);
    $retry = messageFor($task, ['kind' => TaskRunKind::Retry]);
    $answered = ['questions' => [['header' => 'npm crash', 'question' => 'How should I handle it?', 'options' => [], 'other' => 'Why does it crash?', 'skipped' => false]], 'note' => null, 'leftToClaude' => false, 'cancelled' => false];
    ThreadTurnMessage::factory()->create([
        'task_run_id' => $retry->task_run_id, 'kind' => TurnMessageKind::Steer, 'text' => "How should I handle it?\nWhy does it crash?",
        'author_name' => 'Ada Lovelace', 'answered_questions' => $answered,
    ]);

    $messages = ThreadMessagesData::for(Thread::query()->findOrFail($task->thread_id));

    expect($messages[1])->toMatchArray(['isRetry' => true, 'retryNumber' => 1])
        ->and($messages[2])->toMatchArray(['isRetry' => false, 'retryNumber' => null, 'text' => "How should I handle it?\nWhy does it crash?", 'authorName' => 'Ada Lovelace'])
        ->and($messages[2]['answeredQuestions']['questions'][0]['other'])->toBe('Why does it crash?');
});

it('lets the driver of an ownerless team thread share it and become its owner', function () {
    $thread = Thread::factory()->create(['visibility' => ThreadVisibility::Team, 'owner_user_id' => null]);
    $user = User::factory()->create();

    expect(ThreadPageData::build($thread, $user)['thread']['canShare'])->toBeTrue();

    app(ThreadSharing::class)->apply($thread, $user, ThreadShareMode::Everyone);

    expect($thread->refresh()->owner_user_id)->toBe($user->id);
    expect(ThreadPageData::build($thread, User::factory()->create())['thread']['canShare'])->toBeFalse();
});

it('keeps a private thread owner-only and lets nobody claim an owned team thread', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $private = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => null]);
    $owned = Thread::factory()->create(['visibility' => ThreadVisibility::Team, 'owner_user_id' => $owner->id]);

    expect(ThreadPageData::build($private, $other)['thread']['canShare'])->toBeFalse()
        ->and(ThreadPageData::build($owned, $other)['thread']['canShare'])->toBeFalse()
        ->and(ThreadPageData::build($owned, $owner)['thread']['canShare'])->toBeTrue();
    expect(fn () => app(ThreadSharing::class)->apply($private, $other, ThreadShareMode::Everyone))->toThrow(AuthorizationException::class);
    expect(fn () => app(ThreadSharing::class)->apply($owned, $other, ThreadShareMode::OnlyMe))->toThrow(AuthorizationException::class);
});

it('serves the share dialog data to the driver of an ownerless team thread but not to others on a private thread', function () {
    $user = User::factory()->create();
    $team = Thread::factory()->create(['visibility' => ThreadVisibility::Team, 'owner_user_id' => null]);
    $private = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id]);

    $this->actingAs($user)->getJson(route('threads.share.show', $team))->assertOk();
    $this->actingAs($user)->getJson(route('threads.share.show', $private))->assertNotFound();
    $this->actingAs($user)->putJson(route('threads.share.update', $team), ['mode' => 'everyone'])->assertOk();
    expect($team->refresh()->owner_user_id)->toBe($user->id);
});

it('keeps the requester as the fallback driver when the replier has no Yak user', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $starter = User::factory()->create();
    $replier = User::factory()->create();
    $root = YakTask::factory()->success()->create(['source' => 'linear', 'pr_url' => 'https://github.com/acme/web/pull/9', 'branch_name' => 'yak/x', 'started_by_user_id' => $starter->id]);

    $byReplier = app(FollowUpTaskFactory::class)->create($root, 'one', 'linear', authorName: 'Bob', replier: $replier);
    $byOutsider = app(FollowUpTaskFactory::class)->create($root->fresh(), 'two', 'linear', authorName: 'Outside');

    expect($byReplier->author_user_id ?? $byReplier->started_by_user_id)->toBe($replier->id)
        ->and($byOutsider->author_user_id ?? $byOutsider->started_by_user_id)->toBe($starter->id);
});

it('does not make a co-owner who replies in Slack the requester', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $requester = User::factory()->create();
    $coOwner = User::factory()->create(['slack_user_id' => 'U_CO']);
    $root = YakTask::factory()->success()->create(['source' => 'slack', 'pr_url' => 'https://github.com/acme/web/pull/9', 'branch_name' => 'yak/x', 'started_by_user_id' => $requester->id]);

    $child = app(FollowUpTaskFactory::class)->create($root, 'tweak', 'slack', authorName: $coOwner->name, replier: $coOwner);

    expect(app(TaskRequester::class)->for($child)?->id)->toBe($requester->id)->and($child->author_user_id)->toBe($coOwner->id);
});

it('credits a later dashboard message to its sender, not the head task channel', function () {
    $bob = User::factory()->create(['name' => 'Bob Builder']);
    $root = YakTask::factory()->success()->create(['source' => 'slack', 'author_name' => 'Alice Slack']);
    $head = YakTask::factory()->create(['source' => 'slack', 'parent_task_id' => $root->id, 'thread_id' => $root->thread_id, 'author_name' => 'Eve Reply']);
    messageFor($head);
    messageFor($head, ['driver_user_id' => $bob->id]);

    $messages = ThreadMessagesData::for(Thread::query()->findOrFail($root->thread_id));

    expect($messages[0])->toMatchArray(['authorName' => 'Eve Reply', 'isReply' => true])
        ->and($messages[1])->toMatchArray(['authorName' => 'Bob Builder', 'isReply' => false, 'via' => null]);
});

it('pins the full via object of a Linear-sourced first message', function () {
    $task = YakTask::factory()->create(['source' => 'linear', 'external_id' => 'LINEAR-ENG-12', 'external_url' => 'https://linear.app/acme/issue/ENG-12']);
    messageFor($task);

    expect(ThreadMessagesData::for(Thread::query()->findOrFail($task->thread_id))[0]['via'])
        ->toBe(['key' => 'linear', 'label' => 'Linear', 'reference' => 'ENG-12', 'url' => 'https://linear.app/acme/issue/ENG-12']);
});

it('stores the driver on the prompt message of a turn', function () {
    [$thread, $task] = threadWithTask();
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'kill');
    $run = app(ThreadTurns::class)->start($task, 'Rename the helper', $driver = User::factory()->create(), null);

    $message = ThreadTurnMessage::query()->where('task_run_id', $run->id)->sole();
    expect($message->author_user_id)->toBe($driver->id)
        ->and($message->author_name)->toBe($driver->name)
        ->and($message->source)->toBe('thread')
        ->and(app(ThreadParticipants::class)->positionOf($thread, $driver))->toBe(1);
});

it('keeps the user id of a queued message when a turn drains it', function () {
    [$thread, $task] = threadWithTask();
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'kill');
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $queued = PendingSteeringMessage::queueFor($task, 'Also cover the edge case', 'thread', authorName: $priya->name, authorUserId: $priya->id);

    $run = app(ThreadTurns::class)->startRequest($task, $queued->id);

    $steer = ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', 'steer')->sole();
    expect($steer->author_user_id)->toBe($priya->id)
        ->and($steer->author_name)->toBe('Priya Nair')
        ->and(app(ThreadParticipants::class)->positionOf($thread, $priya))->toBe(1);
});

it('keeps the user id of a steer delivered to a running turn', function () {
    [$thread, $run] = runningTurnFor();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    fakeTurnCollaborators()['commands']->shouldReceive('steer')->once();
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $message = PendingSteeringMessage::query()->create([
        'root_task_id' => $thread->tasks()->oldest()->firstOrFail()->id,
        'text' => 'Use the staging bucket', 'source' => 'thread', 'mode' => 'steer', 'author_name' => $jonas->name,
        'author_user_id' => $jonas->id, 'uuid' => (string) Str::uuid(),
    ]);

    expect(app(SteeringDelivery::class)->deliver($thread, $message))->toBeTrue();

    $row = ThreadTurnMessage::query()->where('task_run_id', $run->id)->sole();
    expect($row->author_user_id)->toBe($jonas->id)
        ->and(app(ThreadParticipants::class)->positionOf($thread, $jonas))->toBe(1);
});

it('stores the person who answered a question from Claude', function () {
    [$thread, , , $owner] = threadWithRunningTurn();
    $sam = User::factory()->create(['name' => 'Sam Example']);
    questionLineFor($thread, [widthQuestion()]);

    $head = YakTask::query()->where('thread_id', $thread->id)->firstOrFail();
    app(ClarificationAnswerSubmitter::class)->submit($head, ['q1' => ['choices' => ['Desktop'], 'other' => null]], null, $sam->name, 'dashboard', $sam);

    $row = ThreadTurnMessage::query()->whereNotNull('answered_questions')->sole();
    expect($row->author_user_id)->toBe($sam->id)
        ->and($row->author_name)->toBe('Sam Example')
        ->and(app(ThreadParticipants::class)->positionOf($thread, $sam))->toBe(1);
});

it('keeps the stored name and no user id for a sender without a Yak account', function () {
    [$thread, $task] = threadWithTask();
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'kill');
    $queued = PendingSteeringMessage::queueFor($task, 'Please also fix the footer', 'linear', authorName: 'Sam Example');

    $run = app(ThreadTurns::class)->startRequest($task, $queued->id);

    $steer = ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', 'steer')->sole();
    expect($steer->author_name)->toBe('Sam Example')
        ->and($steer->author_user_id)->toBeNull()
        ->and($thread->participants()->count())->toBe(0);
});

it('backfills authors from the run driver and the drained send key, and is safe to run again', function () {
    $driver = User::factory()->create();
    $sender = User::factory()->create();
    $run = TaskRun::factory()->create(['driver_user_id' => $driver->id]);
    $prompt = ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => 'prompt', 'text' => 'Rename it', 'uuid' => (string) Str::uuid()]);
    $steer = ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => 'steer', 'uuid' => (string) Str::uuid()]);
    $other = ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => 'steer', 'uuid' => (string) Str::uuid()]);
    DB::table('drained_send_keys')->insert(['root_task_id' => 1, 'send_key' => (string) Str::uuid(), 'author_user_id' => $sender->id, 'message_uuid' => $steer->uuid, 'created_at' => now()]);

    (new BackfillThreadTurnMessageAuthors)->run();
    (new BackfillThreadTurnMessageAuthors)->run();

    expect($prompt->refresh()->author_user_id)->toBe($driver->id)
        ->and($steer->refresh()->author_user_id)->toBe($sender->id)
        ->and($other->refresh()->author_user_id)->toBeNull();
});

function failingParticipants(): void
{
    app()->instance(ThreadParticipants::class, new class extends ThreadParticipants
    {
        public function record(Thread $thread, ?User $user, ?CarbonInterface $at = null): void
        {
            throw new RuntimeException('Lock wait timeout');
        }
    });
}

it('answering a parked question still resumes the task when recording the participant fails', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $task = YakTask::factory()->withClarificationQuestions()->create(['source' => 'linear', 'mode' => TaskMode::Fix]);
    failingParticipants();

    $submitted = app(ClarificationAnswerSubmitter::class)->submit($task, ['scope' => ['choices' => ['Small'], 'other' => null]], null, 'Sam Example', 'dashboard', User::factory()->create());

    expect($submitted)->toBeTrue();
    Queue::assertPushed(RunYakJob::class);
});

it('an answer through the thread message path still succeeds when recording the participant fails', function () {
    [$thread, , , $owner] = threadWithRunningTurn();
    questionLineFor($thread, [widthQuestion()]);
    failingParticipants();

    $result = app(ThreadMessageSender::class)->send($thread, User::factory()->create(), new ThreadMessageInput('Desktop', null, null, null, MessageDelivery::Steer, null));

    expect($result->status)->toBe('sent');
});

it('records the person who replies to a live question through the message path', function () {
    [$thread] = threadWithRunningTurn();
    questionLineFor($thread, [widthQuestion()]);
    $priya = User::factory()->create(['name' => 'Priya Nair']);

    app(ThreadMessageSender::class)->send($thread, $priya, new ThreadMessageInput('Desktop', null, null, null, MessageDelivery::Steer, null));

    expect(ThreadTurnMessage::query()->whereNotNull('answered_questions')->sole()->author_user_id)->toBe($priya->id)
        ->and(app(ThreadParticipants::class)->positionOf($thread, $priya))->toBe(1);
});

it('records the person who cancels, decides or replies to a live question', function (string $path) {
    [$thread] = threadWithRunningTurn();
    questionLineFor($thread, [widthQuestion(), colourQuestion()]);
    $head = YakTask::query()->where('thread_id', $thread->id)->firstOrFail();
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $submitter = app(ClarificationAnswerSubmitter::class);

    match ($path) {
        'cancel' => $submitter->cancel($head, $jonas->name, 'dashboard', $jonas),
        'decide' => $submitter->decide($head, $jonas->name, 'dashboard', $jonas),
        'reply' => $submitter->submitReply($head, 'Both, please', $jonas->name, 'dashboard', $jonas),
    };

    expect(ThreadTurnMessage::query()->where('author_user_id', $jonas->id)->count())->toBe(1)
        ->and(app(ThreadParticipants::class)->positionOf($thread, $jonas))->toBe(1);
})->with(['cancel', 'decide', 'reply']);

it('leaves a continuation prompt and a prompt without text unauthored when backfilling', function () {
    $driver = User::factory()->create();
    $run = TaskRun::factory()->create(['driver_user_id' => $driver->id]);
    $make = fn (?string $text) => ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => 'prompt', 'text' => $text, 'uuid' => (string) Str::uuid()]);
    [$withText, $nullText, $emptyText] = [$make('Rename it'), $make(null), $make('')];

    (new BackfillThreadTurnMessageAuthors)->run();

    expect($withText->refresh()->author_user_id)->toBe($driver->id)
        ->and($nullText->refresh()->author_user_id)->toBeNull()
        ->and($emptyText->refresh()->author_user_id)->toBeNull();
});

it('gives a message row its author with an avatar and a colour', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Fix it']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund', 'avatar_url' => 'https://example.com/jonas.png']);
    app(ThreadParticipants::class)->record($thread, $jonas);
    app(ThreadParticipants::class)->record($thread, User::factory()->create());
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => 'Fix it', 'author_user_id' => $jonas->id, 'author_name' => 'Jonas Lund']);

    $message = ThreadMessagesData::for($thread->refresh())[0];

    expect($message['author']['name'])->toBe('Jonas Lund')
        ->and($message['author']['avatarUrl'])->toBe('https://example.com/jonas.png')
        ->and($message['author']['colour'])->toBeInt();
});

it('names the person who answered Claude on another person\'s task, with that person\'s picture', function () {
    $thread = Thread::factory()->create(['shared_work_started_at' => now()->subHour()]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Fix it']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $priya = User::factory()->create(['name' => 'Priya Nair', 'avatar_url' => 'https://example.com/priya.png']);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'driver_user_id' => $jonas->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => 'Use blue', 'author_user_id' => $priya->id, 'author_name' => 'Priya Nair']);

    $message = ThreadMessagesData::for($thread)[0];

    expect($message['author']['name'])->toBe('Priya Nair')->and($message['author']['avatarUrl'])->toBe('https://example.com/priya.png');
});

it('shows the picture but no colour for the person in a thread with one person', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Fix it']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund', 'avatar_url' => 'https://example.com/jonas.png']);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => 'Fix it', 'author_user_id' => $jonas->id, 'author_name' => 'Jonas Lund']);

    $message = ThreadMessagesData::for($thread)[0];

    expect($message['author']['id'])->toBe($jonas->id)->and($message['author']['name'])->toBe('Jonas Lund')->and($message['author']['avatarUrl'])->toBe('https://example.com/jonas.png')->and($message['author']['colour'])->toBeNull();
});

it('shows the picture on the pending first message of a thread with one person', function () {
    $jonas = User::factory()->create(['name' => 'Jonas Lund', 'avatar_url' => 'https://example.com/jonas.png']);
    $thread = Thread::factory()->create();
    YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Fix it', 'author_user_id' => $jonas->id, 'author_name' => 'Jonas Lund']);

    $message = ThreadMessagesData::for($thread)[0];

    expect($message['id'])->toBe('initial-message')
        ->and($message['author']['id'])->toBe($jonas->id)
        ->and($message['author']['avatarUrl'])->toBe('https://example.com/jonas.png')
        ->and($message['author']['colour'])->toBeNull();
});

it('falls back to the stored name on the author when the user was deleted', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Fix it']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => 'Fix it', 'author_user_id' => $jonas->id, 'author_name' => 'Jonas Lund']);
    $jonas->delete();

    $message = ThreadMessagesData::for($thread)[0];

    expect($message['author']['id'])->toBeNull()
        ->and($message['author']['name'])->toBe('Jonas Lund');
});
