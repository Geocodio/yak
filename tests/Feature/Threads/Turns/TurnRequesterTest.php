<?php

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\TurnMessageKind;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadParticipant;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\TurnRequester;
use Illuminate\Support\Str;

/** @param list<array<string, mixed>> $messages the first is the prompt of the turn */
function turnRewriteRun(array $messages = [], array $threadAttributes = [], array $runAttributes = []): TaskRun
{
    $thread = Thread::factory()->create($threadAttributes);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'source' => 'slack', ...$runAttributes]);

    foreach ($messages as $index => $message) {
        ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => $index === 0 ? TurnMessageKind::Prompt : TurnMessageKind::Steer, ...$message]);
    }

    return $run;
}

it('works for the person of the prompt, not for whoever else wrote into the turn', function () {
    [$priya, $jonas] = User::factory()->count(2)->create()->all();
    // A message that a turn takes along is stored before the prompt of that turn.
    $run = turnRewriteRun([['kind' => TurnMessageKind::Steer, 'author_user_id' => $jonas->id, 'source' => 'thread'], ['kind' => TurnMessageKind::Prompt, 'author_user_id' => $priya->id, 'source' => 'slack']]);

    $requester = TurnRequester::of($run);

    expect($requester->user?->id)->toBe($priya->id)
        ->and($requester->source)->toBe('slack')
        ->and(TurnRequester::userIdOf($run))->toBe($priya->id)
        ->and(TurnRequester::mayRedirect($run, $priya))->toBeTrue()
        ->and(TurnRequester::mayRedirect($run, $jonas))->toBeFalse()
        ->and(TurnRequester::mayRedirectAs($run, null))->toBeFalse();
});

it('names the requester of a turn without a Yak user', function (?array $prompt, ?string $name, ?string $source, bool $isNobody) {
    $run = turnRewriteRun($prompt === null ? [] : [$prompt]);

    $requester = TurnRequester::of($run);

    expect($requester->user)->toBeNull()
        ->and($requester->name)->toBe($name)
        ->and($requester->source)->toBe($source)
        ->and($requester->isNobody())->toBe($isNobody)
        ->and(TurnRequester::mayRedirectAs($run, null))->toBe($isNobody);
})->with([
    'no prompt' => [null, null, null, true],
    'nothing known' => [['author_name' => null, 'source' => null], null, null, true],
    'a Sentry alert' => [['author_name' => 'Sentry', 'source' => 'sentry'], null, null, true],
    'an outside sender' => [['author_name' => 'Jonas Lund', 'source' => 'slack'], 'Jonas Lund', 'slack', false],
    'a source without a name' => [['author_name' => null, 'source' => 'linear'], null, 'linear', false],
    'a name without a source' => [['author_name' => 'Sam Example', 'source' => null], 'Sam Example', 'thread', false],
]);

it('lets the one Yak person steer the turn of an outside sender only while nobody else has worked in the thread', function (bool $shared, ?string $otherParticipant, bool $may) {
    $priya = User::factory()->create();
    $run = turnRewriteRun([['author_name' => 'Jonas Lund', 'source' => 'slack']], ['shared_work_started_at' => $shared ? now() : null]);

    if ($otherParticipant !== null) {
        ThreadParticipant::factory()->create(['thread_id' => $run->thread_id, 'user_id' => $otherParticipant === 'self' ? $priya->id : User::factory()->create()->id]);
    }

    expect(TurnRequester::mayRedirect($run, $priya))->toBe($may);
})->with([
    'alone' => [false, null, true],
    'the only participant' => [false, 'self', true],
    'another participant' => [false, 'other', false],
    'work already shared' => [true, null, false],
]);

it('keeps the limits of an automation until a person with a Yak account asks', function (string $runSource, array $messages, bool $isAutomationTurn, bool $keepsLimits) {
    $priya = User::factory()->create();
    $messages = array_map(fn (array $message): array => ($message['author_user_id'] ?? null) === true ? [...$message, 'author_user_id' => $priya->id] : $message, $messages);
    $run = turnRewriteRun($messages, runAttributes: ['source' => $runSource]);

    expect(TurnRequester::isAutomationTurn($run))->toBe($isAutomationTurn)
        ->and(TurnRequester::keepsAutomationLimits($run))->toBe($keepsLimits);
})->with([
    'a run of an automation' => ['automation', [['source' => 'automation', 'text' => 'sweep', 'author_user_id' => true]], true, true],
    'a turn Yak started in its thread' => ['automation', [['source' => null, 'text' => null]], true, true],
    'a person asked in the same thread' => ['automation', [['source' => 'thread', 'text' => 'do it', 'author_user_id' => true]], false, false],
    'an outside sender asked' => ['automation', [['source' => 'slack', 'text' => 'do it', 'author_name' => 'Jonas Lund']], false, true],
    'a person wrote in only after the prompt' => ['automation', [['source' => null, 'text' => null], ['source' => 'thread', 'text' => 'late', 'author_user_id' => true]], true, true],
    'a turn that reads the message of an automation' => ['slack', [['source' => 'thread', 'text' => 'go', 'author_user_id' => true], ['source' => 'automation', 'text' => 'sweep']], false, true],
    'an ordinary turn' => ['slack', [['source' => 'slack', 'text' => 'go', 'author_name' => 'Jonas Lund']], false, false],
]);

