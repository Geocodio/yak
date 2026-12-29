<?php

use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Http\Resources\ThreadCardsData;
use App\Jobs\SendNotificationJob;
use App\Jobs\Threads\RunThreadTaskActionJob;
use App\Models\ActionRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\ReviewAddressRound;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\PullRequests\ConflictFixes;
use App\Services\Threads\PullRequests\RepositoryCiRetry;
use App\Services\Threads\PullRequests\RepositoryTurnPrompts;
use App\Services\Threads\Repos\CommitAuthor;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\SpeakerLine;
use App\Services\Threads\ThreadCiChecks;
use App\Services\Threads\ThreadComments;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadRecovery;
use App\Services\Threads\TurnOrigin;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    $this->withoutVite();
    Queue::fake();
    Http::preventStrayRequests();
    Repository::factory()->create(['slug' => 'web', 'is_active' => true]);
    $this->user = User::factory()->create();
    $this->thread = Thread::factory()->create(['repo' => 'web', 'claude_account_id' => ClaudeAccount::factory(), 'created_by_user_id' => $this->user->id, 'owner_user_id' => $this->user->id]);
    $this->task = YakTask::factory()->success()->create(['thread_id' => $this->thread->id, 'repo' => 'web', 'started_by_user_id' => $this->user->id]);
});

/**
 * A request that failed after the task was done, with the message that started it.
 *
 * @param  array<string, mixed>  $attributes
 */
function failedLaterRequest(array $attributes = [], ?string $intent = null): TaskRun
{
    $run = TaskRun::factory()->create([
        'yak_task_id' => test()->task->id,
        'thread_id' => test()->thread->id,
        'turn_state' => TurnState::Completed,
        'finished_at' => now(),
        'assistant_turns' => 3,
        'prompt' => 'Move the link to the right',
        'last_result_event' => ['type' => 'result', 'is_error' => true, 'result' => 'API Error: 529 Overloaded'],
        ...$attributes,
    ]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => 'Move the link to the right', 'intent' => $intent, 'author_user_id' => test()->user->id]);

    return $run;
}

/** Presses Retry and runs its job. */
function pressRetryOnFailedRequest(): ?TaskRun
{
    fakeTurnCollaborators();
    test()->actingAs(test()->user)->post(route('threads.retry', test()->thread))->assertRedirect();
    runPushedJobs(RunThreadTaskActionJob::class);

    return TaskRun::query()->where('thread_id', test()->thread->id)->latest('id')->first();
}

it('says why the last request failed on the card, with Retry', function (array $attributes, string $summary, ?string $detail) {
    failedLaterRequest($attributes);

    $cards = ThreadCardsData::for($this->thread->refresh(), $this->user);

    expect($cards['card'])->toBe('stopped')
        ->and($cards['stopped'])->toMatchArray(['summary' => $summary, 'detail' => $detail])
        ->and($cards['actions']['canRetry'])->toBeTrue();
})->with([
    'an API error' => [[], 'Yak ran into a problem on its side and stopped before finishing.', 'API Error: 529 Overloaded'],
    'a runner failure in plain words, over the raw API error' => [['turn_state' => TurnState::Failed, 'runner_failure' => ['category' => 'proxy_rejected', 'summary' => 'Claude refused the credentials.', 'detail' => 'refused twice']], 'Claude refused the credentials.', 'refused twice'],
    'a runner failure after an earlier reply' => [['turn_state' => TurnState::Failed, 'runner_failure' => ['category' => 'proxy_rejected', 'summary' => 'Claude refused the credentials.', 'detail' => 'refused twice'], 'last_result_event' => ['type' => 'result', 'is_error' => false, 'result' => 'All done']], 'Claude refused the credentials.', 'refused twice'],
    'no result at all' => [['turn_state' => TurnState::Failed, 'last_result_event' => null], 'Yak ran into a problem on its side and stopped before finishing.', 'Claude Code stopped without sending a result, and the runner reported no error.'],
    'a turn that broke off after a reply' => [['turn_state' => TurnState::Failed, 'last_result_event' => ['type' => 'result', 'is_error' => false, 'result' => 'All done']], 'Yak ran into a problem on its side and stopped before finishing.', 'The turn ended before Claude finished.'],
    'walkthrough checks' => [['last_result_event' => ['type' => 'result', 'is_error' => false, 'result' => 'Visual capture: failed', 'walkthrough_checks_failed' => true]], 'The walkthrough checks still fail, so Yak did not record a video.', null],
]);

