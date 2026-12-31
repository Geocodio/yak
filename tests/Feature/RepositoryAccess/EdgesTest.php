<?php

use App\Channels\GitHub\AppService;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\GitHubVisibility;
use App\Enums\RepositoryMode;
use App\Enums\RepositoryPermission;
use App\Enums\RunnerState;
use App\Enums\TaskStatus;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadSource;
use App\Mcp\ThreadReadAccess;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\RepositoryPerson;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\AutomationVersions;
use App\Services\CoOwner\CoOwnerGate;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\CoOwner\OutsideText;
use App\Services\CoOwner\PushHold;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Tasks\TaskActions;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\RunnerRecovery;
use App\Services\Threads\SteeringDelivery;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadLiveQuestions;
use App\Services\Threads\ThreadSharing;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/*
 * The places where the rule meets something that is not a page: other threads that Claude reads, a turn that runs already,
 * work that Yak started by itself, and processes that run for days.
 */
beforeEach(function (): void {
    Queue::fake();
    config(['yak.co_owner_gate.default_mode' => 'enforce']);
    askGitHubWhoOpensRepositories();
    $this->jane = User::factory()->withGitHub(101, 'jane')->create(['name' => 'Jane Cooper']);
    $this->priya = User::factory()->withGitHub(102, 'priya')->create(['name' => 'Priya Shah']);
    $this->api = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $this->secret = Repository::factory()->create(['slug' => 'acme/secret', 'github_full_name' => 'acme/secret']);
    letOpen($this->api, RepositoryPermission::Write, $this->jane);
    letOpen($this->api, RepositoryPermission::Read, $this->priya);
    letOpen($this->secret, RepositoryPermission::Write, $this->jane);
});

function accessThreadIn(string $repo, array $attributes = []): Thread
{
    $thread = Thread::factory()->create(['repo' => $repo, ...$attributes]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $repo]);

    return $thread;
}

/** The person writes a message on the thread page; `$source` and `$runSource` make it a text that came another way. */
function accessWriteIn(Thread $thread, ?User $person, string $source = 'thread', ?string $runSource = null): void
{
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'source' => 'thread', 'author_user_id' => $person?->id, 'status' => TaskStatus::Running]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'source' => $runSource ?? 'thread']);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => 'prompt', 'state' => 'sent', 'text' => 'Go on.', 'source' => $source, 'author_user_id' => $person?->id]);
}

test('Claude reads another thread only when everybody who sees its own can open that repository', function () {
    $secret = accessThreadIn('acme/secret');
    $api = accessThreadIn('acme/api');
    $calling = accessThreadIn('acme/api');
    $callingSecret = accessThreadIn('acme/secret');

    expect(ThreadReadAccess::mayRead($this->priya, null, $secret))->toBeFalse()
        ->and(ThreadReadAccess::mayRead($this->jane, null, $secret))->toBeTrue()
        ->and(ThreadReadAccess::mayRead($this->jane, $calling, $secret))->toBeFalse()
        ->and(ThreadReadAccess::mayRead($this->jane, $callingSecret, $secret))->toBeTrue()
        ->and(ThreadReadAccess::mayRead($this->jane, $calling, $api))->toBeTrue()
        ->and(ThreadReadAccess::mayRead(null, $calling, $api))->toBeTrue()
        ->and(ThreadReadAccess::mayRead(null, $calling, $secret))->toBeFalse()
        ->and(ThreadReadAccess::mayRead(null, null, $api))->toBeFalse();
});

