<?php

use App\Enums\TurnState;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * A working run of an automation of one person for acme/app, with its thread and a turn of it, made without starting
 * anything.
 *
 * @param  array<string, mixed>  $run
 * @param  array<string, mixed>  $automation
 * @param  array<string, mixed>  $thread
 * @return array{0: AutomationRun, 1: Thread, 2: TaskRun, 3: Automation, 4: User}
 */
function runsAreaRun(array $run = [], array $automation = [], array $thread = []): array
{
    $person = User::factory()->create();
    $automation = Automation::factory()->active()->create(['created_by_user_id' => $person->id, 'repository' => 'acme/app', ...$automation]);
    $thread = Thread::factory()->create(['repo' => 'acme/app', ...$thread]);
    $run = AutomationRun::factory()->create(['automation_id' => $automation->id, 'thread_id' => $thread->id, 'repository' => 'acme/app', 'acts_for_user_id' => $person->id, ...$run]);
    $thread->forceFill(['automation_run_id' => $run->id])->save();

    return [$run, $thread, runsAreaTurn($thread), $automation, $person];
}

/** @param array<string, mixed> $attributes */
function runsAreaTurn(Thread $thread, array $attributes = []): TaskRun
{
    return TaskRun::factory()->create(['thread_id' => $thread->id, 'source' => 'automation', 'turn_state' => TurnState::Completed, ...$attributes]);
}

/** A question of the agent that nobody answered yet. */
function runsAreaAsk(Thread $thread): void
{
    $thread->forceFill(['open_questions' => [['id' => 'q1', 'userId' => null, 'runId' => null, 'questions' => [['text' => 'Which one?', 'options' => []]]]]])->save();
}

/** The message by which a person typed into the thread for this turn. */
function runsAreaPersonMessage(TaskRun $turn, string $source = 'thread'): void
{
    ThreadTurnMessage::query()->create(['task_run_id' => $turn->id, 'uuid' => (string) Str::uuid(), 'kind' => 'prompt', 'source' => $source, 'text' => 'What did you find?']);
}
