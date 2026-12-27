<?php

use App\DataTransferObjects\TurnSpeaker;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\ConnectionAccess;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSource;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Events\ThreadEventBroadcast;
use App\Http\Resources\ThreadMessagesData;
use App\Jobs\RunYakJob;
use App\Jobs\Threads\ResolveExistingWorkJob;
use App\Jobs\Threads\StartSeparateThreadJob;
use App\Mcp\YakToolCatalog;
use App\Models\Artifact;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadEvent;
use App\Models\ThreadSecret;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Prompts\PlanningRules;
use App\Services\CoOwner\OutsideText;
use App\Services\Threads\ActionVia;
use App\Services\Threads\Repos\ThreadsAwaitingRepository;
use App\Services\Threads\Secrets\ThreadSecrets;
use App\Services\Threads\ThreadStarter;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnOrigin;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/** A thread whose running turn a message with this source and author started. */
function threadAsking(User $person, array $attributes = [], string $source = 'thread', string $repo = 'acme/widgets'): Thread
{
    $thread = Thread::factory()->create(['repo' => $repo, 'title' => 'Fix the login bug', 'owner_user_id' => $person->id, 'created_by_user_id' => $person->id, 'visibility' => ThreadVisibility::Team, ...$attributes]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $repo, 'started_by_user_id' => $person->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Start a separate thread for the export', 'source' => $source, 'author_user_id' => $person->id, 'author_name' => $person->name]);

    return $thread;
}

function startSeparate(Thread $from, array $arguments = [], string $callId = 'call-1'): YakToolResult
{
    return app(YakToolRouter::class)->handle($from->fresh(), new YakToolCall($callId, 'create_thread', ['repo' => $from->repo, 'description' => "Speed up the CSV export\n\nIt takes a minute.", ...$arguments]));
}

function separateFrom(Thread $from): ?Thread
{
    return Thread::query()->withoutGlobalScopes()->whereKeyNot($from->id)->first();
}

/** What the card of the thread shows this person. */
function separateCard(Thread $from, User $viewer): array
{
    return app(ActionVia::class)->forViewer('separate_thread', ThreadEvent::query()->where('thread_id', $from->id)->where('type', 'separate_thread')->latest('sequence')->firstOrFail()->payload, $viewer);
}

beforeEach(function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/widgets']);
    Repository::factory()->create(['slug' => 'acme/docs']);
    $this->person = User::factory()->create(['name' => 'Jane Cooper', 'default_thread_visibility' => ThreadVisibility::Team]);
    ClaudeAccount::factory()->default()->create(['validated_at' => now(), 'owner_user_id' => $this->person->id]);
});

it('starts a thread of its own when a person asks, and leaves a card', function () {
    $from = threadAsking($this->person);

    $result = startSeparate($from, ['repo' => 'acme/docs']);
    $thread = separateFrom($from);

    expect($result->isError)->toBeFalse($result->content)
        ->and($result->content)->toContain($thread->public_id, 'nothing comes back here')
        ->and($thread->parent_thread_id)->toBeNull()
        ->and($thread->holds_text_of_another_thread)->toBeTrue()
        ->and($thread->repo)->toBe('acme/docs')
        ->and($thread->source)->toBe(ThreadSource::Dashboard)
        ->and($thread->owner_user_id)->toBe($this->person->id)
        ->and(separateCard($from, $this->person))->toMatchArray(['state' => 'started', 'files' => 0, 'missing' => []])
        ->and(separateCard($from, $this->person)['thread'])->toBe(['id' => $thread->public_id, 'title' => 'Speed up the CSV export', 'repo' => 'acme/docs', 'visibility' => 'team', 'isWaitingForRepository' => false]);
    Queue::assertPushed(RunYakJob::class, 1);
});

it('starts one thread when the same call arrives twice', function () {
    $from = threadAsking($this->person);

    expect(startSeparate($from)->content)->toBe(startSeparate($from)->content)
        ->and(Thread::query()->count())->toBe(2);
});

it('refuses in a turn that no person wrote', function (string $source) {
    $from = threadAsking($this->person, source: $source);

    $result = startSeparate($from);

    expect($result->isError)->toBeTrue()->and(separateFrom($from))->toBeNull();
})->with(['stack', 'agent', 'automation', 'ci']);