test('a message of somebody with only read access waits until the tokens are taken back', function () {
    $thread = accessThreadIn('acme/api', ['runner_state' => RunnerState::Busy, 'owner_user_id' => $this->jane->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'source' => 'dashboard', 'started_by_user_id' => $this->jane->id, 'status' => TaskStatus::Running]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'finished_at' => null, 'turn_state' => 'running']);
    $this->mock(ThreadCommands::class)->shouldReceive('steer')->andReturnNull();
    $message = fn (User $author): PendingSteeringMessage => PendingSteeringMessage::query()->create(['uuid' => (string) Str::uuid(), 'mode' => 'steer', 'root_task_id' => $task->id, 'author_user_id' => $author->id, 'source' => 'thread', 'text' => 'Push this.']);

    expect(app(SteeringDelivery::class)->deliver($thread, $message($this->priya)))->toBeFalse()
        ->and(app(SteeringDelivery::class)->deliver($thread, $message($this->jane)))->toBeTrue();
});

test('an answer of somebody with only read access goes to the next turn, which takes the tokens back', function (string $how) {
    $thread = accessThreadIn('acme/api', ['runner_state' => RunnerState::Busy, 'owner_user_id' => $this->jane->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'source' => 'dashboard', 'started_by_user_id' => $this->jane->id, 'status' => TaskStatus::Running]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'finished_at' => null, 'turn_state' => 'running']);
    $questions = [sampleQuestion('colour', ['Blue', 'Red']), ...($how === 'whatever you like' ? [sampleQuestion('size')] : [])];
    $ask = fn () => $task->recordClarificationRound($questions, '', ['live' => true, 'runner_question_id' => 'rq-1']);
    $commands = $this->mock(ThreadCommands::class);
    $commands->shouldReceive('answerQuestion');
    $commands->shouldReceive('declineQuestion')->withArgs(fn (Thread $of, string $id, string $message): bool => str_contains($message, 'replied instead of picking options'));
    $commands->shouldReceive('declineQuestion')->once()->withArgs(fn (Thread $of, string $id, string $message): bool => $id === 'rq-1' && $message === ThreadLiveQuestions::TIMEOUT_MESSAGE);
    $ask();

    expect($how === 'decide'
        ? app(ThreadLiveQuestions::class)->decide($task, 'Priya Shah', $this->priya)
        : app(ThreadLiveQuestions::class)->reply($task, $how, 'Priya Shah', $this->priya))->toBeTrue()
        ->and($task->fresh()->clarificationAnswersAwaitingResume()['answered_by_user_id'])->toBe($this->priya->id);

    ThreadTurnMessage::query()->delete();
    $ask();

    expect(app(ThreadLiveQuestions::class)->reply($task, 'Blue', 'Jane Cooper', $this->jane))->toBeTrue()
        ->and($task->fresh()->clarificationAnswersAwaitingResume())->toBeNull();
})->with(['Blue', 'decide', 'whatever you like']);

test('an answer that Claude gives from another thread waits like its messages do, when it can carry an outside text', function (string $via, bool $hasOutsideText, bool $isLeft) {
    $thread = accessThreadIn('acme/api', ['runner_state' => RunnerState::Busy, 'owner_user_id' => $this->jane->id, ...($hasOutsideText ? ['automation_run_id' => AutomationRun::factory()->create(['payload' => 'A text from outside'])->id] : [])]);
    $this->travel(1)->minutes();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'source' => 'dashboard', 'started_by_user_id' => $this->jane->id, 'status' => TaskStatus::Running]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'finished_at' => null, 'turn_state' => 'running']);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => 'prompt', 'state' => 'started', 'text' => 'Go on.', 'source' => 'thread', 'author_user_id' => $this->jane->id]);
    $commands = $this->mock(ThreadCommands::class);
    $commands->shouldReceive('answerQuestion', 'declineQuestion');
    $task->recordClarificationRound([sampleQuestion('colour', ['Blue', 'Red'])], '', ['live' => true, 'runner_question_id' => 'rq-1']);

    expect(app(ThreadLiveQuestions::class)->answer($task, ['colour' => ['choices' => [], 'other' => 'Push this.']], null, 'Jane Cooper', $this->jane, $via))->toBeTrue()
        ->and($task->fresh()->clarificationAnswersAwaitingResume() !== null)->toBe($isLeft);

    if ($isLeft) {
        $commands->shouldHaveReceived('declineQuestion')->withArgs(fn (Thread $of, string $id, string $message): bool => $message === ThreadLiveQuestions::TIMEOUT_MESSAGE);
        // The next turn gets its tokens by what it reads.
        expect(app(PushHold::class)->applies($thread))->toBeTrue();
    }
})->with([
    'from another thread, after an outside text' => ['agent', true, true],
    'from another thread, without one' => ['agent', false, false],
    'by the person here' => ['thread', true, false],
]);

