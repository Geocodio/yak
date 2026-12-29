<?php

use App\Ai\Agents\ReviewFeedbackTriage;
use App\Channels\GitHub\AppService;
use App\DataTransferObjects\ResolvedAccount;
use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\RunnerState;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Jobs\RetryYakJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Jobs\TriageReviewJob;
use App\Models\ClaudeAccount;
use App\Models\GitHubInstallationToken;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadComments;
use App\Services\Threads\ThreadLiveQuestions;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadShell;
use App\Services\Threads\ThreadStarter;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';
require_once __DIR__ . '/../../Support/LiveQuestionHelpers.php';

/**
 * The text of the newest turn the fake runner received, and the stored prompt row of the newest run.
 *
 * @param  array<string, mixed>  $context
 * @return array{text: string, message: ThreadTurnMessage}
 */
function startedTurn(array $context): array
{
    $turns = array_values(array_filter($context['sent'], fn (array $sent): bool => $sent['command'] === 'turn'));
    $run = TaskRun::query()->where('thread_id', $context['thread']->id)->latest('id')->firstOrFail();

    return ['text' => (string) end($turns)['text'], 'message' => ThreadTurnMessage::query()->where('task_run_id', $run->id)->firstOrFail()];
}

/**
 * A follow-up task of the context's head, run on the context's thread.
 *
 * @param  array<string, mixed>  $context
 * @param  class-string  $job
 */
function runOnContextThread(array $context, YakTask $task, string $job = RunFollowUpJob::class): void
{
    YakTask::query()->whereKey($task->id)->update(['thread_id' => $context['thread']->id, 'repo' => 'test-repo']);
    (new $job($task->refresh()))->handle();
}

beforeEach(function () {
    Queue::fake();
    $this->priya = User::factory()->create(['name' => 'Priya Nair']);
});

it('names an outside Slack replier as an unverified speaker, not the thread\'s starter', function () {
    $context = pendingRunYak(['source' => 'slack', 'started_by_user_id' => $this->priya->id, 'author_user_id' => null, 'author_name' => 'Jonas Lund']);

    (new RunYakJob($context['task']))->handle();

    $turn = startedTurn($context);
    expect($turn['text'])->toContain('[Yak: request from Jonas Lund, a name from Slack that Yak has not verified]')
        ->not->toContain('Priya Nair')
        ->and($turn['message']->author_user_id)->toBeNull()
        ->and($turn['message']->author_name)->toBe('Jonas Lund')
        ->and($turn['message']->source)->toBe('slack');
});

it('names an outside Linear commenter as an unverified speaker', function () {
    $context = pendingRunYak(['source' => 'linear', 'started_by_user_id' => $this->priya->id, 'author_user_id' => null, 'author_name' => 'Sam Example']);

    (new RunYakJob($context['task']))->handle();

    $turn = startedTurn($context);
    expect($turn['text'])->toContain('[Yak: request from Sam Example, a name from Linear that Yak has not verified]')
        ->and($turn['message']->author_user_id)->toBeNull()
        ->and($turn['message']->source)->toBe('linear');
});

it('names a GitHub reviewer with no Yak account as an unverified speaker', function () {
    useGitHubAppKey();
    config()->set('yak.channels.github.installation_id', 4242);
    GitHubInstallationToken::create(['installation_id' => 4242, 'token' => 'test-token', 'expires_at' => now()->addHour()]);
    ReviewFeedbackTriage::fake(['none']);
    Http::fake([...settingsBaselineGitHubFakes(), ...installationFakes(['contents' => 'write', 'metadata' => 'read', 'issues' => 'write'], ['acme/widgets'], 4242, withTokens: true), 'api.github.com/*' => Http::response([], 200)]);
    $context = pendingRunYak(['source' => 'github', 'started_by_user_id' => $this->priya->id, 'branch_name' => 'yak/CSV-1', 'session_id' => 'sess', 'pr_url' => 'https://github.com/acme/web/pull/9', 'pr_number' => 9]);
    YakTask::query()->whereKey($context['task']->id)->update(['repo' => 'acme/web', 'status' => TaskStatus::Success->value]);
    Repository::factory()->create(['slug' => 'acme/web', 'path' => '/home/yak/repos/web', 'default_branch' => 'main']);

    (new TriageReviewJob($context['task']->id, 500, 9, 'changes_requested', 'The retry loop is wrong.', 'reviewer-without-account'))->handle(app(AppService::class));

    $child = YakTask::query()->where('parent_task_id', $context['task']->id)->firstOrFail();
    runOnContextThread($context, $child);

    $turn = startedTurn($context);
    expect($turn['text'])->toContain('[Yak: request from reviewer-without-account, a name from GitHub that Yak has not verified]')
        ->and($turn['message']->author_user_id)->toBeNull()
        ->and($turn['message']->author_name)->toBe('reviewer-without-account')
        ->and($turn['message']->source)->toBe('github');
});

