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
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ActionVia;
use App\Services\Threads\Repos\ThreadsAwaitingRepository;
use App\Services\Threads\Secrets\ThreadSecrets;
use App\Services\Threads\ThreadStarter;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnOrigin;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/** A thread whose running turn a message with this source and author started. */
function separateAsking(User $person, array $attributes = [], string $source = 'thread', string $repo = 'acme/widgets'): Thread
{
    $thread = Thread::factory()->create(['repo' => $repo, 'title' => 'Fix the login bug', 'owner_user_id' => $person->id, 'created_by_user_id' => $person->id, 'visibility' => ThreadVisibility::Team, ...$attributes]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $repo, 'started_by_user_id' => $person->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Start a separate thread for the export', 'source' => $source, 'author_user_id' => $person->id, 'author_name' => $person->name]);

    return $thread;
}

function separateStart(Thread $from, array $arguments = [], string $callId = 'call-1'): YakToolResult
{
    return app(YakToolRouter::class)->handle($from->fresh(), new YakToolCall($callId, 'create_thread', ['repo' => $from->repo, 'description' => "Speed up the CSV export\n\nIt takes a minute.", ...$arguments]));
}

/** The separate thread that this thread started last, or null. */
function separateStartedBy(Thread $from): ?Thread
{
    $id = ThreadEvent::query()->where('thread_id', $from->id)->where('type', 'separate_thread')->latest('sequence')->first()?->payload['threadId'];

    return $id === null ? null : Thread::query()->withoutGlobalScopes()->findOrFail($id);
}

/** What the card of the thread shows this person. */
function separateCardFor(Thread $from, User $viewer): array
{
    return app(ActionVia::class)->forViewer('separate_thread', ThreadEvent::query()->where('thread_id', $from->id)->where('type', 'separate_thread')->latest('sequence')->firstOrFail()->payload, $viewer);
}

function separateSharedPlan(Thread $from): void
{
    Storage::disk('artifacts')->put('shared/plan.md', '# Plan');
    Artifact::factory()->shared('plan.md')->create(['yak_task_id' => $from->tasks()->sole()->id]);
}

function separateReadSensitive(Thread $from, ConnectionAccess $access = ConnectionAccess::Everyone): void
{
    ThreadConnectionUse::query()->create(['root_thread_id' => $from->id, 'connection_id' => Connection::factory()->create(['is_sensitive' => true, 'access' => $access])->id]);
}

function separateRunCopy(): void
{
    app()->call([Queue::pushed(StartSeparateThreadJob::class)->last(), 'handle']);
}

/** Two sweeps of the reaper, each after the time in which a queued start counts as lost. */
function separateReapTwice(): void
{
    foreach (range(1, 2) as $sweep) {
        test()->travel(11)->minutes();
        test()->artisan('yak:reap-lost-pending')->assertSuccessful();
    }
}

beforeEach(function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/widgets']);
    $this->person = User::factory()->create(['name' => 'Jane Cooper', 'default_thread_visibility' => ThreadVisibility::Team]);
    ClaudeAccount::factory()->default()->create(['validated_at' => now(), 'owner_user_id' => $this->person->id]);
});

