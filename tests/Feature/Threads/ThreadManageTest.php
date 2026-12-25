<?php

use App\Enums\ThreadListFilter;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Exceptions\ThreadSandboxNotDestroyed;
use App\Http\Resources\ThreadActionRunsData;
use App\Jobs\Threads\CloseThreadJob;
use App\Models\ActionRun;
use App\Models\SessionFile;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadShare;
use App\Models\ThreadStar;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\StepImages;
use App\Services\Threads\ThreadDeleter;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(fn () => $this->withoutVite());

test('a star is personal to the person who toggled it', function () {
    $ana = User::factory()->create();
    $ben = User::factory()->create();
    $thread = Thread::factory()->create();

    $this->actingAs($ana)->post(route('threads.star', $thread))->assertRedirect();

    expect(ThreadList::for($ana, ThreadListFilter::Everyone)['starred'])->toHaveCount(1)
        ->and(ThreadList::for($ben, ThreadListFilter::Everyone)['starred'])->toBe([])
        ->and(ThreadList::for($ben, ThreadListFilter::Everyone)['threads'])->toHaveCount(1);

    $this->actingAs($ana)->post(route('threads.star', $thread))->assertRedirect();

    expect(ThreadStar::query()->count())->toBe(0);
});

test('the starred group pins a thread above needs you and the dated groups', function () {
    $user = User::factory()->create();
    $starred = Thread::factory()->create(['created_by_user_id' => $user->id, 'last_activity_at' => now()->subDays(20)]);
    Thread::factory()->create(['created_by_user_id' => $user->id, 'last_activity_at' => now()]);
    ThreadStar::factory()->create(['user_id' => $user->id, 'thread_id' => $starred->id]);

    $list = ThreadList::for($user);

    expect(collect($list['starred'])->pluck('id')->all())->toBe([$starred->public_id])
        ->and($list['starred'][0]['isStarred'])->toBeTrue()
        ->and(collect($list['threads'])->pluck('id')->all())->not->toContain($starred->public_id);
});

test('the thread page tells the viewer whether they starred the thread', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();
    ThreadStar::factory()->create(['user_id' => $user->id, 'thread_id' => $thread->id]);

    $this->actingAs($user)->get(route('threads.show', $thread))
        ->assertInertia(fn ($page) => $page->where('thread.isStarred', true));
    $this->actingAs(User::factory()->create())->get(route('threads.show', $thread))
        ->assertInertia(fn ($page) => $page->where('thread.isStarred', false));
});

test('closed threads leave the default list and show under the closed filter', function () {
    $user = User::factory()->create();
    $open = Thread::factory()->create();
    $closed = Thread::factory()->closed()->create();

    $default = ThreadList::for($user, ThreadListFilter::Everyone);
    $filtered = ThreadList::for($user, ThreadListFilter::Closed);

    expect(collect($default['threads'])->pluck('id')->all())->toBe([$open->public_id])
        ->and(collect($filtered['threads'])->pluck('id')->all())->toBe([$closed->public_id])
        ->and($filtered['threads'][0]['status'])->toBe('closed')
        ->and($filtered['needsYou'])->toBe([]);
});

test('the closed filter is reachable even when every thread is closed', function () {
    $user = User::factory()->create();
    Thread::factory()->closed()->create();

    expect(ThreadList::for($user)['hasAnyThreads'])->toBeTrue();
});

test('closing a thread destroys its sandbox and marks it closed', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('destroy')->once();
    app()->instance(ThreadSandbox::class, $sandbox);

    // The page learns which run is its own, so it reports a close that ended before the page loaded again.
    $this->actingAs($user)->post(route('threads.close', $thread))->assertRedirect()
        ->assertSessionHas('startedRunId', ActionRun::query()->where('subject_id', $thread->id)->value('id'));

    expect($thread->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($thread->close_reason)->toBe('manual');
});

test('closing the thread being read leaves it, closing from the sidebar list stays put', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();
    $other = Thread::factory()->create();
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('destroy')->twice();
    app()->instance(ThreadSandbox::class, $sandbox);

    $this->actingAs($user)->from(route('threads.show', $thread))->post(route('threads.close', $thread))->assertRedirect();
    $this->actingAs($user)->from(route('threads.show', $thread))->post(route('threads.close', $other))->assertRedirect();

    expect(ActionRun::query()->where('subject_id', $thread->id)->value('result'))->toBe(['redirectTo' => route('home')])
        ->and(ActionRun::query()->where('subject_id', $other->id)->value('result'))->toBe(['redirectTo' => null]);
});

test('a person a private thread is not shared with cannot close or delete it', function () {
    $owner = User::factory()->create();
    $guest = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);

    $this->actingAs(User::factory()->create())->post(route('threads.close', $thread))->assertNotFound();
    $this->actingAs(User::factory()->create())->delete(route('threads.destroy', $thread))->assertNotFound();

    expect($thread->refresh()->status)->toBe(ThreadStatus::Open)
        ->and(Thread::query()->withoutGlobalScopes()->count())->toBe(1);
});