test('work that Yak started is exempt from the gate only while nobody asked in its thread', function () {
    Http::fake();
    $thread = accessThreadIn('acme/api');
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'source' => 'sentry', 'author_user_id' => null, 'started_by_user_id' => null, 'branch_name' => 'yak/fix']);
    $this->mock(AppService::class)->shouldReceive('compareFilesOrFail')->andReturn([['filename' => 'src/a.php', 'status' => 'modified']]);
    app()->forgetInstance(CoOwnerGate::class);
    askGitHubWhoOpensRepositories();

    // An alert leaves the push to Yak, and then its pull request opens.
    expect(app(PushHold::class)->applies($thread))->toBeTrue()
        ->and(app(CoOwnerGate::class)->hold($task, $this->api))->toBeNull();

    $this->travel(1)->minutes();
    accessWriteIn($thread, $this->priya);

    expect(app(PushHold::class)->applies($thread))->toBeTrue()
        ->and(app(CoOwnerGate::class)->hold($task->fresh(), $this->api)?->hold_reasons)->toBe(['no_profile']);
});

test('an automation that an outside text started leaves pushes to Yak until a writer takes part', function (string $link) {
    $run = AutomationRun::factory()->create(['payload' => 'A text from outside']);
    $thread = accessThreadIn('acme/api');
    match ($link) {
        'run of the thread' => $thread->forceFill(['automation_run_id' => $run->id])->save(),
        'run that started it' => $thread->forceFill(['started_by_run_id' => $run->id])->save(),
        // The thread points at a newer run that has no text of its own.
        'earlier run' => [$run->forceFill(['thread_id' => $thread->id])->save(), $thread->forceFill(['automation_run_id' => AutomationRun::factory()->create(['payload' => null])->id])->save()],
    };
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'source' => 'automation', 'author_user_id' => null, 'started_by_user_id' => $this->jane->id]);

    expect(app(PushHold::class)->applies($thread))->toBeTrue();

    $this->travel(1)->minutes();
    accessWriteIn($thread, $this->jane);

    expect(app(PushHold::class)->applies($thread))->toBeFalse()->and(app(OutsideText::class)->started($thread))->toBeTrue();

    // The next outside text takes the direction back, and a thread that continues this one knows of it.
    $this->travel(1)->minutes();
    AutomationRun::factory()->create(['payload' => 'Another text', 'thread_id' => $thread->id]);
    $next = accessThreadIn('acme/api', ['continued_from_thread_id' => $thread->id]);

    expect(app(PushHold::class)->applies($thread))->toBeTrue()->and(app(OutsideText::class)->started($next))->toBeTrue();
})->with(['run of the thread', 'run that started it', 'earlier run']);

test('an outside text that reaches Claude after the message of a person directs the work', function () {
    $run = AutomationRun::factory()->create(['payload' => 'A text from outside']);
    $thread = accessThreadIn('acme/api', ['automation_run_id' => $run->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'source' => 'automation', 'started_by_user_id' => $this->jane->id]);
    $this->travel(1)->minutes();
    $waiting = PendingSteeringMessage::query()->create(['uuid' => (string) Str::uuid(), 'mode' => 'queue', 'root_task_id' => $task->id, 'source' => 'automation', 'text' => 'From outside', 'author_user_id' => $this->jane->id]);
    accessWriteIn($thread, $this->jane);

    expect(app(OutsideText::class)->directs($thread))->toBeTrue();

    // The queue hands it over: now it is the newest message that Claude read.
    $waiting->delete();
    expect(app(OutsideText::class)->directs($thread))->toBeFalse();
    accessWriteIn($thread, $this->jane, 'automation');
    expect(app(OutsideText::class)->directs($thread))->toBeTrue();
});