it('starts one thread of its own when a person asks, with a card and a first turn that is not in their words', function () {
    Event::fake([ThreadEventBroadcast::class]);
    Repository::factory()->create(['slug' => 'acme/docs']);
    $from = separateAsking($this->person);

    $result = separateStart($from, ['repo' => 'acme/docs']);
    $again = separateStart($from, ['repo' => 'acme/docs']);
    $thread = separateStartedBy($from);

    expect($result->isError)->toBeFalse($result->content)
        ->and($again->content)->toBe($result->content)
        ->and(Thread::query()->count())->toBe(2)
        ->and($result->content)->toContain($thread->public_id, 'nothing comes back here')
        ->and($thread->parent_thread_id)->toBeNull()
        ->and($thread->holds_text_of_another_thread)->toBeTrue()
        ->and($thread->repo)->toBe('acme/docs')
        ->and($thread->source)->toBe(ThreadSource::Dashboard)
        ->and($thread->owner_user_id)->toBe($this->person->id)
        ->and(separateCardFor($from, $this->person))->toMatchArray(['state' => 'started', 'files' => 0, 'missing' => []])
        ->and(separateCardFor($from, $this->person)['thread'])->toBe(['id' => $thread->public_id, 'title' => 'Speed up the CSV export', 'repo' => 'acme/docs', 'visibility' => 'team', 'isWaitingForRepository' => false]);
    Queue::assertPushed(RunYakJob::class, 1);

    $broadcast = Event::dispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $event): bool => $event->type === 'separate_thread')->sole()[0];
    expect($broadcast->broadcastWith())->toBe(['sequence' => $broadcast->sequence, 'pointer' => true]);

    $task = $thread->tasks()->sole();
    fakeTurnCollaborators()['commands']->shouldIgnoreMissing();
    fakeSettingsBaselineGitHub();
    Http::fake(['api.github.com/repos/*/git/trees/*' => Http::response(['tree' => []])]);
    $startedFrom = ['threadId' => $from->public_id, 'title' => 'Fix the login bug'];

    expect(ThreadMessagesData::for($thread, $this->person)[0]['startedFrom'])->toBe($startedFrom);

    $run = app(ThreadTurns::class)->start($task, 'Speed up the export', $this->person, null, TaskRunKind::Initial, speaker: TurnSpeaker::forTask($task));

    expect($run->prompt)->toContain('message from an agent in another thread, sent for Jane Cooper')
        ->and(TurnOrigin::for($thread)->isPerson())->toBeFalse()
        ->and(ThreadMessagesData::for($thread, $this->person)[0]['startedFrom'])->toBe($startedFrom)
        // So the new thread cannot start another one by itself.
        ->and(separateStart($thread, callId: 'call-2')->isError)->toBeTrue()
        ->and(Thread::query()->count())->toBe(2);
});

it('starts a thread only for words of a person, from the thread or from another channel', function () {
    foreach (['stack', 'agent', 'automation', 'ci'] as $source) {
        $from = separateAsking($this->person, source: $source);
        $threads = Thread::query()->count();

        $result = separateStart($from);

        expect($result->isError)->toBeTrue($source)
            ->and(Thread::query()->count())->toBe($threads, $source)
            ->and(separateStartedBy($from))->toBeNull($source);
    }
    Queue::assertNotPushed(RunYakJob::class);

    foreach (['slack', 'linear', 'github', 'email'] as $source) {
        $from = separateAsking($this->person, source: $source);

        $result = separateStart($from);

        expect($result->isError)->toBeFalse("{$source}: {$result->content}")
            ->and(separateStartedBy($from)?->owner_user_id)->toBe($this->person->id, $source);
    }
});

it('keeps a thread that a private thread starts private, and names neither to a teammate', function () {
    $teammate = User::factory()->create();
    $from = separateAsking($this->person, ['visibility' => ThreadVisibility::Private]);

    expect(separateStart($from, ['visibility' => 'team'])->content)->toContain('is private too')
        ->and(Thread::query()->count())->toBe(1);

    separateStart($from);
    $thread = separateStartedBy($from);

    expect($thread->visibility)->toBe(ThreadVisibility::Private)
        ->and($thread->publish_acknowledged_at)->toBeNull()
        ->and(separateCardFor($from, $teammate))->toMatchArray(['files' => 0, 'missing' => [], 'thread' => null])
        ->and(ThreadMessagesData::for($thread, $teammate)[0]['startedFrom'])->toBe(['threadId' => null, 'title' => null]);
});

it('carries the limits of a sensitive connection along', function () {
    $from = separateAsking($this->person, ['visibility' => ThreadVisibility::Private]);
    separateReadSensitive($from);

    $result = separateStart($from);

    expect($result->isError)->toBeFalse($result->content)
        ->and(separateStartedBy($from)->visibility)->toBe(ThreadVisibility::Private)
        ->and(ThreadConnectionUse::query()->where('root_thread_id', separateStartedBy($from)->id)->exists())->toBeTrue();
});

it('starts a thread in another repository from a public one, with the access of that repository', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    Repository::factory()->public()->create(['slug' => 'acme/open']);

    foreach ([
        'private repository' => [['repo' => 'acme/docs'], 'acme/docs', false],
        'private repository as an extra' => [['repositories' => [['repo' => 'acme/docs', 'role' => 'changes']]], 'acme/docs', false],
        'same repository' => [[], 'acme/open', true],
    ] as $case => [$arguments, $repo, $isLimited]) {
        $from = separateAsking($this->person, repo: 'acme/open');

        $result = separateStart($from, $arguments);

        expect($result->isError)->toBeFalse("{$case}: {$result->content}")
            ->and(separateStartedBy($from)->repo)->toBe($repo, $case)
            ->and(separateStartedBy($from)->hasPublicRepoLimits())->toBe($isLimited, $case)
            ->and($from->fresh()->hasPublicRepoLimits())->toBeTrue($case);
    }
});

