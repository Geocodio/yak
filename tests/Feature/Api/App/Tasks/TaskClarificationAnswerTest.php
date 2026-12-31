<?php

use App\Jobs\RunYakJob;
use App\Models\StepHold;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

require_once __DIR__ . '/../../../../Support/LiveQuestionHelpers.php';

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->create(['name' => 'Test person']);
    $this->headers = phoneHeadersFor($this->user);
});

it('validates answers, sends them once and then says the questions are closed', function () {
    $task = YakTask::factory()->withClarificationQuestions()->create(['public_id' => 'k3m9p2qa', 'source' => 'linear', 'started_by_user_id' => $this->user->id, 'thread_id' => null]);
    $path = appTaskPath($task, '/clarification-answers');
    $small = ['choices' => ['Small'], 'other' => null];

    foreach ([
        [['answers' => ['scope' => ['choices' => [], 'other' => '  ']]], 'answers'],
        [['answers' => ['nope' => $small]], 'answers'],
        [['answers' => ['scope' => ['choices' => ['Huge'], 'other' => null]]], 'answers.scope'],
        [['answers' => array_fill_keys(range(1, 11), $small)], 'answers'],
        [['answers' => ['scope' => $small], 'note' => str_repeat('a', 2001)], 'note'],
    ] as [$payload, $field]) {
        $response = $this->postJson($path, $payload, $this->headers)->assertStatus(422)->assertJsonPath('error', 'validation_failed');
        expect(array_keys($response->json('details.errors')))->toContain($field);
    }
    Queue::assertNotPushed(RunYakJob::class);

    $body = ['answers' => ['scope' => $small], 'note' => 'Thanks'];
    $response = $this->postJson($path, $body, $this->headers)->assertOk()->assertExactJson(['status' => 'sent']);
    ContractFixture::assertMatches('app', 'task-clarification-answers', $response->json());
    expect($task->fresh()->clarificationAnswersAwaitingResume()['answered_by'])->toBe('Test person');

    $this->postJson($path, $body, $this->headers)
        ->assertStatus(409)->assertJsonPath('error', 'question_closed')->assertJsonPath('message', 'These questions were already answered.');
    Queue::assertPushed(RunYakJob::class, 1);
});

it('says that a held step waits instead of closing the questions', function () {
    [$thread, , $task] = threadWithRunningTurn();
    $task->update(['public_id' => 'm4n8q2rb', 'started_by_user_id' => $this->user->id]);
    questionLineFor($thread, [widthQuestion()]);
    StepHold::factory()->create(['thread_id' => $thread->id]);
    $id = $task->refresh()->pendingClarificationQuestions()[0]->id;

    $this->postJson(appTaskPath($task, '/clarification-answers'), ['answers' => [$id => ['choices' => ['Laptop'], 'other' => null]]], $this->headers)
        ->assertStatus(409)->assertJsonPath('error', 'hold_open');

    expect($task->refresh()->liveClarificationRound())->not->toBeNull();
});