it('speaks for the right person for each kind of task', function (array $attributes, ?string $person, ?string $name, ?string $source, ?string $writtenAs) {
    $people = ['starter' => User::factory()->create(['name' => 'Priya Nair']), 'author' => User::factory()->create(['name' => 'Jonas Lund'])];
    $attributes = array_map(fn (mixed $value): mixed => $value === 'starter' || $value === 'author' ? $people[$value]->id : $value, $attributes);

    $speaker = TurnSpeaker::forTask(YakTask::factory()->make(['author_name' => null, ...$attributes]));

    expect($speaker->user?->id)->toBe($person === null ? null : $people[$person]->id)
        ->and($speaker->name)->toBe($name)
        ->and($speaker->source)->toBe($source)
        ->and($speaker->writtenAs)->toBe($writtenAs);
})->with([
    'started in Yak' => [['source' => 'dashboard', 'started_by_user_id' => 'starter', 'author_name' => 'Somebody Else'], 'starter', 'Priya Nair', 'thread', 'thread'],
    'a Yak user replied' => [['source' => 'slack', 'started_by_user_id' => 'starter', 'author_user_id' => 'author'], 'author', 'Jonas Lund', 'slack', 'slack'],
    'an outside replier' => [['source' => 'slack', 'started_by_user_id' => 'starter', 'author_name' => 'Sam Example'], null, 'Sam Example', 'slack', 'slack'],
    'an outside replier without a name' => [['source' => 'linear', 'started_by_user_id' => 'starter', 'author_name' => ' '], null, null, 'linear', 'linear'],
    'text Yak wrote from checks' => [['source' => 'ci', 'started_by_user_id' => 'starter', 'author_user_id' => 'author'], null, null, null, null],
    'a note of Yak' => [['source' => 'system', 'started_by_user_id' => 'starter'], null, null, null, null],
    'folded steering messages of nobody' => [['source' => 'steering', 'started_by_user_id' => 'starter'], null, null, null, null],
    'folded steering messages of one person' => [['source' => 'steering', 'started_by_user_id' => 'starter', 'author_user_id' => 'author'], 'author', 'Jonas Lund', 'thread', 'steering'],
    'an unknown source with only a name' => [['source' => 'teams', 'author_name' => 'Sam Example'], null, 'Sam Example', 'teams', 'teams'],
    'a Sentry alert' => [['source' => 'sentry', 'author_name' => 'Sentry'], null, null, null, 'sentry'],
]);

it('speaks for the author of a waiting request and never for a person on text of Yak', function (string $source, bool $hasAuthor, ?string $name, ?string $speakerSource, bool $isNobody) {
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $request = new PendingSteeringMessage(['source' => $source, 'author_name' => 'Stored Name', 'author_user_id' => $hasAuthor ? $priya->id : null]);

    $speaker = TurnSpeaker::forRequest($request);

    expect($speaker->name)->toBe($name)
        ->and($speaker->source)->toBe($speakerSource)
        ->and($speaker->isNobody())->toBe($isNobody)
        ->and($speaker->user?->id)->toBe($hasAuthor && ! $isNobody ? $priya->id : null);
})->with([
    'a person' => ['thread', true, 'Priya Nair', 'thread', false],
    'a stranger from Slack' => ['slack', false, 'Stored Name', 'slack', false],
    'a note of Yak with a person on it' => ['system', true, null, null, true],
    'a stack report for nobody' => ['stack', false, null, 'stack', true],
]);

it('speaks for whoever answered the round of questions', function () {
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);

    expect(TurnSpeaker::forAnsweredRound(['answered_by_user_id' => $jonas->id, 'answered_via' => 'slack'])->user?->id)->toBe($jonas->id)
        ->and(TurnSpeaker::forAnsweredRound(['answered_by' => 'Sam Example', 'answered_via' => 'linear']))->user->toBeNull()->name->toBe('Sam Example')->source->toBe('linear');
});