it('marks the first turn as text of Claude for the person, never as words of the person', function () {
    $from = threadAsking($this->person);
    startSeparate($from);
    $thread = separateFrom($from);
    $task = $thread->tasks()->sole();
    fakeTurnCollaborators()['commands']->shouldIgnoreMissing();
    fakeSettingsBaselineGitHub();

    $before = ThreadMessagesData::for($thread, $this->person);
    $run = app(ThreadTurns::class)->start($task, 'Speed up the export', $this->person, null, TaskRunKind::Initial, speaker: TurnSpeaker::forTask($task));

    expect($run->prompt)->toContain('message from an agent in another thread, sent for Jane Cooper')
        ->and(TurnOrigin::for($thread)->isPerson())->toBeFalse()
        ->and($before[0]['startedFrom'])->toBe(['threadId' => $from->public_id, 'title' => 'Fix the login bug'])
        ->and(ThreadMessagesData::for($thread, $this->person)[0]['startedFrom'])->toBe(['threadId' => $from->public_id, 'title' => 'Fix the login bug'])
        // So the new thread cannot start another one by itself.
        ->and(startSeparate($thread, callId: 'call-2')->isError)->toBeTrue();
});

it('keeps a thread that a private thread starts private, and names neither to a teammate', function () {
    $teammate = User::factory()->create();
    $from = threadAsking($this->person, ['visibility' => ThreadVisibility::Private]);
    startSeparate($from);
    $thread = separateFrom($from);

    expect($thread->visibility)->toBe(ThreadVisibility::Private)
        ->and($thread->publish_acknowledged_at)->toBeNull()
        ->and(separateCard($from, $teammate))->toMatchArray(['files' => 0, 'missing' => [], 'thread' => null])
        ->and(ThreadMessagesData::for($thread, $teammate)[0]['startedFrom'])->toBe(['threadId' => null, 'title' => null]);
});

it('sends no title over the channel of the thread', function () {
    Event::fake([ThreadEventBroadcast::class]);
    startSeparate(threadAsking($this->person));

    $broadcast = Event::dispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $event): bool => $event->type === 'separate_thread')->sole()[0];

    expect($broadcast->broadcastWith())->toBe(['sequence' => $broadcast->sequence, 'pointer' => true]);
});

it('carries the limits of a sensitive connection along', function () {
    $from = threadAsking($this->person, ['visibility' => ThreadVisibility::Private]);
    ThreadConnectionUse::query()->create(['root_thread_id' => $from->id, 'connection_id' => Connection::factory()->create(['is_sensitive' => true])->id]);

    $result = startSeparate($from);

    expect($result->isError)->toBeFalse($result->content)
        ->and(separateFrom($from)->visibility)->toBe(ThreadVisibility::Private)
        ->and(ThreadConnectionUse::query()->where('root_thread_id', separateFrom($from)->id)->exists())->toBeTrue();
});

it('stays in the repository of a public thread', function () {
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    $from = threadAsking($this->person, repo: 'acme/open');

    expect(startSeparate($from, ['repo' => 'acme/docs'])->content)->toContain('only in acme/open')
        ->and(startSeparate($from, ['repositories' => [['repo' => 'acme/docs', 'role' => 'context']]])->content)->toContain('only in acme/open')
        ->and(separateFrom($from))->toBeNull();

    $result = startSeparate($from);

    expect($result->isError)->toBeFalse($result->content)->and(separateFrom($from)->hasPublicRepoLimits())->toBeTrue();
});

it('does not list the repositories and accounts of the person in a thread that others read', function () {
    $from = threadAsking($this->person);

    expect(startSeparate($from, ['repo' => 'acme/nope'])->content)->not->toContain('acme/docs')
        ->and(startSeparate($from, ['claude_account' => 'nope'])->content)->not->toContain('Pick one of');
});

it('says on the card that the thread waits for its repository', function () {
    Repository::query()->where('slug', 'acme/docs')->update(['setup_status' => 'running']);
    $from = threadAsking($this->person);
    startSeparate($from, ['repo' => 'acme/docs']);

    expect(separateFrom($from)->blocked_reason)->toBe(ThreadBlockReason::WaitingForRepository)
        ->and(separateCard($from, $this->person)['thread']['isWaitingForRepository'])->toBeTrue();
});