test('deleting a thread removes it, its sub-threads and their rows, and leaves GitHub alone', function () {
    Http::fake();
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['branch' => 'yak/work', 'event_sequence' => 1]);
    $child = Thread::factory()->child($thread)->create(['branch' => 'yak/work-child']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);
    ThreadStar::factory()->create(['user_id' => $user->id, 'thread_id' => $thread->id]);
    ThreadEvent::query()->create(['thread_id' => $thread->id, 'sequence' => 1, 'type' => 'note', 'payload' => []]);
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('destroy')->twice()->with(Mockery::any(), false);
    app()->instance(ThreadSandbox::class, $sandbox);

    $this->actingAs($user)->from(route('threads.show', $thread))->delete(route('threads.destroy', $thread))->assertRedirect();

    expect(ActionRun::query()->where('kind', ThreadActionRunsData::deleteKind($thread))->value('result'))->toBe(['redirectTo' => route('home')])
        ->and(Thread::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(YakTask::query()->count())->toBe(0)
        ->and(TaskRun::query()->count())->toBe(0)
        ->and(ThreadStar::query()->count())->toBe(0)
        ->and(ThreadEvent::query()->count())->toBe(0)
        ->and(SessionFile::query()->count())->toBe(0);
    Http::assertNothingSent();

    // A tab still open on the deleted thread goes home with the outcome and does not reload into a 404.
    $this->actingAs($user)->get(route('threads.show', ['thread' => $thread->public_id]))
        ->assertRedirect(route('home'))
        ->assertSessionHas('success', 'The thread was deleted.');
    $this->actingAs($user)->get('/threads/nope0000')->assertNotFound();
    $this->actingAs(User::factory()->create())->get(route('threads.show', ['thread' => $thread->public_id]))->assertNotFound();
});

test('deleting a thread removes its session files and step images from disk', function () {
    Storage::fake('artifacts');
    $storePath = sys_get_temp_dir() . '/' . Str::uuid();
    config()->set('yak.threads.session_store_path', $storePath);
    [$thread, $other] = Thread::factory()->count(2)->create();

    foreach ([$thread, $other] as $each) {
        File::ensureDirectoryExists("{$storePath}/{$each->id}");
        Storage::disk('artifacts')->put(StepImages::path($each, 'a.png'), 'x');
    }

    app()->instance(ThreadSandbox::class, Mockery::mock(ThreadSandbox::class)->shouldReceive('destroy')->getMock());

    app(ThreadDeleter::class)->delete($thread);

    expect(File::isDirectory("{$storePath}/{$thread->id}"))->toBeFalse()
        ->and(File::isDirectory("{$storePath}/{$other->id}"))->toBeTrue();
    Storage::disk('artifacts')->assertMissing(StepImages::path($thread, 'a.png'));
    Storage::disk('artifacts')->assertExists(StepImages::path($other, 'a.png'));

    File::deleteDirectory($storePath);
});

test('deleting from the sidebar list leaves the person where they are', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->closed()->create();
    $other = Thread::factory()->create();
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('destroy')->once()->with(Mockery::any(), false);
    app()->instance(ThreadSandbox::class, $sandbox);

    $this->actingAs($user)->from(route('threads.show', $other))->delete(route('threads.destroy', $thread))->assertRedirect();

    expect(Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->exists())->toBeFalse();
});

test('a thread whose sandbox cannot be destroyed is kept', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('destroy')->once();
    app()->instance(ThreadSandbox::class, $sandbox);

    $this->actingAs($user)->delete(route('threads.destroy', $thread))->assertRedirect();

    expect(Thread::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and(ActionRun::query()->where('kind', ThreadActionRunsData::deleteKind($thread))->first())
        ->status->toBe('failed')
        ->message->toBe(ThreadSandboxNotDestroyed::SENTENCE);
});

test('a thread stays open when saving its work fails, and the page never shows the error text', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('destroy')->once()->andThrow(new RuntimeException('git push failed for ghs_secret_token'));
    app()->instance(ThreadSandbox::class, $sandbox);

    $this->actingAs($user)->post(route('threads.close', $thread))->assertRedirect();

    $run = ActionRun::query()->where('kind', 'thread.close')->firstOrFail();
    expect($thread->refresh()->status)->toBe(ThreadStatus::Open)
        ->and($run->status)->toBe('failed')
        ->and($run->message)->not->toContain('ghs_secret_token');
});

test('closing queues the work and the request calls nothing outside', function () {
    Queue::fake();
    Http::preventStrayRequests();
    $thread = Thread::factory()->create();

    $this->actingAs(User::factory()->create())->post(route('threads.close', $thread))->assertRedirect();
    $this->actingAs(User::factory()->create())->post(route('threads.close', $thread));

    Queue::assertPushed(CloseThreadJob::class, 1);
    expect($thread->refresh()->status)->toBe(ThreadStatus::Open);
});

test('a driver renames a thread and the title is trimmed', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['title' => 'Old title']);

    $this->actingAs($user)->patch(route('threads.title.update', $thread), ['title' => '  Fresh title  '])->assertRedirect();

    expect($thread->refresh()->title)->toBe('Fresh title');
});

test('a blank or overlong title is rejected', function (string $title) {
    $thread = Thread::factory()->create(['title' => 'Old title']);

    $this->actingAs(User::factory()->create())->patch(route('threads.title.update', $thread), ['title' => $title])->assertSessionHasErrors('title');

    expect($thread->refresh()->title)->toBe('Old title');
})->with(['empty' => '', 'whitespace' => '   ', 'too long' => str_repeat('a', 121)]);

test('a person a private thread is shared with can rename it, and a person it is not shared with gets 404', function () {
    $owner = User::factory()->create();
    $guest = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create(['title' => 'Old title']);
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);

    $this->actingAs(User::factory()->create())->patch(route('threads.title.update', $thread), ['title' => 'Hijacked'])->assertNotFound();

    expect($thread->refresh()->title)->toBe('Old title');

    $this->actingAs($guest)->patch(route('threads.title.update', $thread), ['title' => 'New'])->assertRedirect();

    expect($thread->refresh()->title)->toBe('New');
});