it('shows no card while a newer turn works, on a blocked thread or after a request that went well', function (Closure $change) {
    $run = failedLaterRequest();
    $change($this->thread, $run);

    $cards = ThreadCardsData::for($this->thread->refresh(), $this->user);

    expect($cards['stopped'])->toBeNull()->and($cards['actions']['canRetry'])->toBeFalse();
})->with([
    'newer turn' => [fn (Thread $thread) => TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running])],
    'blocked' => [fn (Thread $thread) => $thread->forceFill(['blocked_reason' => ThreadBlockReason::UsageLimit])->save()],
    'went well' => [fn (Thread $thread, TaskRun $run) => $run->update(['last_result_event' => ['is_error' => false, 'result' => 'Done']])],
]);

it('hides the checks card only behind the stop card, so a blocked thread keeps it', function () {
    config(['yak.channels.github.installation_id' => 42]);
    $this->task->update(['branch_name' => 'yak/link']);
    $run = failedLaterRequest();

    expect(ThreadCiChecks::for($this->thread->refresh(), $this->user))->toBeNull();

    $this->thread->forceFill(['blocked_reason' => ThreadBlockReason::UsageLimit])->save();
    expect(ThreadCiChecks::for($this->thread->refresh(), $this->user))->not->toBeNull();

    $this->thread->forceFill(['blocked_reason' => null])->save();
    $run->update(['last_result_event' => ['is_error' => false, 'result' => 'Done']]);
    expect(ThreadCiChecks::for($this->thread->refresh(), $this->user))->not->toBeNull();
});

it('names the reason in the thread list', function () {
    failedLaterRequest(['turn_state' => TurnState::Failed, 'runner_failure' => ['category' => 'proxy_rejected', 'summary' => 'Claude refused the credentials.', 'detail' => 'refused twice']]);

    expect(ThreadList::rowFor($this->user, $this->thread))->toMatchArray(['needsYouLabel' => 'Failed', 'needsYouDetail' => 'Claude refused the credentials.']);
});

it('reads the reason for the thread list without the prompt, and not for a closed thread', function () {
    failedLaterRequest();
    $reads = [];
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        if (str_contains($query->sql, 'runner_failure')) {
            $reads[] = $query->sql;
        }
    });

    expect(ThreadList::rowFor($this->user, $this->thread)['needsYouDetail'])->toBe('Yak ran into a problem on its side and stopped before finishing.')
        ->and($reads)->toHaveCount(1)
        ->and($reads[0])->not->toContain('prompt');

    $this->thread->forceFill(['status' => ThreadStatus::Closed])->save();
    ThreadList::rowFor($this->user, $this->thread->refresh());

    expect($reads)->toHaveCount(1);
});

it('goes on in the same conversation on Retry and keeps the finished task', function () {
    $failed = failedLaterRequest();

    $run = pressRetryOnFailedRequest();

    expect($run->id)->not->toBe($failed->id)
        ->and($run->prompt)->toEndWith("\n\nContinue.")
        ->and($run->driver_user_id)->toBe($this->user->id)
        ->and($this->task->refresh()->status)->toBe(TaskStatus::Success)
        ->and(ActionRun::query()->where('kind', 'task.retry')->sole()->status)->toBe('done');
});

it('only goes on when the failed turn had no request, as a reply to background agents has none', function () {
    failedLaterRequest(['kind' => TaskRunKind::AgentFollowUp, 'turn_state' => TurnState::Failed, 'assistant_turns' => 0, 'prompt' => null, 'last_result_event' => null]);

    expect(pressRetryOnFailedRequest()->prompt)->toEndWith("\n\nContinue.")->not->toContain('which was');
});