test('a text that Claude has read in the running turn does not wait any more', function () {
    $thread = accessThreadIn('acme/api', ['automation_run_id' => AutomationRun::factory()->create(['payload' => 'A text from outside'])->id]);
    $this->travel(1)->minutes();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'source' => 'dashboard', 'started_by_user_id' => $this->jane->id, 'status' => TaskStatus::Running]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);
    // The queue keeps a steered message until the turn ends.
    $steered = PendingSteeringMessage::query()->create(['uuid' => (string) Str::uuid(), 'mode' => 'steer', 'root_task_id' => $task->id, 'source' => 'stack', 'text' => 'A report']);
    $sent = ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => $steered->uuid, 'kind' => 'steer', 'state' => 'sent', 'text' => 'A report', 'source' => 'stack', 'pending_steering_message_id' => $steered->id]);
    accessWriteIn($thread, $this->jane);
    expect(app(OutsideText::class)->directs($thread))->toBeTrue();

    $sent->update(['state' => 'started']);

    expect(app(OutsideText::class)->directs($thread))->toBeFalse();
});

test('a report that can carry an outside text waits until the tokens are taken back', function (string $source, bool $isInAName) {
    $thread = accessThreadIn('acme/api', ['runner_state' => RunnerState::Busy, 'owner_user_id' => $this->jane->id, 'automation_run_id' => AutomationRun::factory()->create(['payload' => 'A text from outside'])->id]);
    $this->travel(1)->minutes();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'source' => 'dashboard', 'started_by_user_id' => $this->jane->id, 'status' => TaskStatus::Running]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'finished_at' => null, 'turn_state' => 'running']);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => 'prompt', 'state' => 'started', 'text' => 'Go on.', 'source' => 'thread', 'author_user_id' => $this->jane->id]);
    $this->mock(ThreadCommands::class)->shouldReceive('steer')->andReturnNull();
    $credentials = $this->mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('isCurrent')->andReturn(false, true);
    $report = PendingSteeringMessage::query()->create(['uuid' => (string) Str::uuid(), 'mode' => 'steer', 'root_task_id' => $task->id, 'source' => $source, 'text' => 'A report', 'author_user_id' => $isInAName ? $this->jane->id : null]);

    expect(app(SteeringDelivery::class)->deliver($thread, $report))->toBeFalse()
        ->and(app(SteeringDelivery::class)->deliver($thread, $report))->toBeTrue();
})->with(['a sub-thread' => ['stack', false], 'a sub-thread in the name of a person' => ['stack', true], 'Claude for a person' => ['agent', true]]);

test('a run that another automation caused carries what that one read, and one that nobody caused does not', function () {
    $directs = fn (int $depth): bool => app(OutsideText::class)->directs(accessThreadIn('acme/api', ['automation_run_id' => AutomationRun::factory()->create(['payload' => null, 'trigger_depth' => $depth])->id]));

    expect($directs(1))->toBeTrue()->and($directs(0))->toBeFalse();
});