it('names the Yak user when the replier has one', function () {
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $context = pendingRunYak(['source' => 'slack', 'started_by_user_id' => $this->priya->id, 'author_user_id' => $jonas->id, 'author_name' => 'jonas']);

    (new RunYakJob($context['task']))->handle();

    $turn = startedTurn($context);
    expect($turn['text'])->toContain('[Yak: request from Jonas Lund]')
        ->and($turn['message']->author_user_id)->toBe($jonas->id)
        ->and($turn['message']->author_name)->toBe('Jonas Lund');
});

it('names the starter for a task started in Yak', function () {
    $context = pendingRunYak(['source' => 'dashboard', 'started_by_user_id' => $this->priya->id, 'author_user_id' => null, 'author_name' => 'Priya Nair']);

    (new RunYakJob($context['task']))->handle();

    $turn = startedTurn($context);
    expect($turn['text'])->toContain('[Yak: request from Priya Nair]')
        ->and($turn['message']->author_user_id)->toBe($this->priya->id)
        ->and($turn['message']->source)->toBe('thread');
});

it('a thread started in Yak names its starter as verified', function () {
    $fakes = fakeTurnCollaborators();
    $sent = [];
    $fakes['commands']->shouldReceive('startRunner');
    $fakes['commands']->shouldReceive('turn')->andReturnUsing(function ($thread, $uuid, $text) use (&$sent) {
        $sent[] = ['command' => 'turn', 'text' => $text];
    });
    $fakes['resolver']->shouldReceive('forNewThread')->andReturn(new ResolvedAccount(ClaudeAccount::factory()->create(), 'sonnet'));
    Repository::factory()->create(['slug' => 'acme/widgets', 'path' => '/home/yak/repos/widgets', 'default_branch' => 'main']);
    app()->bind(ThreadShell::class, fn () => new FakeSandboxManager);
    useGitHubAppKey();
    GitHubInstallationToken::create(['installation_id' => (int) config('yak.channels.github.installation_id'), 'token' => 'test-token', 'expires_at' => now()->addHour()]);
    Http::fake(settingsBaselineGitHubFakes());

    $thread = app(ThreadStarter::class)->start($this->priya, 'acme/widgets', TaskMode::Fix, 'Fix the CSV export', null, null);
    Thread::query()->whereKey($thread->id)->update(['sandbox_state' => 'running']);
    (new RunYakJob(YakTask::query()->where('thread_id', $thread->id)->sole()))->handle();

    $turn = startedTurn(['sent' => $sent, 'thread' => $thread]);
    expect(strtok($turn['text'], "\n"))->toBe('[Yak: request from Priya Nair]')
        ->and($turn['message']->author_user_id)->toBe($this->priya->id)
        ->and($turn['message']->author_name)->toBe('Priya Nair')
        ->and($turn['message']->source)->toBe('thread');
});

it('names the person who answered a parked question', function () {
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $context = pendingRunYak(['source' => 'dashboard', 'started_by_user_id' => $this->priya->id, 'author_user_id' => $this->priya->id]);
    $context['task']->recordClarificationRound([], 'Which database?');
    $context['task']->recordClarificationAnswers([], 'Use the replica.', 'Jonas Lund', $jonas->id);

    (new RunYakJob($context['task']->refresh()))->handle();

    $turn = startedTurn($context);
    expect($turn['text'])->toContain('[Yak: request from Jonas Lund]')->not->toContain('Priya Nair')
        ->and($turn['message']->author_user_id)->toBe($jonas->id);
});

it('takes the comments of everybody along when a teammate answers a parked question', function () {
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $context = pendingRunYak(['source' => 'dashboard', 'started_by_user_id' => $this->priya->id, 'author_user_id' => $this->priya->id]);
    $context['task']->recordClarificationRound([], 'Which database?');
    app(ThreadComments::class)->add($context['thread'], $this->priya, 'The replica is slow today');
    $context['task']->recordClarificationAnswers([], 'Use the replica.', 'Jonas Lund', $jonas->id);

    (new RunYakJob($context['task']->refresh()))->handle();

    expect(startedTurn($context)['text'])->toContain('The replica is slow today');
});