it('copies the named files before the first turn, and names the ones that could not come along', function () {
    Storage::fake('artifacts');
    $from = threadAsking($this->person);
    Storage::disk('artifacts')->put('shared/plan.md', '# Plan');
    Artifact::factory()->shared('plan.md')->create(['yak_task_id' => $from->tasks()->sole()->id]);

    startSeparate($from, ['files' => ['plan.md', 'sample.csv']]);
    $thread = separateFrom($from);

    expect(separateCard($from, $this->person)['state'])->toBe('starting');
    Queue::assertNotPushed(RunYakJob::class);

    app()->call([Queue::pushed(StartSeparateThreadJob::class)->sole(), 'handle']);

    $task = $thread->tasks()->sole();
    expect(separateCard($from, $this->person))->toMatchArray(['state' => 'started', 'files' => 1, 'missing' => ['sample.csv (not in the shared folder)']])
        ->and($task->attachments()->pluck('original_name')->all())->toBe(['plan.md'])
        ->and($task->description)->toContain('sample.csv (not in the shared folder)');
    Queue::assertPushed(RunYakJob::class, 1);
});

it('takes no key that Claude can see into a thread that does not know it', function () {
    Storage::fake('artifacts');
    $from = threadAsking($this->person);
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $from->id, 'value' => 'hunter/222!']);
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $from->id, 'variable' => 'OTHER_KEY', 'value' => 'hunter-222']);
    Storage::disk('artifacts')->put('shared/plan.md', '# Plan');
    Storage::disk('artifacts')->put('shared/setup.json', '{"password":"hunter\\/222!"}');
    Artifact::factory()->shared('plan.md')->create(['yak_task_id' => $from->tasks()->sole()->id]);
    Artifact::factory()->shared('setup.json')->create(['yak_task_id' => $from->tasks()->sole()->id]);

    $refused = startSeparate($from, ['description' => 'Sign in with hunter/222!']);
    expect($refused->isError)->toBeTrue()
        ->and($refused->content)->toContain('a key that a person shared')->not->toContain('hunter')
        ->and(separateFrom($from))->toBeNull();

    expect(startSeparate($from, ['files' => ['hunter-222.md', 'plan.md']], 'call-3')->isError)->toBeTrue('a name of a file can hold a key too');

    Storage::disk('artifacts')->put('shared/all.zip', "PK\x03\x04packed\x00");
    Artifact::factory()->shared('all.zip')->create(['yak_task_id' => $from->tasks()->sole()->id]);
    startSeparate($from, ['files' => ['plan.md', 'setup.json', 'all.zip']], 'call-2');
    app()->call([Queue::pushed(StartSeparateThreadJob::class)->sole(), 'handle']);

    expect(separateFrom($from)->tasks()->sole()->attachments()->pluck('original_name')->all())->toBe(['plan.md'])
        ->and(separateCard($from, $this->person)['missing'])->toBe(['setup.json (holds a key that a person shared with this thread)', 'all.zip (neither text nor a picture, so Yak cannot check it for the keys of this thread)']);
});