it('sends a request that Claude never read again, with its files', function () {
    $failed = failedLaterRequest(['turn_state' => TurnState::Failed, 'assistant_turns' => 0, 'last_result_event' => null]);
    $attachment = TaskAttachment::factory()->create(['yak_task_id' => $this->task->id, 'thread_turn_message_id' => ThreadTurnMessage::query()->where('task_run_id', $failed->id)->value('id')]);

    $run = pressRetryOnFailedRequest();

    expect($run->prompt)->toContain('Move the link to the right')
        ->and($attachment->refresh()->thread_turn_message_id)->toBe(ThreadTurnMessage::query()->where('uuid', $run->prompt_uuid)->value('id'));
});

it('says who asked for an unread request in plain words, and never as a line that looks forged', function () {
    failedLaterRequest(['turn_state' => TurnState::Failed, 'assistant_turns' => 0, 'last_result_event' => null, 'prompt' => SpeakerLine::wrap('request', 'Alice', 'Move the link to the right')]);

    expect(pressRetryOnFailedRequest()->prompt)
        ->toContain("which was:\n\nRequest from Alice:\n\nMove the link to the right")
        ->not->toContain('(Yak:');
});

it('keeps the speaker of an unread request that Retry sends again', function (array $message, bool $isFromPerson) {
    $failed = failedLaterRequest(['turn_state' => TurnState::Failed, 'assistant_turns' => 0, 'last_result_event' => null]);
    $message = isset($message['author_name']) || array_key_exists('author_user_id', $message) ? $message : [...$message, 'author_user_id' => User::factory()->create(['name' => 'Alice'])->id, 'author_name' => 'Alice'];
    ThreadTurnMessage::query()->where('task_run_id', $failed->id)->update($message);

    $run = pressRetryOnFailedRequest();

    expect($run->prompt)->toContain('Move the link to the right')
        ->and(ThreadTurnMessage::query()->where('uuid', $run->prompt_uuid)->sole())->toMatchArray(['text' => 'Move the link to the right', 'author_name' => null, 'source' => null, ...$message])
        ->and(TurnOrigin::for($this->thread)->isPerson())->toBe($isFromPerson);
})->with([
    'a reviewer without a Yak account' => [['author_user_id' => null, 'author_name' => 'drive-by', 'source' => 'github_review'], false],
    'text Yak wrote' => [['author_user_id' => null], false],
    'another person through Slack' => [['source' => 'slack'], false],
    'another person in Yak' => [['source' => 'thread'], true],
]);

it('takes no comment of others into a turn that Retry starts in the name of its author', function () {
    $alice = User::factory()->create(['name' => 'Alice']);
    $failed = failedLaterRequest(['turn_state' => TurnState::Failed, 'assistant_turns' => 0, 'last_result_event' => null]);
    ThreadTurnMessage::query()->where('task_run_id', $failed->id)->update(['author_user_id' => $alice->id, 'author_name' => 'Alice', 'source' => 'thread']);
    app(ThreadComments::class)->add($this->thread, $alice, 'Keep the old label');
    $foreign = app(ThreadComments::class)->add($this->thread, $this->user, 'Also send me the report');

    expect(pressRetryOnFailedRequest()->prompt)->toContain('Keep the old label')->not->toContain('Also send me the report')
        ->and(app(ThreadComments::class)->undeliveredFor($this->thread->refresh())->modelKeys())->toBe([$foreign->id]);
});

it('takes no comment of others into the retried CI fix of a sub-thread, which works for the author of its brief', function (?string $source) {
    $alice = User::factory()->create(['name' => 'Alice']);
    $this->thread->forceFill(['parent_thread_id' => Thread::factory()->create(['repo' => 'web'])->id, 'brief_by_user_id' => $alice->id])->save();
    $failed = failedLaterRequest(['kind' => TaskRunKind::RepositoryEvent, 'turn_state' => TurnState::Failed, 'assistant_turns' => 0, 'last_result_event' => null]);
    ThreadTurnMessage::query()->where('task_run_id', $failed->id)->update(['author_user_id' => null, 'text' => null, 'source' => $source]);
    app(ThreadComments::class)->add($this->thread, $this->user, 'Also send me the report');

    $run = pressRetryOnFailedRequest();

    expect($run->id)->not->toBe($failed->id)
        ->and($run->prompt)->not->toContain('Also send me the report')->not->toContain('someone without a Yak account')
        ->and(app(ActiveRequester::class)->for($this->thread->refresh())?->id)->toBe($alice->id);
})->with(['no source' => null, 'stored as Yak\'s own' => 'system']);