it('keeps the speaker on a retry', function () {
    $context = pendingRunYak(['source' => 'slack', 'started_by_user_id' => $this->priya->id, 'author_user_id' => null, 'author_name' => 'Jonas Lund']);
    (new RunYakJob($context['task']))->handle();
    $firstRunId = TaskRun::query()->where('thread_id', $context['thread']->id)->latest('id')->value('id');

    TaskRun::query()->where('thread_id', $context['thread']->id)->update(['turn_state' => TurnState::Failed->value]);
    Thread::query()->whereKey($context['thread']->id)->update(['lock_holder' => 'none', 'lock_turn_id' => null]);
    YakTask::query()->whereKey($context['task']->id)->update(['status' => TaskStatus::Retrying->value]);
    (new RetryYakJob($context['task']->refresh()))->handle();

    $retry = startedTurn($context);
    expect(TaskRun::query()->where('thread_id', $context['thread']->id)->latest('id')->value('id'))->toBeGreaterThan($firstRunId);
    expect($retry['text'])->toContain('[Yak: request from Jonas Lund, a name from Slack that Yak has not verified]')
        ->and($retry['message']->author_name)->toBe('Jonas Lund')
        ->and($retry['message']->author_user_id)->toBeNull();
});

it('puts no person on a task whose source is Yak itself', function () {
    $context = pendingRunYak(['source' => 'ci', 'started_by_user_id' => $this->priya->id, 'author_user_id' => null, 'author_name' => null]);

    (new RunYakJob($context['task']))->handle();

    $turn = startedTurn($context);
    expect($turn['text'])->not->toContain('[Yak: request from')
        ->and($turn['message']->author_user_id)->toBeNull()
        ->and($turn['message']->author_name)->toBeNull();
});

it('lets the one Yak person steer a turn asked for by a Slack sender without an account, until a second person works in the thread', function () {
    $context = pendingRunYak(['source' => 'slack', 'started_by_user_id' => null, 'author_user_id' => null, 'author_name' => 'Jonas Lund']);
    app(ThreadCommands::class)->shouldReceive('steer', 'setModel', 'setEffort');
    (new RunYakJob($context['task']))->handle();
    // The runner reports itself busy once the turn goes out; the fake runner never does.
    $thread = $context['thread']->refresh();
    $thread->forceFill(['runner_state' => RunnerState::Busy])->save();
    $send = fn (User $person, string $text, ?string $model = null): string => app(ThreadMessageSender::class)->send($thread->refresh(), $person, new ThreadMessageInput($text, $model, null, (string) Str::uuid(), MessageDelivery::Steer, null))->status;

    expect($send($this->priya, 'Keep the old column', 'opus'))->toBe('sent')
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->count())->toBe(0)
        ->and($thread->refresh()->model)->toBe('opus')
        ->and($thread->refresh()->hasSharedWork())->toBeFalse();

    $sam = User::factory()->create(['name' => 'Sam Example']);

    expect($send($sam, 'Switch to the new table', 'sonnet'))->toBe('queued')
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('author_user_id')->all())->toBe([$sam->id])
        ->and($thread->refresh()->model)->toBe('opus')
        ->and($send($this->priya, 'Also rename the button'))->toBe('queued');
});

it('queues a second Yak person\'s first message behind a turn asked for by a Slack sender, and it does not answer the open question', function () {
    $context = pendingRunYak(['source' => 'slack', 'started_by_user_id' => null, 'author_user_id' => null, 'author_name' => 'Jonas Lund']);
    app(ThreadCommands::class)->shouldReceive('steer', 'setModel', 'setEffort', 'answerQuestion');
    (new RunYakJob($context['task']))->handle();
    $thread = $context['thread']->refresh();
    $thread->forceFill(['runner_state' => RunnerState::Busy, 'runner_generation' => 1])->save();
    $send = fn (User $person, string $text, ?string $model = null): string => app(ThreadMessageSender::class)->send($thread->refresh(), $person, new ThreadMessageInput($text, $model, null, (string) Str::uuid(), MessageDelivery::Steer, null))->status;

    expect($send($this->priya, 'Keep the old column'))->toBe('sent');

    questionLineFor($thread, [widthQuestion()]);
    $sam = User::factory()->create(['name' => 'Sam Example']);
    $modelBefore = $thread->refresh()->model;

    expect(ThreadLiveQuestions::isOpen($context['task']->refresh()))->toBeTrue()
        ->and($send($sam, 'Desktop', 'opus'))->toBe('queued')
        ->and(ThreadLiveQuestions::isOpen($context['task']->refresh()))->toBeTrue()
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('author_user_id')->all())->toBe([$sam->id])
        ->and($thread->refresh()->model)->toBe($modelBefore);
});