it('takes along only files that it can check from a thread with a key that Claude can see', function (string $content, bool $isCopied) {
    $from = threadAsking($this->person);
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $from->id]);

    expect(app(ThreadSecrets::class)->mayHideUnknownKey($content, $from, null))->toBe(! $isCopied);
})->with([
    'text' => ["# Plan\nÜber alles", true],
    'an empty file' => ['', true],
    'a picture' => [fn () => (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), true],
    'a picture with a zip behind it' => [fn () => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==') . "PK\x03\x04packedPK\x05\x06", false],
    'a zip' => ["PK\x03\x04packed\x00", false],
    'a RAR archive' => ["Rar!\x1a\x07\x01\x00", false],
    'a PDF' => ["%PDF-1.7\n%\xe2\xe3\xcf\xd3\n", false],
    'a PDF behind an empty line' => ["\n%PDF-1.7\n1 0 obj", false],
    'bytes that look like an old kind of picture' => ["\x00\x00\x10\x10" . str_repeat("\xff", 40), false],
    'text about a PDF' => ['The file starts with %PDF.', true],
    'a PDF of plain signs' => ["%PDF-1.7\n1 0 obj", false],
]);

it('copies a packed file from a thread without a key that Claude can see', function () {
    Storage::fake('artifacts');
    $from = threadAsking($this->person);
    ThreadSecret::factory()->create(['root_thread_id' => $from->id]);
    Storage::disk('artifacts')->put('shared/all.zip', "PK\x03\x04packed");
    Artifact::factory()->shared('all.zip')->create(['yak_task_id' => $from->tasks()->sole()->id]);

    startSeparate($from, ['files' => ['all.zip']]);
    app()->call([Queue::pushed(StartSeparateThreadJob::class)->sole(), 'handle']);

    expect(separateCard($from, $this->person))->toMatchArray(['files' => 1, 'missing' => []]);
});

it('starts the thread without its files when copying them fails', function () {
    $from = threadAsking($this->person);
    startSeparate($from, ['files' => ['plan.md']]);

    Queue::pushed(StartSeparateThreadJob::class)->sole()->failed(new RuntimeException('disk full'));

    expect(separateCard($from, $this->person))->toMatchArray(['state' => 'started', 'files' => 0, 'missing' => ['plan.md (could not be copied)']]);
    Queue::assertPushed(RunYakJob::class, 1);
});

it('continues a branch after the files are copied', function () {
    $from = threadAsking($this->person);
    startSeparate($from, ['files' => ['plan.md'], 'branch' => 'feature/export']);
    Queue::assertNotPushed(ResolveExistingWorkJob::class);

    app()->call([Queue::pushed(StartSeparateThreadJob::class)->sole(), 'handle']);

    Queue::assertPushed(ResolveExistingWorkJob::class, fn (ResolveExistingWorkJob $job): bool => $job->branch === 'feature/export');
    Queue::assertNotPushed(RunYakJob::class);
});

it('starts nothing and leaves no card when there is no Claude account', function () {
    ClaudeAccount::query()->delete();
    $from = threadAsking($this->person);

    expect(startSeparate($from)->content)->toContain('No usable Claude account')
        ->and(separateFrom($from))->toBeNull()
        ->and(ThreadEvent::query()->where('type', 'separate_thread')->exists())->toBeFalse();
});

it('queues nothing before the tool call is committed', function (array $arguments, string $jobClass) {
    $from = threadAsking($this->person);

    DB::transaction(function () use ($from, $arguments, $jobClass): void {
        startSeparate($from, $arguments);

        Queue::assertNotPushed($jobClass);
    });

    Queue::assertPushed($jobClass, 1);
})->with([
    'no files' => [[], RunYakJob::class],
    'files' => [['files' => ['plan.md']], StartSeparateThreadJob::class],
    'a branch' => [['branch' => 'feature/export'], ResolveExistingWorkJob::class],
]);

it('refuses a team thread from a private thread', function () {
    $from = threadAsking($this->person, ['visibility' => ThreadVisibility::Private]);

    expect(startSeparate($from, ['visibility' => 'team'])->content)->toContain('is private too')
        ->and(separateFrom($from))->toBeNull();
});

it('keeps the outside text that started the first thread, also over a second separate thread', function () {
    $from = threadAsking($this->person);
    $outsideText = app(OutsideText::class);
    startSeparate($from);
    $plain = separateFrom($from);
    YakTask::query()->where('thread_id', $from->id)->update(['source' => 'sentry']);
    startSeparate($from, callId: 'call-2');
    $second = Thread::query()->latest('id')->firstOrFail();
    $run = TaskRun::factory()->create(['yak_task_id' => $second->tasks()->sole()->id, 'thread_id' => $second->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'source' => 'thread', 'author_user_id' => $this->person->id]);
    startSeparate($second, callId: 'call-3');
    $third = Thread::query()->latest('id')->firstOrFail();

    expect($outsideText->started($plain))->toBeFalse()
        ->and($outsideText->started($second))->toBeTrue()
        ->and($third->is($second))->toBeFalse()
        ->and($outsideText->started($third))->toBeTrue();
});

it('is not started by the reaper while it waits for its repository', function (array $arguments) {
    Repository::query()->where('slug', 'acme/docs')->update(['setup_status' => 'running']);
    $from = threadAsking($this->person);
    startSeparate($from, ['repo' => 'acme/docs', ...$arguments]);
    Queue::pushed(StartSeparateThreadJob::class)->each(fn (StartSeparateThreadJob $job) => app()->call([$job, 'handle']));

    $this->travel(11)->minutes();
    $this->artisan('yak:reap-lost-pending')->assertSuccessful();

    expect(separateFrom($from)->tasks()->sole()->dispatched_at)->toBeNull();
    Queue::assertNotPushed(RunYakJob::class);
})->with(['no files' => [[]], 'files' => [['files' => ['plan.md']]]]);

it('is started by the reaper when its start was lost', function (array $arguments) {
    $from = threadAsking($this->person);
    // The worker stops after the commit: neither the launch nor the job that copies the files runs.
    $this->instance(ThreadStarter::class, Mockery::mock(app(ThreadStarter::class))->makePartial()->shouldReceive('launch')->andReturnNull()->getMock());
    startSeparate($from, $arguments);
    app()->forgetInstance(ThreadStarter::class);

    $this->artisan('yak:reap-lost-pending')->assertSuccessful();
    Queue::assertNotPushed(RunYakJob::class);

    $this->travel(11)->minutes();
    $this->artisan('yak:reap-lost-pending')->assertSuccessful();

    Queue::assertPushed(RunYakJob::class, 1);
})->with(['no files' => [[]], 'files' => [['files' => ['plan.md']]]]);

it('does not start a thread that was closed or already runs before its files are copied', function (Closure $change) {
    $from = threadAsking($this->person);
    startSeparate($from, ['files' => ['plan.md']]);
    $change(separateFrom($from));

    app()->call([Queue::pushed(StartSeparateThreadJob::class)->sole(), 'handle']);

    Queue::assertNotPushed(RunYakJob::class);
    expect(separateFrom($from)->tasks()->sole()->description)->not->toContain('plan.md');
})->with([
    'closed' => [fn (Thread $thread) => $thread->update(['status' => ThreadStatus::Closed])],
    'already running' => [fn (Thread $thread) => TaskRun::factory()->create(['yak_task_id' => $thread->tasks()->sole()->id, 'thread_id' => $thread->id])],
]);

it('still continues the branch or pull request when the copy of the files was lost', function (array $arguments, ?int $pullRequest, ?string $branch) {
    $from = threadAsking($this->person);
    startSeparate($from, ['files' => ['plan.md'], ...$arguments]);

    foreach (range(1, 2) as $sweep) {
        $this->travel(11)->minutes();
        $this->artisan('yak:reap-lost-pending')->assertSuccessful();
    }

    Queue::assertPushed(ResolveExistingWorkJob::class, 1);
    Queue::assertPushed(ResolveExistingWorkJob::class, fn (ResolveExistingWorkJob $job): bool => $job->pullRequest === $pullRequest && $job->branch === $branch);
    Queue::assertNotPushed(RunYakJob::class);
    expect(separateFrom($from)->tasks()->sole()->dispatched_at)->toBeNull()
        ->and(separateCard($from, $this->person))->toMatchArray(['state' => 'started', 'missing' => ['plan.md (could not be copied)']])
        ->not->toHaveKeys(['pullRequest', 'branch']);
})->with([
    'branch' => [['branch' => 'feature/export'], null, 'feature/export'],
    'pull request' => [['pull_request' => 42], 42, null],
]);

it('never runs the request of a thread that was closed before its files are copied', function (bool $isJobLost) {
    $from = threadAsking($this->person);
    startSeparate($from, ['files' => ['plan.md']]);
    separateFrom($from)->update(['status' => ThreadStatus::Closed]);

    if (! $isJobLost) {
        app()->call([Queue::pushed(StartSeparateThreadJob::class)->sole(), 'handle']);
    }

    foreach (range(1, 2) as $sweep) {
        $this->travel(11)->minutes();
        $this->artisan('yak:reap-lost-pending')->assertSuccessful();
    }

    Queue::assertNotPushed(RunYakJob::class);
    expect(separateFrom($from)->tasks()->sole()->status)->toBe(TaskStatus::Cancelled);
})->with(['the copy ran' => [false], 'the copy was lost' => [true]]);

it('never runs the request of a thread that was closed while its files are copied', function (array $arguments) {
    Storage::fake('artifacts');
    $from = threadAsking($this->person);
    Storage::disk('artifacts')->put('shared/plan.md', '# Plan');
    Artifact::factory()->shared('plan.md')->create(['yak_task_id' => $from->tasks()->sole()->id]);
    startSeparate($from, ['files' => ['plan.md'], ...$arguments]);
    TaskAttachment::created(fn () => Thread::query()->whereKey(separateFrom($from)->id)->update(['status' => ThreadStatus::Closed]));

    app()->call([Queue::pushed(StartSeparateThreadJob::class)->sole(), 'handle']);
    $this->travel(11)->minutes();
    $this->artisan('yak:reap-lost-pending')->assertSuccessful();

    $task = separateFrom($from)->tasks()->sole();
    expect($task->attachments()->count())->toBe(1)
        ->and($task->dispatched_at)->toBeNull();
    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertNotPushed(ResolveExistingWorkJob::class);
})->with(['a plain start' => [[]], 'a start on a branch' => [['branch' => 'feature/export']]]);

it('applies a sensitive connection that the turn read after it asked for the thread', function (ConnectionAccess $access, int $files, ThreadVisibility $visibility) {
    Storage::fake('artifacts');
    User::factory()->create();
    $from = threadAsking($this->person);
    Storage::disk('artifacts')->put('shared/plan.md', '# Plan');
    Artifact::factory()->shared('plan.md')->create(['yak_task_id' => $from->tasks()->sole()->id]);
    startSeparate($from, ['files' => ['plan.md']]);
    ThreadConnectionUse::query()->create(['root_thread_id' => $from->id, 'connection_id' => Connection::factory()->create(['is_sensitive' => true, 'access' => $access])->id]);

    app()->call([Queue::pushed(StartSeparateThreadJob::class)->sole(), 'handle']);

    $thread = separateFrom($from);
    expect($thread->visibility)->toBe($visibility)
        ->and($thread->tasks()->sole()->attachments()->count())->toBe($files)
        ->and(separateCard($from, $this->person))->toMatchArray(['state' => 'started', 'files' => $files, 'missing' => $files === 1 ? [] : ['plan.md (this thread read a sensitive connection)']]);
    Queue::assertPushed(RunYakJob::class, 1);
})->with([
    'everyone may use it: the new thread becomes private' => [ConnectionAccess::Everyone, 1, ThreadVisibility::Private],
    'a reader may not use it: the file stays behind' => [ConnectionAccess::Chosen, 0, ThreadVisibility::Team],
]);

it('shows on the card and in the request that the reaper started the thread without its files', function () {
    Storage::fake('artifacts');
    $from = threadAsking($this->person);
    Storage::disk('artifacts')->put('shared/plan.md', '# Plan');
    Artifact::factory()->shared('plan.md')->create(['yak_task_id' => $from->tasks()->sole()->id]);
    startSeparate($from, ['files' => ['plan.md']]);
    $lateJob = Queue::pushed(StartSeparateThreadJob::class)->sole();

    $this->travel(11)->minutes();
    $this->artisan('yak:reap-lost-pending')->assertSuccessful();

    $card = separateCard($from, $this->person);
    expect($card)->toMatchArray(['state' => 'started', 'files' => 0, 'missing' => ['plan.md (could not be copied)']])
        ->and($card)->not->toHaveKey('names')
        ->and(separateFrom($from)->tasks()->sole()->description)->toContain('plan.md (could not be copied)');

    app()->call([$lateJob, 'handle']);

    // The file is there to copy, but the request already says that it did not come along.
    expect(separateFrom($from)->tasks()->sole()->attachments()->count())->toBe(0)
        ->and(separateCard($from, $this->person))->toBe($card);
    Queue::assertPushed(RunYakJob::class, 1);
});

it('sends the card again when the setup of the repository ends', function (string $status) {
    $repository = Repository::query()->where('slug', 'acme/docs')->firstOrFail();
    $repository->update(['setup_status' => 'running']);
    $from = threadAsking($this->person);
    startSeparate($from, ['repo' => 'acme/docs']);
    $cards = fn (): int => ThreadEvent::query()->where('thread_id', $from->id)->where('type', 'separate_thread')->count();

    expect($cards())->toBe(1);
    $repository->forceFill(['setup_status' => $status]);
    app(ThreadsAwaitingRepository::class)->repositoryStatusChanged($repository);

    expect($cards())->toBe(2)
        ->and(separateCard($from, $this->person)['thread']['isWaitingForRepository'])->toBeFalse();
})->with(['ready', 'failed']);

it('starts a thread for a person who asked in another channel', function (string $source) {
    $from = threadAsking($this->person, source: $source);

    $result = startSeparate($from);

    expect($result->isError)->toBeFalse($result->content)->and(separateFrom($from)?->owner_user_id)->toBe($this->person->id);
})->with(['slack', 'linear', 'github', 'email']);

it('checks the sensitive connections also when the copy stopped halfway', function () {
    Storage::fake('artifacts');
    User::factory()->create();
    $from = threadAsking($this->person);
    startSeparate($from, ['files' => ['plan.md', 'sample.csv']]);
    $task = separateFrom($from)->tasks()->sole();
    TaskAttachment::storeContent('plan.md', '# Plan', 'text/markdown', ['yak_task_id' => $task->id]);
    ThreadConnectionUse::query()->create(['root_thread_id' => $from->id, 'connection_id' => Connection::factory()->create(['is_sensitive' => true, 'access' => ConnectionAccess::Chosen])->id]);

    Queue::pushed(StartSeparateThreadJob::class)->sole()->failed(new RuntimeException('timeout'));

    expect($task->attachments()->count())->toBe(0)
        ->and(separateCard($from, $this->person))->toMatchArray(['state' => 'started', 'files' => 0]);
    Queue::assertPushed(RunYakJob::class, 1);
});

it('keeps a file that a person sent in the new thread when the copies may not come along', function () {
    Storage::fake('artifacts');
    User::factory()->create();
    $from = threadAsking($this->person);
    startSeparate($from, ['files' => ['plan.md']]);
    $thread = separateFrom($from);
    $task = $thread->tasks()->sole();
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);
    $message = ThreadTurnMessage::factory()->create(['task_run_id' => $run->id]);
    TaskAttachment::storeContent('plan.md', '# Plan', 'text/markdown', ['yak_task_id' => $task->id]);
    TaskAttachment::storeContent('notes.txt', 'Notes', 'text/plain', ['yak_task_id' => $task->id, 'thread_turn_message_id' => $message->id]);
    ThreadConnectionUse::query()->create(['root_thread_id' => $from->id, 'connection_id' => Connection::factory()->create(['is_sensitive' => true, 'access' => ConnectionAccess::Chosen])->id]);

    Queue::pushed(StartSeparateThreadJob::class)->sole()->failed(new RuntimeException('timeout'));

    expect($task->attachments()->pluck('original_name')->all())->toBe(['notes.txt']);
});