test('a text that another thread passes on, or an alert that Yak wrote down, directs the work again', function () {
    $run = AutomationRun::factory()->create(['payload' => 'A text from outside']);
    $sources = [
        'a message between threads' => ['stack', null], 'a message that Claude sent' => ['agent', null], 'an alert' => ['sentry', 'sentry'],
        'the output of a check' => ['ci', 'thread'], 'a failed check' => ['system', 'ci-failure'], 'a flaky test' => ['system', 'flaky-test'],
        'a preview repair' => ['system', 'preview-repair'],
    ];

    foreach ($sources as $case => [$source, $runSource]) {
        $thread = accessThreadIn('acme/api', ['automation_run_id' => $run->id]);
        $this->travel(1)->minutes();
        accessWriteIn($thread, $this->jane);
        expect(app(OutsideText::class)->directs($thread))->toBeFalse($case);

        accessWriteIn($thread, $runSource === null ? $this->jane : null, $source, $runSource);
        expect(app(OutsideText::class)->directs($thread))->toBeTrue($case);
    }
});

test('a text that waits or arrives elsewhere in the family directs the work again', function (Closure $arrive) {
    $first = accessThreadIn('acme/api', ['automation_run_id' => AutomationRun::factory()->create(['payload' => 'A text from outside'])->id]);
    $firstTask = YakTask::factory()->create(['thread_id' => $first->id, 'repo' => 'acme/api', 'source' => 'dashboard', 'started_by_user_id' => $this->jane->id, 'status' => TaskStatus::Success]);
    $second = accessThreadIn('acme/api', ['continued_from_thread_id' => $first->id]);
    $thread = accessThreadIn('acme/api', ['continued_from_thread_id' => $second->id]);
    $this->travel(1)->minutes();
    accessWriteIn($thread, $this->jane);
    expect(app(OutsideText::class)->directs($thread))->toBeFalse();

    $arrive($this, $thread, $firstTask);

    expect(app(OutsideText::class)->directs($thread))->toBeTrue();
})->with([
    'a run in a sub-thread' => [fn ($test, Thread $thread) => accessWriteIn(Thread::factory()->child($thread)->create(['repo' => 'acme/api']), $test->jane, 'automation')],
    'a message that waits on the first thread' => [fn ($test, Thread $thread, YakTask $firstTask) => PendingSteeringMessage::query()->create(['uuid' => (string) Str::uuid(), 'mode' => 'queue', 'root_task_id' => $firstTask->id, 'source' => 'stack', 'text' => 'A report'])],
    'a check result that waits' => [fn ($test, Thread $thread, YakTask $firstTask) => PendingSteeringMessage::query()->create(['uuid' => (string) Str::uuid(), 'mode' => 'queue', 'root_task_id' => $firstTask->id, 'source' => 'ci', 'text' => 'The CI failed'])],
    'an alert that tries again' => [function ($test, Thread $thread): void {
        // Older than the message of the person, and not read by Claude yet.
        YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'source' => 'ci-failure', 'status' => TaskStatus::Retrying])->forceFill(['created_at' => now()->subHour()])->save();
    }],
]);

test('a note of Yak itself leaves the work with the person who took it up', function () {
    $thread = accessThreadIn('acme/api', ['automation_run_id' => AutomationRun::factory()->create(['payload' => 'A text from outside'])->id]);
    $this->travel(1)->minutes();
    accessWriteIn($thread, $this->jane);
    accessWriteIn($thread, null, 'system', 'thread');

    expect(app(OutsideText::class)->directs($thread))->toBeFalse();
});

test('a turn that goes on after its runner restarted leaves the work with the person who took it up', function () {
    $thread = accessThreadIn('acme/api', ['automation_run_id' => AutomationRun::factory()->create(['payload' => 'A text from outside'])->id]);
    $this->travel(1)->minutes();
    accessWriteIn($thread, $this->jane);
    $this->mock(ThreadCommands::class)->shouldReceive('turn');

    app(RunnerRecovery::class)->sendContinuation($thread, TaskRun::query()->where('thread_id', $thread->id)->sole());

    expect(app(OutsideText::class)->directs($thread))->toBeFalse();
});