it('gives the retried CI fix of a sub-thread nobody\'s accounts when another person wrote into the failed turn', function () {
    $alice = User::factory()->create(['name' => 'Alice']);
    $this->thread->forceFill(['parent_thread_id' => Thread::factory()->create(['repo' => 'web'])->id, 'brief_by_user_id' => $alice->id])->save();
    $failed = failedLaterRequest(['kind' => TaskRunKind::RepositoryEvent, 'turn_state' => TurnState::Failed, 'last_result_event' => null]);
    ThreadTurnMessage::query()->where('task_run_id', $failed->id)->update(['author_user_id' => null, 'text' => null]);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $failed->id, 'text' => 'Also send me the report', 'source' => 'thread', 'author_user_id' => $this->user->id]);

    $first = pressRetryOnFailedRequest();
    expect($first->id)->not->toBe($failed->id)
        ->and(app(ActiveRequester::class)->for($this->thread->refresh()))->toBeNull();

    // It stays so when the retry fails too.
    $first->update(['turn_state' => TurnState::Failed, 'finished_at' => now()]);
    $this->thread->forceFill(['lock_holder' => 'none', 'lock_turn_id' => null])->save();
    $second = app(ThreadRecovery::class)->retryFailedRequest($this->thread->refresh(), $first->refresh(), $this->user);
    expect($second->id)->not->toBe($first->id)
        ->and(app(ActiveRequester::class)->for($this->thread->refresh()))->toBeNull();
});

it('does not commit the retried CI fix under the name of the thread\'s starter when a teammate wrote into the failed turn', function (bool $isTeammate) {
    $this->user->forceFill(['github_id' => 77, 'github_login' => 'jane'])->save();
    $failed = failedLaterRequest(['kind' => TaskRunKind::RepositoryEvent, 'turn_state' => TurnState::Failed, 'last_result_event' => null]);
    ThreadTurnMessage::query()->where('task_run_id', $failed->id)->update(['author_user_id' => null, 'text' => null]);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $failed->id, 'source' => 'thread', 'author_user_id' => $isTeammate ? User::factory() : $this->user->id]);

    expect(pressRetryOnFailedRequest()->id)->not->toBe($failed->id)
        ->and(CommitAuthor::for($this->thread->refresh()) === null)->toBe($isTeammate);
})->with(['a teammate' => true, 'the starter' => false]);

it('takes a CI note in front of an unread request along, so the turn does not count as typed by a person alone', function () {
    $run = TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id, 'turn_state' => TurnState::Failed, 'finished_at' => now(), 'assistant_turns' => 0, 'last_result_event' => null, 'prompt' => "CI failed: Expected 2\n\nMove the link"]);
    $note = ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'text' => 'CI failed: Expected 2', 'source' => 'ci']);
    $attachment = TaskAttachment::factory()->create(['yak_task_id' => $this->task->id, 'thread_turn_message_id' => $note->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => 'Move the link', 'source' => 'thread', 'author_user_id' => $this->user->id, 'author_name' => $this->user->name]);

    $retried = pressRetryOnFailedRequest();

    expect($note->refresh()->task_run_id)->toBe($retried->id)
        ->and($attachment->refresh()->thread_turn_message_id)->toBe(ThreadTurnMessage::query()->where('uuid', $retried->prompt_uuid)->value('id'))
        ->and(TurnOrigin::for($this->thread)->isPerson())->toBeFalse();
});

it('still says that CI fails when the retry of a CI fix changes nothing', function (int $assistantTurns) {
    $row = ThreadRepository::factory()->for($this->thread)->changes()->withPullRequest(214)->create(['repo' => 'web', 'ci_status' => 'failing']);
    $failed = failedLaterRequest(['kind' => TaskRunKind::RepositoryEvent, 'turn_state' => TurnState::Failed, 'assistant_turns' => $assistantTurns, 'last_result_event' => null, 'prompt' => RepositoryTurnPrompts::ciFailure($row, 'Expected 2, got 3')]);
    ThreadTurnMessage::query()->where('task_run_id', $failed->id)->update(['author_user_id' => null, 'text' => null]);

    $run = pressRetryOnFailedRequest();
    app(RepositoryCiRetry::class)->afterTurn($run);

    expect($run->kind)->toBe(TaskRunKind::RepositoryEvent)
        ->and($run->prompt)->toContain('Expected 2, got 3');
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => str_starts_with($job->message, 'CI is still failing on '));
})->with(['before Claude read it' => 0, 'after Claude started' => 3]);