it('starts no private thread from a public one without a person, or in a repository that the person cannot open', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    $unasked = separateAsking($this->person, source: 'ci', repo: 'acme/open');
    $asked = separateAsking($this->person, repo: 'acme/open');

    expect(separateStart($unasked, ['repo' => 'acme/docs'])->content)->toContain('Only a person can ask');

    $this->mock(RepositoryPeople::class)->shouldReceive('canSee')->andReturnFalse();

    expect(separateStart($asked, ['repo' => 'acme/docs'])->content)->toContain('no active repository by that name')
        ->and(Thread::query()->withoutGlobalScopes()->count())->toBe(2);
});

it('leaves nothing behind when it refuses, and lists nothing of the person in a thread that others read', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    $from = separateAsking($this->person);

    expect(separateStart($from, ['repo' => 'acme/nope'])->content)->toContain('no active repository by that name')->not->toContain('acme/docs')
        ->and(separateStart($from, ['claude_account' => 'nope'])->content)->toContain('no Claude account by that name')->not->toContain('Pick one of');

    ClaudeAccount::query()->delete();

    expect(separateStart($from)->content)->toContain('No usable Claude account')
        ->and(Thread::query()->count())->toBe(1)
        ->and(ThreadEvent::query()->where('type', 'separate_thread')->exists())->toBeFalse();
});

it('waits for the setup of its repository, also past the reaper, and sends the card again when the setup ends', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/docs', 'setup_status' => 'running']);
    $plain = separateAsking($this->person);
    $withFiles = separateAsking($this->person);
    separateStart($plain, ['repo' => 'acme/docs']);
    separateStart($withFiles, ['repo' => 'acme/docs', 'files' => ['plan.md']]);
    separateRunCopy();

    test()->travel(11)->minutes();
    $this->artisan('yak:reap-lost-pending')->assertSuccessful();

    foreach (['no files' => $plain, 'files' => $withFiles] as $case => $from) {
        expect(separateStartedBy($from)->blocked_reason)->toBe(ThreadBlockReason::WaitingForRepository, $case)
            ->and(separateStartedBy($from)->tasks()->sole()->dispatched_at)->toBeNull($case)
            ->and(separateCardFor($from, $this->person)['thread']['isWaitingForRepository'])->toBeTrue($case);
    }
    Queue::assertNotPushed(RunYakJob::class);

    foreach (['ready', 'failed'] as $status) {
        $repository->update(['setup_status' => 'running']);
        $from = separateAsking($this->person);
        separateStart($from, ['repo' => 'acme/docs']);
        $cards = fn (): int => ThreadEvent::query()->where('thread_id', $from->id)->where('type', 'separate_thread')->count();

        expect($cards())->toBe(1, $status);
        $repository->forceFill(['setup_status' => $status]);
        app(ThreadsAwaitingRepository::class)->repositoryStatusChanged($repository);

        expect($cards())->toBe(2, $status)
            ->and(separateCardFor($from, $this->person)['thread']['isWaitingForRepository'])->toBeFalse($status);
    }
});

it('queues nothing before the tool call is committed', function () {
    foreach ([
        RunYakJob::class => [],
        StartSeparateThreadJob::class => ['files' => ['plan.md']],
        ResolveExistingWorkJob::class => ['branch' => 'feature/export'],
    ] as $jobClass => $arguments) {
        $from = separateAsking($this->person);

        DB::transaction(function () use ($from, $arguments, $jobClass): void {
            separateStart($from, $arguments);

            Queue::assertNotPushed($jobClass);
        });

        Queue::assertPushed($jobClass, 1);
    }
});