it('checks the sensitive connections also when the new thread was closed before the copy', function () {
    Storage::fake('artifacts');
    User::factory()->create();
    $from = threadAsking($this->person);
    Storage::disk('artifacts')->put('shared/plan.md', '# Plan');
    Artifact::factory()->shared('plan.md')->create(['yak_task_id' => $from->tasks()->sole()->id]);
    startSeparate($from, ['files' => ['plan.md']]);
    separateFrom($from)->update(['status' => ThreadStatus::Closed]);
    ThreadConnectionUse::query()->create(['root_thread_id' => $from->id, 'connection_id' => Connection::factory()->create(['is_sensitive' => true, 'access' => ConnectionAccess::Chosen])->id]);

    app()->call([Queue::pushed(StartSeparateThreadJob::class)->sole(), 'handle']);

    expect(separateFrom($from)->tasks()->sole()->attachments()->count())->toBe(0);
    Queue::assertNotPushed(RunYakJob::class);
});

it('gives the tool and its rule only to a main thread that works for people', function (array $attributes, bool $isOffered) {
    $thread = Thread::factory()->create($attributes);

    expect(in_array('create_thread', YakToolCatalog::hiddenFor($thread), true))->toBe(! $isOffered)
        ->and(str_contains(PlanningRules::text($thread), 'create_thread'))->toBe($isOffered);
})->with([
    'main thread' => [[], true],
    'idea' => [['is_idea' => true], false],
    'automation setup' => [['is_automation_setup' => true], false],
    'sub-thread' => [fn () => ['parent_thread_id' => ($parent = Thread::factory()->create())->id, 'root_thread_id' => $parent->id], false],
]);

it('tells Claude that a sub-thread is the default and to ask when in doubt', function () {
    expect(PlanningRules::text(Thread::factory()->create()))
        ->toContain('use a sub-thread, unless their words say that they want a separate one')
        ->toContain('When you are in doubt, ask before you start either')
        ->toContain('No, start a separate thread', 'Yes, start a sub-thread');
});