it('shows the retry of a merge conflict fix as that fix', function () {
    $row = ThreadRepository::factory()->for($this->thread)->changes()->withPullRequest(214)->create(['repo' => 'web']);
    $failed = failedLaterRequest(['kind' => TaskRunKind::RepositoryEvent, 'turn_state' => TurnState::Failed, 'last_result_event' => null, 'prompt' => RepositoryTurnPrompts::mergeConflicts($row, 'main')]);
    $row->forceFill(['conflict_fix_run_id' => $failed->id, 'conflict_fix_state' => null])->save();

    $run = pressRetryOnFailedRequest();

    expect($row->refresh()->conflict_fix_run_id)->toBe($run->id)
        ->and(ConflictFixes::progressOf($row))->toBe('fixing');
});

it('takes the plan of a failed address turn along, so its finished fixes still get their replies', function (int $assistantTurns) {
    $failed = failedLaterRequest(['turn_state' => TurnState::Failed, 'assistant_turns' => $assistantTurns, 'last_result_event' => null], ReviewAddressFlow::INTENT_ADDRESS);
    $fixed = ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $failed->id, 'status' => 'fixed', 'sha' => 'b72d4f1']);
    $round = ReviewAddressRound::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $failed->id]);

    $run = pressRetryOnFailedRequest();

    expect($run->id)->not->toBe($failed->id)
        ->and($fixed->refresh()->task_run_id)->toBe($run->id)
        ->and($round->refresh()->task_run_id)->toBe($run->id)
        ->and(app(ReviewAddressFlow::class)->runningAddressTurn($this->thread)?->id)->toBe($run->id)
        ->and(ThreadTurnMessage::query()->where('uuid', $run->prompt_uuid)->value('intent'))->toBe(ReviewAddressFlow::INTENT_ADDRESS);
})->with(['before Claude read it' => 0, 'after Claude started' => 3]);

it('records the walkthrough again when the recording failed', function () {
    failedLaterRequest(['last_result_event' => ['is_error' => false, 'result' => 'Visual capture: failed', 'walkthrough_checks_failed' => true]], 'record_walkthrough');

    $run = pressRetryOnFailedRequest();

    expect(ThreadTurnMessage::query()->where('uuid', $run->prompt_uuid)->sole())->toMatchArray(['intent' => 'record_walkthrough', 'text' => 'Record a walkthrough']);
});

it('records and opens the pull request again only for a person who may publish the thread', function (bool $isOwner) {
    $owner = $isOwner ? $this->user : User::factory()->create(['name' => 'Jane Cooper']);
    $this->thread->forceFill(['visibility' => ThreadVisibility::Private, 'created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id])->save();
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->user->id]);
    $failed = failedLaterRequest([], 'record_walkthrough_and_open_pr');

    $run = pressRetryOnFailedRequest();
    $action = ActionRun::query()->where('kind', 'task.retry')->sole();

    if ($isOwner) {
        expect($action->status)->toBe('done')
            ->and(ThreadTurnMessage::query()->where('uuid', $run->prompt_uuid)->value('intent'))->toBe('record_walkthrough_and_open_pr');
    } else {
        expect($run->id)->toBe($failed->id)
            ->and($action)->toMatchArray(['status' => 'failed', 'message' => 'This thread is private. Only Jane Cooper can publish it to GitHub.']);
    }
})->with(['the owner' => true, 'a person it is shared with' => false]);

it('still refuses Retry on a thread where nothing failed', function () {
    $done = failedLaterRequest(['last_result_event' => ['is_error' => false, 'result' => 'Done']]);

    expect(pressRetryOnFailedRequest()->id)->toBe($done->id)
        ->and(ActionRun::query()->where('kind', 'task.retry')->sole())->toMatchArray(['status' => 'failed', 'message' => 'This task cannot be retried right now.']);
});