test('a message in another sub-thread does not take the work up', function () {
    $thread = accessThreadIn('acme/api', ['automation_run_id' => AutomationRun::factory()->create(['payload' => 'A text from outside'])->id]);
    $first = Thread::factory()->child($thread)->create(['repo' => 'acme/api']);
    $second = Thread::factory()->child($thread)->create(['repo' => 'acme/api']);
    $this->travel(1)->minutes();
    accessWriteIn($first, $this->jane);

    expect(app(OutsideText::class)->directs($first))->toBeFalse()
        ->and(app(OutsideText::class)->directs($second))->toBeTrue()
        ->and(app(OutsideText::class)->directs($thread))->toBeTrue();
});

test('config files are held when an outside text started the work, also for people who can write', function (string $source) {
    $run = AutomationRun::factory()->create(['payload' => 'A text from outside']);
    $thread = accessThreadIn('acme/api', $source === 'automation' ? ['automation_run_id' => $run->id] : []);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'source' => $source, 'author_user_id' => null, 'started_by_user_id' => $source === 'automation' ? $this->jane->id : null, 'branch_name' => 'yak/fix']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'source' => 'thread', 'author_user_id' => $this->jane->id]);
    $this->mock(GitHubWriteAccess::class)->shouldReceive('hasWriteAccess')->andReturnTrue()->shouldReceive('check')->andReturn('write');
    $files = [['filename' => 'src/a.php', 'status' => 'modified']];
    $this->mock(AppService::class)->shouldReceive('compareFilesOrFail')->andReturnUsing(function () use (&$files): array {
        return $files;
    });

    expect(app(CoOwnerGate::class)->hold($task, $this->api))->toBeNull();

    $files = [['filename' => 'CLAUDE.md', 'status' => 'modified']];

    expect(app(CoOwnerGate::class)->hold($task->fresh(), $this->api)?->hold_reasons)->toBe(['floor']);
})->with(['sentry', 'automation']);

test('the thread of an automation works with the access of its maker', function () {
    $thread = accessThreadIn('acme/api', ['source' => ThreadSource::Automation]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'source' => 'automation', 'author_user_id' => null, 'started_by_user_id' => $this->jane->id]);

    expect(app(PushHold::class)->applies($thread))->toBeFalse()
        ->and(app(RepositoryAccess::class)->refusalForThread($thread, 'acme/secret'))->toBeNull();
});

test('the thread of an alert may bring in only what everyone who sees it can open', function () {
    letOpen(Repository::factory()->create(['slug' => 'acme/docs']), RepositoryPermission::Read, $this->jane, $this->priya);
    $thread = accessThreadIn('acme/api', ['source' => ThreadSource::Sentry]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'source' => 'sentry', 'author_user_id' => null, 'started_by_user_id' => null]);

    expect(app(RepositoryAccess::class)->refusalForThread($thread, 'ACME/Docs'))->toBeNull()
        ->and(app(RepositoryAccess::class)->refusalForThread($thread, 'ACME/Secret'))->toContain('Not everyone')
        ->and(app(RepositoryAccess::class)->openToEveryoneIn($thread, Repository::selectable()->get())->pluck('slug')->all())->toEqualCanonicalizing(['acme/api', 'acme/docs']);

    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'source' => 'thread', 'author_user_id' => $this->priya->id]);

    expect(app(RepositoryAccess::class)->refusalForThread($thread, 'ACME/Secret'))->toContain('Not everyone who asked');
});

test('a process that runs for days hears that somebody lost access', function () {
    $people = app(RepositoryPeople::class);
    expect($people->canSee($this->priya, $this->api))->toBeTrue();

    // Another process stored this, so nothing here was told.
    DB::table('repository_people')->where('github_id', 102)->delete();
    $this->travel(1)->minutes();

    expect($people->canSee($this->priya, $this->api))->toBeFalse();
});

