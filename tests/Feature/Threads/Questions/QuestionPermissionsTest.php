<?php

use App\Enums\RepositoryPermission;
use App\Events\ThreadEventBroadcast;
use App\Exceptions\ThreadActionRefused;
use App\Models\AutomationRun;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadEventWindow;
use App\Services\Threads\ThreadLiveQuestions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryThreadEventWindow;

require_once __DIR__ . '/../../../Support/LiveQuestionHelpers.php';
require_once __DIR__ . '/../../../Support/AppApiHelpers.php';
require_once __DIR__ . '/QuestionHelpers.php';

beforeEach(function () {
    Queue::fake();
    Event::fake([ThreadEventBroadcast::class]);
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
    app()->forgetInstance(ThreadEventPublisher::class);
});

it('hides the questions of a thread from a person who cannot see it', function (string $hiddenBy) {
    if ($hiddenBy === 'repository access') {
        askGitHubWhoOpensRepositories();
    }

    [$thread, , $task, $owner] = threadWithRunningTurn();

    if ($hiddenBy === 'repository access') {
        letOpen(Repository::factory()->create(['slug' => $thread->repo]), RepositoryPermission::Write, $owner);
    } else {
        $thread->forceFill(['visibility' => 'private'])->save();
    }

    questionLineFor($thread, [widthQuestion()]);
    $card = [['id' => 'card-1', 'userId' => $owner->id, 'runId' => null, 'questions' => [['text' => 'Ship it?', 'options' => ['Yes', 'No']]]]];
    $thread->forceFill(['open_questions' => $card])->save();
    $outsider = User::factory()->create();
    $answer = ['answers' => ['q1' => ['choices' => ['Laptop'], 'other' => null]]];

    $this->postJson(appThreadPath($thread, '/clarification-answers'), $answer, phoneHeadersFor($outsider))->assertNotFound();
    $this->actingAs($outsider)->postJson(route('threads.clarification-answers.store', $thread), $answer)->assertNotFound();
    $this->actingAs($outsider)->postJson(route('threads.open-questions.answer', $thread), ['answers' => ['Yes']])->assertNotFound();
    $this->actingAs($outsider)->deleteJson(route('threads.open-questions.dismiss', $thread))->assertNotFound();

    expect(questionRunnerCommands($thread, 'answer_question'))->toBe([])
        ->and($task->refresh()->liveClarificationRound())->not->toBeNull()
        ->and($thread->refresh()->open_questions)->toBe($card);
})->with(['repository access', 'a private thread']);

it('asks a guest to sign in before answering or dismissing', function () {
    [$thread, , $task] = threadWithRunningTurn();
    questionLineFor($thread, [widthQuestion()]);
    $answer = ['answers' => ['q1' => ['choices' => ['Laptop'], 'other' => null]]];

    $this->post(route('threads.clarification-answers.store', $thread), $answer)->assertRedirect(route('login'));
    $this->post(route('threads.open-questions.answer', $thread), ['answers' => ['Yes']])->assertRedirect(route('login'));
    $this->delete(route('threads.open-questions.dismiss', $thread))->assertRedirect(route('login'));
    $this->postJson(appThreadPath($thread, '/clarification-answers'), $answer, ['X-Yak-Protocol' => '1'])->assertUnauthorized();

    expect($task->refresh()->liveClarificationRound())->not->toBeNull();
});

it('lets only a person who may answer a held step answer a live question while the step waits', function () {
    [$thread, , $task, $writer] = threadWithRunningTurn();
    $repository = Repository::factory()->create();
    $thread->forceFill(['repo' => $repository->slug])->save();
    $writer->forceFill(['github_id' => 801, 'name' => 'Dana Scully'])->save();
    $reader = User::factory()->create(['github_id' => 802, 'name' => 'Sam Rivera']);
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $writer), 'write');
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $reader), 'read');
    StepHold::factory()->create(['thread_id' => $thread->id]);
    questionLineFor($thread, [widthQuestion()]);
    $answer = ['answers' => ['q1' => ['choices' => ['Laptop'], 'other' => null]]];
    $live = app(ThreadLiveQuestions::class);

    $this->actingAs($reader)->post(route('threads.clarification-answers.store', $thread), $answer);

    expect(fn () => typeInComposer($thread, $reader, 'laptop'))->toThrow(ThreadActionRefused::class, 'Waits for Dana')
        ->and(app(ClarificationAnswerSubmitter::class)->decide($task->refresh(), $reader->name, 'dashboard', $reader))->toBeFalse()
        ->and(ThreadLiveQuestions::mayReachClaude($task, $reader))->toBeFalse()
        // Claude in another thread passes nothing on to a held step, also not for a person who may answer it.
        ->and($live->answer($task, ['q1' => ['choices' => ['Laptop'], 'other' => null]], null, $writer->name, $writer, 'agent'))->toBeFalse()
        ->and($live->reply($task, 'Laptop', $writer->name, $writer, 'agent'))->toBeFalse()
        ->and($live->decide($task, $writer->name, $writer, 'agent'))->toBeFalse()
        ->and(questionRunnerCommands($thread, 'answer_question'))->toBe([])
        ->and(questionRunnerCommands($thread, 'decline_question'))->toBe([])
        ->and($task->refresh()->liveClarificationRound())->not->toBeNull();

    $this->actingAs($writer)->post(route('threads.clarification-answers.store', $thread), $answer)->assertRedirect();

    expect(questionRunnerCommands($thread, 'answer_question'))->toHaveCount(1)
        ->and($task->refresh()->liveClarificationRound())->toBeNull();

    // Cancelling is no consent, so it is never held back.
    questionLineFor($thread, [widthQuestion()], 2, 'rq-2');
    $this->actingAs($reader)->post(route('threads.clarification-answers.store', $thread), ['cancel' => true])->assertRedirect();

    expect(questionRunnerCommands($thread, 'decline_question')[0]['message'])->toBe(ThreadLiveQuestions::CANCEL_MESSAGE);
});