it('copies the named files before the first turn or the branch check, and starts also when the copy fails', function () {
    Storage::fake('artifacts');
    $from = separateAsking($this->person);
    separateSharedPlan($from);

    separateStart($from, ['files' => ['plan.md', 'sample.csv']]);

    expect(separateCardFor($from, $this->person)['state'])->toBe('starting');
    Queue::assertNotPushed(RunYakJob::class);

    separateRunCopy();

    $task = separateStartedBy($from)->tasks()->sole();
    expect(separateCardFor($from, $this->person))->toMatchArray(['state' => 'started', 'files' => 1, 'missing' => ['sample.csv (not in the shared folder)']])
        ->and($task->attachments()->pluck('original_name')->all())->toBe(['plan.md'])
        ->and($task->description)->toContain('sample.csv (not in the shared folder)');
    Queue::assertPushed(RunYakJob::class, 1);

    $onBranch = separateAsking($this->person);
    separateStart($onBranch, ['files' => ['plan.md'], 'branch' => 'feature/export']);
    Queue::assertNotPushed(ResolveExistingWorkJob::class);

    separateRunCopy();

    Queue::assertPushed(ResolveExistingWorkJob::class, fn (ResolveExistingWorkJob $job): bool => $job->branch === 'feature/export');
    Queue::assertPushed(RunYakJob::class, 1);

    $broken = separateAsking($this->person);
    separateStart($broken, ['files' => ['plan.md']]);

    Queue::pushed(StartSeparateThreadJob::class)->last()->failed(new RuntimeException('disk full'));

    expect(separateCardFor($broken, $this->person))->toMatchArray(['state' => 'started', 'files' => 0, 'missing' => ['plan.md (could not be copied)']]);
    Queue::assertPushed(RunYakJob::class, 2);
});

it('takes no key that Claude can see into a thread that does not know it', function () {
    Storage::fake('artifacts');
    $from = separateAsking($this->person);
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $from->id, 'value' => 'hunter/222!']);
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $from->id, 'variable' => 'OTHER_KEY', 'value' => 'hunter-222']);
    Storage::disk('artifacts')->put('shared/plan.md', '# Plan');
    Storage::disk('artifacts')->put('shared/setup.json', '{"password":"hunter\\/222!"}');
    Artifact::factory()->shared('plan.md')->create(['yak_task_id' => $from->tasks()->sole()->id]);
    Artifact::factory()->shared('setup.json')->create(['yak_task_id' => $from->tasks()->sole()->id]);

    $refused = separateStart($from, ['description' => 'Sign in with hunter/222!']);
    expect($refused->isError)->toBeTrue()
        ->and($refused->content)->toContain('a key that a person shared')->not->toContain('hunter')
        ->and(separateStartedBy($from))->toBeNull();

    expect(separateStart($from, ['files' => ['hunter-222.md', 'plan.md']], 'call-3')->isError)->toBeTrue('a name of a file can hold a key too');

    Storage::disk('artifacts')->put('shared/all.zip', "PK\x03\x04packed\x00");
    Artifact::factory()->shared('all.zip')->create(['yak_task_id' => $from->tasks()->sole()->id]);
    separateStart($from, ['files' => ['plan.md', 'setup.json', 'all.zip']], 'call-2');
    separateRunCopy();

    expect(separateStartedBy($from)->tasks()->sole()->attachments()->pluck('original_name')->all())->toBe(['plan.md'])
        ->and(separateCardFor($from, $this->person)['missing'])->toBe(['setup.json (holds a key that a person shared with this thread)', 'all.zip (neither text nor a picture, so Yak cannot check it for the keys of this thread)']);
});

it('takes along only files that it can check from a thread with a key that Claude can see', function (string $content, bool $isCopied) {
    $from = separateAsking($this->person);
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
    $from = separateAsking($this->person);
    ThreadSecret::factory()->create(['root_thread_id' => $from->id]);
    Storage::disk('artifacts')->put('shared/all.zip', "PK\x03\x04packed");
    Artifact::factory()->shared('all.zip')->create(['yak_task_id' => $from->tasks()->sole()->id]);

    separateStart($from, ['files' => ['all.zip']]);
    separateRunCopy();

    expect(separateCardFor($from, $this->person))->toMatchArray(['files' => 1, 'missing' => []]);
});

it('lets the reaper start a thread whose start was lost, without the files that were not copied', function () {
    Storage::fake('artifacts');
    $plain = separateAsking($this->person);
    // The worker stops after the commit: neither the launch nor the job that copies the files runs.
    $this->instance(ThreadStarter::class, Mockery::mock(app(ThreadStarter::class))->makePartial()->shouldReceive('launch')->andReturnNull()->getMock());
    separateStart($plain);
    app()->forgetInstance(ThreadStarter::class);
    $from = separateAsking($this->person);
    separateSharedPlan($from);
    separateStart($from, ['files' => ['plan.md']]);

    $this->artisan('yak:reap-lost-pending')->assertSuccessful();
    Queue::assertNotPushed(RunYakJob::class);

    $this->travel(11)->minutes();
    $this->artisan('yak:reap-lost-pending')->assertSuccessful();

    Queue::assertPushed(RunYakJob::class, 2);
    $card = separateCardFor($from, $this->person);
    expect($card)->toMatchArray(['state' => 'started', 'files' => 0, 'missing' => ['plan.md (could not be copied)']])
        ->not->toHaveKey('names')
        ->and(separateStartedBy($from)->tasks()->sole()->description)->toContain('plan.md (could not be copied)');

    separateRunCopy();

    // The file is there to copy, but the request already says that it did not come along.
    expect(separateStartedBy($from)->tasks()->sole()->attachments()->count())->toBe(0)
        ->and(separateCardFor($from, $this->person))->toBe($card);
    Queue::assertPushed(RunYakJob::class, 2);
});