test('an automation says that its maker cannot open the repository it names', function () {
    $automation = Automation::factory()->create(['created_by_user_id' => $this->priya->id, 'repository_mode' => RepositoryMode::List, 'repositories' => ['acme/secret'], 'is_active' => true]);

    $runs = app(AutomationRunner::class)->startFor($automation, AutomationRunReason::Time);

    expect($runs)->toHaveCount(1)
        ->and($runs[0]->state)->toBe(AutomationRunState::Skipped)
        ->and($runs[0]->headline)->toBe('The person it acts for cannot open the repository of this run on GitHub.');
});

test('a change of an automation keeps what it has for repositories that the editor cannot open', function () {
    $automation = Automation::factory()->create(['created_by_user_id' => $this->jane->id, 'repository_mode' => RepositoryMode::All, 'repository_notes' => ['acme/api' => 'Old', 'acme/secret' => 'Hidden note']]);

    app(AutomationVersions::class)->save($automation, ['repository_notes' => ['acme/api' => 'New']], $this->priya);

    expect($automation->fresh()->repository_notes)->toBe(['acme/api' => 'New', 'acme/secret' => 'Hidden note']);
});

test('the members of an internal repository are asked about once an hour, and at once for somebody new', function () {
    config(['yak.channels.github.installation_id' => 42]);
    $this->api->update(['github_visibility' => GitHubVisibility::Internal]);
    $answer = fn (int $id): array => ['user' => ['id' => $id, 'permissions' => ['pull' => true]]];
    $github = $this->mock(AppService::class);
    $github->shouldReceive('repositoryCollaborators')->andReturn([101 => RepositoryPermission::Write]);
    // The list of collaborators names her already.
    $github->shouldReceive('collaboratorPermission')->with(42, 'acme/api', 'jane')->never();
    $github->shouldReceive('collaboratorPermission')->with(42, 'acme/api', 'priya')->once()->andReturn($answer(102));
    $github->shouldReceive('collaboratorPermission')->with(42, 'acme/api', 'sam')->once()->andReturn($answer(103));
    askGitHubWhoOpensRepositories();

    app(RepositoryPeople::class)->sync($this->api->fresh());
    app(RepositoryPeople::class)->sync($this->api->fresh());
    expect(RepositoryPerson::query()->where('repository_id', $this->api->id)->pluck('github_id')->sort()->values()->all())->toBe([101, 102]);

    $sam = User::factory()->withGitHub(103, 'sam')->create();
    app(RepositoryPeople::class)->readFor($sam);

    expect(app(RepositoryPeople::class)->canSee($sam, $this->api))->toBeTrue();
});

test('somebody who is no longer a collaborator of an internal repository keeps no right to write', function () {
    config(['yak.channels.github.installation_id' => 42]);
    $this->api->update(['github_visibility' => GitHubVisibility::Internal]);
    $github = $this->mock(AppService::class);
    $github->shouldReceive('repositoryCollaborators')->andReturn([101 => RepositoryPermission::Write, 102 => RepositoryPermission::Write], [101 => RepositoryPermission::Write]);
    $github->shouldReceive('collaboratorPermission')->andReturnUsing(fn (int $installation, string $repository, string $login): array => ['user' => ['id' => $login === 'jane' ? 101 : 102, 'permissions' => ['pull' => true, 'push' => true]]]);
    askGitHubWhoOpensRepositories();

    app(RepositoryPeople::class)->sync($this->api->fresh());
    expect(app(RepositoryPeople::class)->permission($this->priya, $this->api))->toBe(RepositoryPermission::Write);

    app(RepositoryPeople::class)->sync($this->api->fresh());
    expect(app(RepositoryPeople::class)->permission($this->priya, $this->api))->toBe(RepositoryPermission::Read)
        ->and(app(RepositoryPeople::class)->permission($this->jane, $this->api))->toBe(RepositoryPermission::Write);
});

