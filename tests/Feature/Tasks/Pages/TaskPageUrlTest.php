<?php

use App\Enums\TaskMode;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Support\TaskPageUrl;
use Illuminate\Support\Facades\DB;

/** @return array{YakTask, Thread} */
function tasksG6Threaded(array $attributes = []): array
{
    $thread = Thread::factory()->create();

    return [YakTask::factory()->create(['thread_id' => $thread->id, ...$attributes]), $thread];
}

it('sends a work task to its thread, a follow-up at its first message', function () {
    [$task, $thread] = tasksG6Threaded(['mode' => TaskMode::Research]);
    $followUp = YakTask::factory()->create(['thread_id' => $thread->id, 'parent_task_id' => $task->id]);
    $silent = YakTask::factory()->create(['thread_id' => $thread->id, 'parent_task_id' => $task->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $followUp->id, 'thread_id' => $thread->id]);
    $message = ThreadTurnMessage::factory()->create(['task_run_id' => $run->id]);
    $base = route('threads.show', $thread);

    expect(TaskPageUrl::for($task))->toBe($base)
        ->and(TaskPageUrl::label($task))->toBe('thread')
        ->and(TaskPageUrl::for($followUp))->toBe("{$base}#message-{$message->uuid}")
        ->and(TaskPageUrl::for($silent))->toBe($base);
});

it('maps the old anchors and query names onto the thread page', function () {
    [$task, $thread] = tasksG6Threaded();
    $base = route('threads.show', $thread);

    expect(TaskPageUrl::for($task, 'questions'))->toBe("{$base}#card-question")
        ->and(TaskPageUrl::for($task, 'co-owner', absolute: false))->toBe("/threads/{$thread->public_id}#card-co-owner")
        ->and(TaskPageUrl::for($task, null, ['t' => '95']))->toBe("{$base}?walkthrough=95")
        ->and(TaskPageUrl::for($task, null, ['repo' => 'acme/widgets']))->toBe("{$base}?repo=acme%2Fwidgets")
        ->and(TaskPageUrl::for($task, null, ['t' => 'abc', 'repo' => ['a', 'b'], 'log' => '5', 'tab' => 'x']))->toBe($base);
});

it('keeps the log only on a legacy thread that did not continue', function () {
    $root = YakTask::factory()->create(['thread_id' => null]);
    $child = YakTask::factory()->create(['thread_id' => null, 'parent_task_id' => $root->id]);
    $legacy = Thread::factory()->closed()->create(['is_legacy' => true, 'legacy_root_task_id' => $root->id]);
    $expected = route('threads.show', $legacy) . '?log=7';

    expect(TaskPageUrl::for($child, null, ['log' => '7']))->toBe($expected);

    $child->forceFill(['thread_id' => $legacy->id])->save();
    expect(TaskPageUrl::for($child->fresh(), null, ['log' => '7']))->toBe($expected);

    $continuation = Thread::factory()->create(['continued_from_thread_id' => $legacy->id]);
    $child->forceFill(['thread_id' => $continuation->id])->save();
    expect(TaskPageUrl::for($child->fresh(), null, ['log' => '7']))->toBe(route('threads.show', $continuation));
});

it('sends a review to its pull request page at its own run, and has none without a number', function () {
    $numbered = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/widgets', 'pr_number' => 42]);
    $linked = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/widgets', 'pr_number' => null, 'pr_url' => 'https://github.com/acme/widgets/pull/9']);
    $foreign = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/widgets', 'pr_number' => null, 'pr_url' => 'https://example.test/change/abc']);

    expect(TaskPageUrl::for($numbered, 'questions', ['t' => 5, 'log' => 3]))->toBe(route('pr-reviews.for-pr', ['acme/widgets', 42]) . '#run-' . $numbered->public_id)
        ->and(TaskPageUrl::label($numbered))->toBe('review')
        ->and(TaskPageUrl::for($linked))->toBe(route('pr-reviews.for-pr', ['acme/widgets', 9]) . '#run-' . $linked->public_id)
        ->and(TaskPageUrl::for($foreign))->toBeNull();
});

it('sends setup and repository research runs to the Runs tab while the repository exists', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/widgets']);
    $setup = YakTask::factory()->create(['mode' => TaskMode::Setup, 'repo' => 'acme/widgets']);
    $research = YakTask::factory()->create(['mode' => TaskMode::Research, 'repo' => 'acme/widgets', 'external_id' => 'risk-profile-acme']);
    $goneSetup = YakTask::factory()->create(['mode' => TaskMode::Setup, 'repo' => 'gone/repo']);
    $goneResearch = YakTask::factory()->create(['mode' => TaskMode::Research, 'repo' => 'gone/repo', 'external_id' => 'risk-profile-gone']);

    expect(TaskPageUrl::for($setup, null, ['t' => 3]))->toBe(route('repos.runs.show', [$repository, $setup]))
        ->and(TaskPageUrl::label($setup))->toBe('run')
        ->and(TaskPageUrl::for($research))->toBe(route('repos.runs.show', [$repository, $research]))
        ->and(TaskPageUrl::for($goneSetup))->toBeNull()
        ->and(TaskPageUrl::for($goneResearch))->toBeNull();
});

it('finds pages by primary key and falls back to the thread log when the thread is gone', function () {
    [$task, $thread] = tasksG6Threaded();

    expect(TaskPageUrl::forTaskId($task->id))->toBe(route('threads.show', $thread))
        ->and(TaskPageUrl::forTaskId(null))->toBeNull()
        ->and(TaskPageUrl::forTaskId(999999))->toBeNull();

    $thread->delete();

    expect(TaskPageUrl::for($task->fresh()))->toBeNull()
        ->and(TaskPageUrl::forOrLog($task->fresh()))->toBe(route('threads.log'))
        ->and(Thread::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('resolves several tasks as the viewer may see them in a fixed number of queries', function () {
    $thread = Thread::factory()->create();
    $tasks = YakTask::factory()->count(3)->create(['thread_id' => $thread->id]);
    $hidden = YakTask::factory()->create(['thread_id' => Thread::factory()->private()->create()->id]);
    auth()->login(User::factory()->create());

    DB::enableQueryLog();
    $urls = TaskPageUrl::forVisibleTaskIds([...$tasks->pluck('id')->all(), $hidden->id]);
    $queries = count(DB::getQueryLog());
    DB::flushQueryLog();
    TaskPageUrl::forVisibleTaskIds([$tasks[0]->id]);

    expect($urls[$tasks[0]->id])->toBe(route('threads.show', $thread))
        ->and($urls[$hidden->id])->toBeNull()
        ->and($queries)->toBe(count(DB::getQueryLog()));
});