it('still continues the branch or pull request when the copy of the files was lost', function () {
    $cases = [
        'branch' => [['branch' => 'feature/export'], null, 'feature/export'],
        'pull request' => [['pull_request' => 42], 42, null],
    ];
    $threads = [];
    foreach ($cases as $case => [$arguments]) {
        $threads[$case] = separateAsking($this->person);
        separateStart($threads[$case], ['files' => ['plan.md'], ...$arguments]);
    }

    separateReapTwice();

    Queue::assertPushed(ResolveExistingWorkJob::class, 2);
    Queue::assertNotPushed(RunYakJob::class);
    foreach ($cases as $case => [, $pullRequest, $branch]) {
        expect(Queue::pushed(ResolveExistingWorkJob::class, fn (ResolveExistingWorkJob $job): bool => $job->pullRequest === $pullRequest && $job->branch === $branch))->toHaveCount(1, $case)
            ->and(separateStartedBy($threads[$case])->tasks()->sole()->dispatched_at)->toBeNull($case)
            ->and(separateCardFor($threads[$case], $this->person))->toMatchArray(['state' => 'started', 'missing' => ['plan.md (could not be copied)']])
            ->not->toHaveKey('pullRequest')->not->toHaveKey('branch');
    }
});

it('does not start a thread that was closed or already runs before its files are copied', function () {
    $threads = [];
    foreach (['closed, the copy ran', 'closed, the copy was lost'] as $case) {
        $threads[$case] = separateAsking($this->person);
        separateStart($threads[$case], ['files' => ['plan.md']]);
        separateStartedBy($threads[$case])->update(['status' => ThreadStatus::Closed]);

        if ($case === 'closed, the copy ran') {
            separateRunCopy();
        }
    }

    separateReapTwice();

    foreach ($threads as $case => $from) {
        expect(separateStartedBy($from)->tasks()->sole()->status)->toBe(TaskStatus::Cancelled, $case)
            ->and(separateStartedBy($from)->tasks()->sole()->description)->not->toContain('plan.md');
    }

    $running = separateAsking($this->person);
    separateStart($running, ['files' => ['plan.md']]);
    $thread = separateStartedBy($running);
    TaskRun::factory()->create(['yak_task_id' => $thread->tasks()->sole()->id, 'thread_id' => $thread->id]);

    separateRunCopy();

    expect($thread->tasks()->sole()->description)->not->toContain('plan.md');
    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertNotPushed(ResolveExistingWorkJob::class);
});

it('never runs the request of a thread that was closed while its files are copied', function () {
    Storage::fake('artifacts');
    $closing = null;
    TaskAttachment::created(function () use (&$closing): void {
        Thread::query()->whereKey(separateStartedBy($closing)->id)->update(['status' => ThreadStatus::Closed]);
    });

    foreach (['a plain start' => [], 'a start on a branch' => ['branch' => 'feature/export']] as $case => $arguments) {
        $closing = separateAsking($this->person);
        separateSharedPlan($closing);
        separateStart($closing, ['files' => ['plan.md'], ...$arguments]);

        separateRunCopy();
        $this->travel(11)->minutes();
        $this->artisan('yak:reap-lost-pending')->assertSuccessful();

        $task = separateStartedBy($closing)->tasks()->sole();
        expect($task->attachments()->count())->toBe(1, $case)
            ->and($task->dispatched_at)->toBeNull($case);
    }
    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertNotPushed(ResolveExistingWorkJob::class);
});

