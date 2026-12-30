<?php

use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadParticipants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/../../../Support/AppApiHelpers.php';

function listsOwnedThread(User $owner, int $events = 0): Thread
{
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id]);
    listsAppendEvents($thread, $events);

    return $thread;
}

function listsAppendEvents(Thread $thread, int $count): void
{
    for ($index = 0; $index < $count; $index++) {
        app(ThreadEventPublisher::class)->append($thread->id, 'thread', ['index' => $index]);
    }
}

it('keeps one row per person with the time and event sequence of the last look, and clears the unread mark', function () {
    $owner = User::factory()->create();
    $thread = listsOwnedThread($owner, 3);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Completed, 'finished_at' => now()->subHour()]);
    expect(ThreadList::for($owner)['threads'][0]['isUnread'])->toBeTrue();

    $this->actingAs($owner)->postJson(route('threads.seen', $thread))->assertNoContent();
    $first = ThreadView::query()->sole();
    expect($first->last_read_sequence)->toBe($thread->fresh()->event_sequence)
        ->and($first->last_read_sequence)->toBeGreaterThanOrEqual(3)
        ->and(ThreadList::for($owner)['threads'][0]['isUnread'])->toBeFalse();

    $this->travel(5)->minutes();
    listsAppendEvents($thread, 2);
    $this->postJson(route('threads.seen', $thread))->assertNoContent();

    $view = ThreadView::query()->sole();
    expect($view->last_seen_at->greaterThan($first->last_seen_at))->toBeTrue()
        ->and($view->last_read_sequence)->toBe($first->last_read_sequence + 2);
});

it('stores the read position when the phone says seen', function () {
    $owner = User::factory()->create();
    $thread = listsOwnedThread($owner, 3);

    $response = $this->postJson(route('app.threads.seen', $thread), [], phoneHeadersFor($owner));

    $response->assertNoContent();
    expect($response->getContent())->toBe('')
        ->and(ThreadView::query()->sole()->last_read_sequence)->toBe(3);
});

it('answers 404 to seen on a private thread of somebody else and writes no row', function () {
    $thread = Thread::factory()->private(User::factory()->create())->create();

    $this->actingAs(User::factory()->create())->postJson(route('threads.seen', $thread))->assertNotFound();

    expect(ThreadView::query()->count())->toBe(0);
});

it('writes a repeated seen in two queries, also in a shared thread', function (int $participants) {
    $owner = User::factory()->create();
    $thread = listsOwnedThread($owner, 2);
    if ($participants > 1) {
        app(ThreadParticipants::class)->record($thread, $owner);
        app(ThreadParticipants::class)->record($thread, User::factory()->create());
    }
    $this->actingAs($owner)->postJson(route('threads.seen', $thread))->assertNoContent();

    DB::enableQueryLog();
    $this->postJson(route('threads.seen', $thread))->assertNoContent();

    expect(DB::getQueryLog())->toHaveCount(2);
    DB::disableQueryLog();
})->with(['alone' => 1, 'shared' => 2]);

it('adds the read position column as nullable, keeps existing rows, and can run again and roll back', function () {
    $migration = require database_path('migrations/2026_12_25_000001_add_last_read_sequence_to_thread_views_table.php');
    expect(collect(Schema::getColumns('thread_views'))->firstWhere('name', 'last_read_sequence')['nullable'])->toBeTrue();
    $migration->down();
    $migration->down();
    expect(Schema::hasColumn('thread_views', 'last_read_sequence'))->toBeFalse();
    $thread = Thread::factory()->create();
    $seenAt = now()->subDay()->startOfSecond();
    DB::table('thread_views')->insert(['user_id' => User::factory()->create()->id, 'thread_id' => $thread->id, 'last_seen_at' => $seenAt, 'created_at' => $seenAt, 'updated_at' => $seenAt]);

    $migration->up();
    $migration->up();

    $view = ThreadView::query()->sole();
    expect($view->last_seen_at->equalTo($seenAt))->toBeTrue()
        ->and($view->last_read_sequence)->toBeNull();

    // MariaDB commits on a schema change, so these rows would outlive the test.
    DB::table('thread_views')->delete();
    DB::table('threads')->delete();
    DB::table('users')->delete();
});