test('a failed read of the members of an internal repository changes nothing, and is tried again', function () {
    config(['yak.channels.github.installation_id' => 42]);
    $this->api->update(['github_visibility' => GitHubVisibility::Internal, 'people_read_at' => $readAt = now()->subHours(2)->startOfSecond()]);
    $github = $this->mock(AppService::class);
    $github->shouldReceive('repositoryCollaborators')->andReturn([101 => RepositoryPermission::Write]);
    $github->shouldReceive('collaboratorPermission')->andThrow(new RuntimeException('GitHub is away'));
    askGitHubWhoOpensRepositories();

    foreach ([1, 2] as $attempt) {
        expect(fn () => app(RepositoryPeople::class)->sync($this->api->fresh()))->toThrow(RuntimeException::class);
    }

    expect($this->api->fresh()->people_read_at->equalTo($readAt))->toBeTrue();
});

test('a repository that nobody can open any more is removed on the server', function () {
    YakTask::factory()->create(['repo' => 'acme/secret']);

    $this->artisan('yak:remove-repository', ['slug' => 'acme/api'])->assertSuccessful();
    $this->artisan('yak:remove-repository', ['slug' => 'acme/secret'])->assertSuccessful();
    $this->artisan('yak:remove-repository', ['slug' => 'acme/nothing'])->assertFailed();

    expect(Repository::query()->where('slug', 'acme/api')->exists())->toBeFalse()
        ->and($this->secret->refresh()->is_active)->toBeFalse();
});

test('sharing with somebody who cannot open the repository says so', function () {
    $thread = accessThreadIn('acme/secret', ['owner_user_id' => $this->jane->id]);

    expect(fn () => app(ThreadSharing::class)->apply($thread, $this->jane, ThreadShareMode::People, [$this->priya->id]))
        ->toThrow(ValidationException::class, 'Priya Shah cannot open the repository of this thread on GitHub');

    $people = $this->actingAs($this->jane)->getJson("/threads/{$thread->public_id}/share")->assertOk()->json('people');
    expect(array_column($people, 'name'))->toBe(['Jane Cooper']);
});

test('moving a thread answers a hidden repository like an unknown one', function () {
    $thread = accessThreadIn('acme/api', ['owner_user_id' => $this->priya->id]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'status' => TaskStatus::Failed, 'started_by_user_id' => $this->priya->id]);

    foreach (['acme/secret', 'acme/nothing'] as $repo) {
        $this->actingAs($this->priya)->post(route('threads.move', $thread), ['repo' => $repo])->assertSessionHas('error', 'Repository not found or inactive.');
    }
});

test('a move that cannot happen leaves the running turn alone', function () {
    $thread = accessThreadIn('acme/api', ['owner_user_id' => $this->priya->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'source' => 'dashboard', 'status' => TaskStatus::Running, 'started_by_user_id' => $this->priya->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'finished_at' => null, 'turn_state' => 'running']);
    $this->mock(ThreadTurns::class)->shouldNotReceive('stop');

    foreach (['acme/secret', 'acme/nothing'] as $repo) {
        expect(fn () => app(TaskActions::class)->reroute($task, $repo, $this->priya))->toThrow(ValidationException::class, 'Repository not found or inactive.');
    }
});

test('saving the people of a thread keeps the share of somebody who cannot open the repository now', function () {
    $sam = User::factory()->withGitHub(103, 'sam')->create();
    letOpen($this->secret, RepositoryPermission::Read, $sam);
    $thread = accessThreadIn('acme/secret', ['owner_user_id' => $this->jane->id, 'visibility' => 'private']);
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->priya->id]);
    $sharedWith = fn (): array => ThreadShare::query()->where('thread_id', $thread->id)->pluck('user_id')->all();

    app(ThreadSharing::class)->apply($thread, $this->jane, ThreadShareMode::People, [$sam->id]);
    expect($sharedWith())->toEqualCanonicalizing([$this->priya->id, $sam->id]);

    app(ThreadSharing::class)->apply($thread, $this->jane, ThreadShareMode::OnlyMe);
    expect($sharedWith())->toBe([]);
});