it('applies a sensitive connection that the turn read after it asked for the thread', function () {
    Storage::fake('artifacts');
    User::factory()->create();

    foreach ([
        'everyone may use it: the new thread becomes private' => [ConnectionAccess::Everyone, false, 1, ThreadVisibility::Private],
        'a reader may not use it: the file stays behind' => [ConnectionAccess::Chosen, false, 0, ThreadVisibility::Team],
        'closed before the copy: the file stays behind' => [ConnectionAccess::Chosen, true, 0, ThreadVisibility::Team],
    ] as $case => [$access, $isClosed, $files, $visibility]) {
        $from = separateAsking($this->person);
        separateSharedPlan($from);
        separateStart($from, ['files' => ['plan.md']]);
        if ($isClosed) {
            separateStartedBy($from)->update(['status' => ThreadStatus::Closed]);
        }
        separateReadSensitive($from, $access);

        separateRunCopy();

        $thread = separateStartedBy($from);
        expect($thread->visibility)->toBe($visibility, $case)
            ->and($thread->tasks()->sole()->attachments()->count())->toBe($files, $case)
            ->and(separateCardFor($from, $this->person))->toMatchArray(['state' => 'started', 'files' => $files, 'missing' => $files === 1 ? [] : ['plan.md (this thread read a sensitive connection)']]);
    }
    // Not for the closed thread.
    Queue::assertPushed(RunYakJob::class, 2);
});

it('checks the sensitive connections also when the copy stopped halfway, and keeps a file that a person sent', function () {
    Storage::fake('artifacts');
    User::factory()->create();
    $from = separateAsking($this->person);
    separateStart($from, ['files' => ['plan.md', 'sample.csv']]);
    $task = separateStartedBy($from)->tasks()->sole();
    TaskAttachment::storeContent('plan.md', '# Plan', 'text/markdown', ['yak_task_id' => $task->id]);
    TaskAttachment::storeContent('notes.txt', 'Notes', 'text/plain', ['yak_task_id' => $task->id, 'thread_turn_message_id' => ThreadTurnMessage::factory()->create()->id]);
    separateReadSensitive($from, ConnectionAccess::Chosen);

    Queue::pushed(StartSeparateThreadJob::class)->sole()->failed(new RuntimeException('timeout'));

    expect($task->attachments()->pluck('original_name')->all())->toBe(['notes.txt'])
        ->and(separateCardFor($from, $this->person))->toMatchArray(['state' => 'started', 'files' => 0]);
    Queue::assertPushed(RunYakJob::class, 1);
});

it('keeps the outside text that started the first thread, also over a second separate thread', function () {
    $from = separateAsking($this->person);
    $outsideText = app(OutsideText::class);
    separateStart($from);
    $plain = separateStartedBy($from);
    YakTask::query()->where('thread_id', $from->id)->update(['source' => 'sentry']);
    separateStart($from, callId: 'call-2');
    $second = separateStartedBy($from);
    $run = TaskRun::factory()->create(['yak_task_id' => $second->tasks()->sole()->id, 'thread_id' => $second->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'source' => 'thread', 'author_user_id' => $this->person->id]);
    separateStart($second, callId: 'call-3');
    $third = separateStartedBy($second);

    expect($outsideText->started($plain))->toBeFalse()
        ->and($outsideText->started($second))->toBeTrue()
        ->and($third->is($second))->toBeFalse()
        ->and($outsideText->started($third))->toBeTrue();
});

it('gives the tool and its rule only to a main thread that works for people', function () {
    $main = Thread::factory()->create();

    foreach ([
        'main thread' => [$main, true],
        'idea' => [Thread::factory()->create(['is_idea' => true]), false],
        'automation setup' => [Thread::factory()->create(['is_automation_setup' => true]), false],
        'sub-thread' => [Thread::factory()->create(['parent_thread_id' => $main->id, 'root_thread_id' => $main->id]), false],
    ] as $case => [$thread, $isOffered]) {
        expect(in_array('create_thread', YakToolCatalog::hiddenFor($thread), true))->toBe(! $isOffered, $case)
            ->and(str_contains(PlanningRules::text($thread), 'create_thread'))->toBe($isOffered, $case);
    }

    expect(PlanningRules::text($main))
        ->toContain('use a sub-thread, unless their words say that they want a separate one')
        ->toContain('When you are in doubt, ask before you start either')
        ->toContain('No, start a separate thread', 'Yes, start a sub-thread')
        ->not->toContain('message a thread outside your stack');

    Repository::factory()->public()->create(['slug' => 'acme/open']);
    expect(PlanningRules::text(Thread::factory()->create(['repo' => 'acme/open'])->fresh()))->toContain("\n- You can message a thread outside your stack", 'ask the person for its link');
});