it('leaves the answer of a person who may only read the repository to the next turn', function () {
    askGitHubWhoOpensRepositories();
    config(['yak.co_owner_gate.default_mode' => 'enforce']);
    [$thread, , $task, $owner] = threadWithRunningTurn();
    $repository = Repository::factory()->create(['slug' => $thread->repo]);
    $reader = User::factory()->create();
    letOpen($repository, RepositoryPermission::Write, $owner);
    letOpen($repository, RepositoryPermission::Read, $reader);
    questionLineFor($thread, [widthQuestion()]);

    app(ClarificationAnswerSubmitter::class)->submit($task->refresh(), ['q1' => ['choices' => ['Laptop'], 'other' => null]], null, $reader->name, 'dashboard', $reader);

    expect(questionRunnerCommands($thread, 'answer_question'))->toBe([])
        ->and(questionRunnerCommands($thread, 'decline_question')[0]['message'])->toBe(ThreadLiveQuestions::TIMEOUT_MESSAGE)
        ->and($task->refresh()->clarificationAnswersAwaitingResume()['answered_by_user_id'])->toBe($reader->id);
});

it('refuses a person who can see the thread but may not drive it', function (string $method, string $route, array $input) {
    [$thread, , $task, $owner] = threadWithRunningTurn();
    questionLineFor($thread, [widthQuestion()]);
    $card = [['id' => 'card-1', 'userId' => $owner->id, 'runId' => null, 'questions' => [['text' => 'Ship it?', 'options' => ['Yes', 'No']]]]];
    $thread->forceFill(['open_questions' => $card])->save();
    // Whoever can see a thread may drive it today, so the policy has to be told to say no.
    $this->partialMock(ThreadAccess::class, fn ($mock) => $mock->shouldReceive('canDrive')->andReturnFalse());

    if ($route === 'app') {
        $this->json($method, appThreadPath($thread, '/clarification-answers'), $input, phoneHeadersFor($owner))->assertForbidden();
    } else {
        $this->actingAs($owner)->json($method, route($route, $thread), $input)->assertForbidden();
    }

    expect($thread->refresh()->open_questions)->toBe($card)
        ->and($task->refresh()->liveClarificationRound())->not->toBeNull();
})->with([
    'answer the card' => ['post', 'threads.open-questions.answer', ['answers' => ['Yes']]],
    'put the card away' => ['delete', 'threads.open-questions.dismiss', []],
    'answer from the phone' => ['post', 'app', ['answers' => ['q1' => ['choices' => ['Laptop'], 'other' => null]]]],
]);

it("leaves a passed-on answer to the next turn when outside text once started the writer's thread", function () {
    askGitHubWhoOpensRepositories();
    config(['yak.co_owner_gate.default_mode' => 'enforce']);
    [$thread, , $task, $owner] = threadWithRunningTurn();
    letOpen(Repository::factory()->create(['slug' => $thread->repo]), RepositoryPermission::Write, $owner);
    $run = AutomationRun::factory()->create(['payload' => 'A text from outside', 'created_at' => now()->subHour()]);
    $thread->forceFill(['automation_run_id' => $run->id])->save();
    // The writer wrote since, so no outside text directs the thread now: only the passed-on answer can carry it on.
    ThreadTurnMessage::factory()->create(['task_run_id' => TaskRun::query()->sole()->id, 'author_user_id' => $owner->id, 'source' => 'thread']);
    questionLineFor($thread, [widthQuestion()]);

    app(ClarificationAnswerSubmitter::class)->submit($task->refresh(), ['q1' => ['choices' => ['Laptop'], 'other' => null]], null, $owner->name, 'agent', $owner);

    expect(questionRunnerCommands($thread, 'decline_question')[0]['message'])->toBe(ThreadLiveQuestions::TIMEOUT_MESSAGE);
});
