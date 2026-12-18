<?php

use App\Models\Thread;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadEventWindow;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\InMemoryThreadEventWindow;

it('locks the thread row before it reads the thread state', function () {
    $thread = Thread::factory()->create();
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $event = app(ThreadEventPublisher::class)->appendThreadState($thread->id);

    // On MariaDB a plain read before the lock fixes the snapshot, and the lock then fails with 1020 once another event bumped the row.
    expect($queries[0])->toBe(DB::table('threads')->select('id')->where('id', $thread->id)->lockForUpdate()->limit(1)->toSql())
        ->and($event['type'])->toBe('thread')
        ->and($event['data']['status'])->toBe($thread->status->value);
});
