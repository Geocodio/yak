<?php

use App\DataTransferObjects\ClarificationQuestion;
use App\Enums\TaskStatus;
use App\Enums\ThreadShareMode;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadSharing;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

beforeEach(fn () => Queue::fake());

/** @return array{0: Thread, 1: User, 2: YakTask} */
function appThreadWithQuestions(): array
{
    $user = User::factory()->create(['name' => 'Test person']);
    $thread = Thread::factory()->create(['title' => 'Retry failed uploads', 'repo' => 'example/api', 'created_by_user_id' => $user->id, 'owner_user_id' => $user->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::AwaitingClarification, 'started_by_user_id' => $user->id, 'clarification_expires_at' => now()->addDay()]);
    $task->recordClarificationRound([
        ClarificationQuestion::fromArray([
            'id' => 'on_failure', 'header' => 'On failure', 'question' => 'When all retries fail, what should happen to the row?',
            'options' => [['label' => 'Mark the row as failed'], ['label' => 'Fail the whole batch']], 'multi_select' => false,
        ]),
        ClarificationQuestion::fromArray([
            'id' => 'notify', 'header' => 'Notify', 'question' => 'Who should hear about a failed batch?',
            'options' => [['label' => 'The uploader'], ['label' => 'The team channel']], 'multi_select' => true,
        ]),
    ], 'I need two decisions.');

    return [$thread, $user, $task];
}

function appAnswersPath(Thread $thread): string
{
    return appThreadPath($thread, '/clarification-answers');
}

/** @return array<string, mixed> */
function appFailTheBatch(): array
{
    return ['answers' => ['on_failure' => ['choices' => ['Fail the whole batch'], 'other' => null]]];
}

it('answers the open question of the thread', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    [$thread, $user, $task] = appThreadWithQuestions();
    $headers = phoneHeadersFor($user);

    $response = $this->postJson(appAnswersPath($thread), ['answers' => [
        'on_failure' => ['choices' => ['Mark the row as failed'], 'other' => null],
        'notify' => ['choices' => ['The uploader', 'The team channel'], 'other' => null],
    ], 'note' => null], $headers)->assertOk()->assertExactJson(['status' => 'sent']);

    expect($task->fresh()->status)->toBe(TaskStatus::Pending);
    Queue::assertPushed(RunYakJob::class, 1);
    Queue::assertNotPushed(RunFollowUpJob::class);
    $this->getJson(appThreadPath($thread), $headers)->assertOk()->assertJsonPath('question', null);
    ContractFixture::assertMatches('app', 'clarification-answers', $response->json());
});

it('accepts a free-text answer', function () {
    [$thread, $user] = appThreadWithQuestions();

    $this->postJson(appAnswersPath($thread), ['answers' => ['on_failure' => ['choices' => [], 'other' => 'Retry once more, then mark it failed']]], phoneHeadersFor($user))
        ->assertOk()->assertJson(['status' => 'sent']);
});

it('refuses answers that do not fit the questions or the limits', function () {
    [$thread, $user] = appThreadWithQuestions();
    $headers = phoneHeadersFor($user);
    $answer = fn (string $question, array $choices): array => ['answers' => [$question => ['choices' => $choices, 'other' => null]]];

    $cases = [
        [$answer('nope', ['x']), 'answers'],
        [$answer('on_failure', ['Ignore it']), 'answers.on_failure'],
        [$answer('on_failure', ['Mark the row as failed', 'Fail the whole batch']), 'answers.on_failure'],
        [$answer('on_failure', []), 'answers'],
        [['answers' => array_fill_keys(range(1, 11), ['choices' => [], 'other' => 'x'])], 'answers'],
        [$answer('notify', ['a', 'b', 'c', 'd', 'e']), 'answers.notify.choices'],
        [$answer('notify', [str_repeat('a', 501)]), 'answers.notify.choices.0'],
        [$answer('notify', ['The uploader']) + ['note' => str_repeat('a', 2001)], 'note'],
    ];

    foreach ($cases as [$body, $field]) {
        $this->postJson(appAnswersPath($thread), $body, $headers)->assertStatus(422)->assertJsonStructure(['details' => ['errors' => [$field]]]);
    }

    // Eleven unknown questions are refused either way, so the limit is told apart by its message.
    expect(json_encode($this->postJson(appAnswersPath($thread), $cases[4][0], $headers)->json('details.errors.answers')))->toContain('more than 10 items');

    Queue::assertNothingPushed();
});

it('says the question is closed when the round was answered elsewhere', function () {
    [$thread, $user] = appThreadWithQuestions();
    $this->actingAs($user)->post(route('threads.clarification-answers.store', $thread), appFailTheBatch())->assertRedirect();
    $this->app['auth']->forgetGuards();
    $headers = phoneHeadersFor($user);

    $this->postJson(appAnswersPath($thread), ['answers' => ['on_failure' => ['choices' => ['Mark the row as failed'], 'other' => null]]], $headers)
        ->assertStatus(409)->assertJsonPath('error', 'question_closed')
        ->assertJsonPath('message', 'These questions were already answered or have expired. Reload the thread to see where it stands.');

    Queue::assertPushed(RunYakJob::class, 1);
    Queue::assertNotPushed(RunFollowUpJob::class);
    $this->getJson(appThreadPath($thread), $headers)->assertOk()->assertJsonPath('question', null);
});

it('says the question is closed for a thread with no tasks', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id]);

    $this->postJson(appAnswersPath($thread), appFailTheBatch(), phoneHeadersFor($user))
        ->assertStatus(409)->assertJsonPath('error', 'question_closed');
});

it('lets a share recipient answer', function () {
    [$thread, $owner] = appThreadWithQuestions();
    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, [$recipient->id]);

    $this->postJson(appAnswersPath($thread), appFailTheBatch(), phoneHeadersFor($recipient))->assertSuccessful();

    Queue::assertPushed(RunYakJob::class, 1);
});

it('asks to try again when the lock cannot be taken in time', function () {
    [$thread, $user, $task] = appThreadWithQuestions();
    YakTask::updating(fn () => throw tap(new QueryException('mysql', 'select 1', [], new PDOException('Lock wait timeout exceeded')), fn ($exception) => $exception->errorInfo = [null, 1205, 'Lock wait timeout exceeded']));

    $this->postJson(appAnswersPath($thread), appFailTheBatch(), phoneHeadersFor($user))
        ->assertStatus(503)
        ->assertExactJson(['error' => 'unavailable', 'message' => 'Yak is busy with this conversation. Try again in a few seconds.']);

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification);
    Queue::assertNotPushed(RunYakJob::class);
});
