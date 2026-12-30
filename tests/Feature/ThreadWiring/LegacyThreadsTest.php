<?php

use App\Enums\ThreadListFilter;
use App\Enums\ThreadSessionKind;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Jobs\RunFollowUpJob;
use App\Models\ClaudeAccount;
use App\Models\TaskAttachment;
use App\Models\TaskLog;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\FollowUpTaskFactory;
use App\Services\SessionStore\SessionSync;
use App\Services\Threads\LegacyConversation;
use App\Services\Threads\LegacyTaskThreads;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadList;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/** A finished request with two follow-ups and one pull request, from before threads. */
function wiringOldConversation(User $user): YakTask
{
    $attributes = ['thread_id' => null, 'repo' => 'acme/widgets'];
    $at = fn (int $day): array => ['created_at' => "2026-01-0{$day} 10:00:00", 'updated_at' => "2026-01-0{$day} 10:30:00", 'completed_at' => "2026-01-0{$day} 10:30:00"];
    $root = YakTask::factory()->success()->create([
        ...$attributes, ...$at(1), 'description' => 'Fix the login bug', 'author_name' => 'Ada Lovelace', 'started_by_user_id' => $user->id,
        'result_summary' => 'First **answer**', 'branch_name' => 'yak/login', 'session_id' => 'abc-session', 'pr_url' => 'https://github.com/acme/widgets/pull/12',
    ]);
    $first = YakTask::factory()->success()->create([...$attributes, ...$at(2), 'pr_url' => null, 'parent_task_id' => $root->id, 'description' => 'Also the logout', 'result_summary' => 'Second answer']);
    YakTask::factory()->success()->create([...$attributes, ...$at(3), 'pr_url' => 'https://github.com/acme/widgets/pull/12', 'parent_task_id' => $first->id, 'description' => 'And the signup', 'result_summary' => 'Third answer']);
    TaskLog::factory()->create(['yak_task_id' => $root->id]);

    return $root;
}

function wiringLegacyThread(User $user): Thread
{
    return app(LegacyTaskThreads::class)->convert(wiringOldConversation($user));
}

function wiringLegacyMigration(): void
{
    (require base_path('database/migrations/2026_12_09_020004_convert_legacy_tasks_to_threads.php'))->up();
}

/** @return ArrayObject<int, string> the messages of the reported exceptions */
function wiringReports(): ArrayObject
{
    $reported = new ArrayObject;
    app(ExceptionHandler::class)->reportable(function (RuntimeException $exception) use ($reported): bool {
        $reported->append($exception->getMessage());

        return false;
    });

    return $reported;
}

it('turns an old conversation into one closed thread that shows its history and never needs anybody', function (): void {
    $this->withoutVite();
    $user = User::factory()->create();
    $root = wiringOldConversation($user);

    $thread = app(LegacyTaskThreads::class)->convert($root);

    expect(app(LegacyTaskThreads::class)->convert($root->fresh())->id)->toBe($thread->id)
        ->and(Thread::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and($thread->status)->toBe(ThreadStatus::Closed)
        ->and($thread->is_legacy)->toBeTrue()
        ->and($thread->close_reason)->toBe('legacy')
        ->and($thread->visibility)->toBe(ThreadVisibility::Team)
        ->and($thread->branch)->toBe('yak/login')
        ->and($thread->created_at->toDateTimeString())->toBe('2026-01-01 10:00:00')
        ->and($thread->last_activity_at->toDateTimeString())->toBe('2026-01-03 10:30:00')
        ->and($thread->repositories()->sole()->pull_request_url)->toBe('https://github.com/acme/widgets/pull/12')
        ->and(YakTask::query()->where('thread_id', $thread->id)->count())->toBe(3)
        ->and($root->fresh()->updated_at->toDateTimeString())->toBe('2026-01-01 10:30:00');

    $conversation = LegacyConversation::for($thread);
    $times = array_column($conversation['answers'], 'at');
    $sorted = $times;
    sort($sorted);

    expect(array_column($conversation['messages'], 'text'))->toBe(['Fix the login bug', 'Also the logout', 'And the signup'])
        ->and($conversation['messages'][0]['authorName'])->toBe('Ada Lovelace')
        ->and($conversation['answers'])->toHaveCount(3)
        ->and($times)->toBe($sorted)
        ->and($conversation['answers'][0]['html'])->toContain('<strong>answer</strong>')
        ->and($conversation['answers'][0]['runTaskId'])->toBe($root->public_id);

    $this->actingAs($user)->get(route('threads.show', $thread))->assertOk()->assertInertia(fn ($page) => $page
        ->where('isLegacy', true)
        ->has('legacyAnswers', 3)
        ->where('legacyAnswers.0.runTaskId', $root->public_id)
        ->where('composer.state', 'legacy')
        ->has('messages', 3));

    $root->forceFill(['status' => 'awaiting_clarification'])->saveQuietly();

    expect(Thread::query()->listed()->whereKey($thread->id)->exists())->toBeTrue();

    foreach ([ThreadListFilter::Mine, ThreadListFilter::Closed] as $filter) {
        $list = ThreadList::for($user, $filter);
        expect($list['needsYou'])->toBe([], $filter->name)->and($list['needsYouCount'])->toBe(0, $filter->name);
    }

    expect(collect(ThreadList::for($user, ThreadListFilter::Closed)['threads'])->pluck('id'))->toContain($thread->public_id);

    $asking = YakTask::factory()->create(['thread_id' => null, 'repo' => 'acme/widgets', 'description' => 'Just asking']);
    $short = LegacyConversation::for(app(LegacyTaskThreads::class)->convert($asking));

    expect(array_column($short['messages'], 'text'))->toBe(['Just asking'])->and($short['answers'])->toBe([]);
});

it('continues a converted task in a new thread with its branch and session', function (): void {
    $this->withoutVite();
    Queue::fake();
    $this->mock(SessionSync::class)->shouldReceive('seedFromLegacyTranscript')->andReturn(true);
    $user = User::factory()->create();
    $root = wiringOldConversation($user);
    $legacy = app(LegacyTaskThreads::class)->convert($root);

    $child = app(FollowUpTaskFactory::class)->create($root->conversation()->last(), 'One more thing', 'linear', authorName: 'Grace');
    $new = app(ThreadFactory::class)->forTask($child);

    expect($new->id)->not->toBe($legacy->id)
        ->and($new->continued_from_thread_id)->toBe($legacy->id)
        ->and($new->isOpen())->toBeTrue()
        ->and($new->branch)->toBe('yak/login')
        ->and($new->visibility)->toBe(ThreadVisibility::Team)
        ->and($new->sessions()->where('session_id', 'abc-session')->where('kind', ThreadSessionKind::Main)->exists())->toBeTrue()
        ->and($root->fresh()->thread_id)->toBe($new->id);

    $this->actingAs($user)->get(route('threads.show', $legacy))->assertOk()
        ->assertInertia(fn ($page) => $page->has('legacyAnswers', 3)->has('messages', 3));
    $this->actingAs($user)->get(route('threads.show', $new))->assertOk()
        ->assertInertia(fn ($page) => $page->where('teleport.continuedFromThreadId', $legacy->public_id)->where('messages.0.text', 'One more thing'));
});

it('opens a new thread for a message sent to a legacy thread and keeps its files', function (): void {
    Queue::fake();
    Storage::fake('artifacts');
    $this->mock(SessionSync::class)->shouldReceive('seedFromLegacyTranscript')->andReturn(false);
    $user = User::factory()->create();
    $legacy = wiringLegacyThread($user);

    $response = $this->actingAs($user)->post(route('threads.messages.store', $legacy), [
        'message' => 'Also fix this one',
        'attachments' => [UploadedFile::fake()->image('second-bug.jpg')],
    ]);

    $new = Thread::query()->where('continued_from_thread_id', $legacy->id)->sole();
    $response->assertRedirect(route('threads.show', $new));
    Queue::assertPushed(RunFollowUpJob::class);
    $child = YakTask::query()->where('description', 'Also fix this one')->sole();

    expect($new->isOpen())->toBeTrue()
        ->and($child->attachments)->toHaveCount(1)
        ->and($child->attachments->first()->mime_type)->toBe('image/jpeg');
});

it('keeps no files sent to a legacy thread whose pull request is merged', function (): void {
    Queue::fake();
    Storage::fake('artifacts');
    $user = User::factory()->create();
    $legacy = wiringLegacyThread($user);
    YakTask::query()->where('thread_id', $legacy->id)->update(['pr_merged_at' => now()]);

    $this->actingAs($user)->post(route('threads.messages.store', $legacy), [
        'message' => 'too late',
        'attachments' => [UploadedFile::fake()->image('late.png')],
    ])->assertSessionHas('error');

    expect(TaskAttachment::count())->toBe(0)
        ->and(Storage::disk('artifacts')->allFiles())->toBe([]);
});

it('lets a person a private legacy thread is shared with send, hides it from a stranger and refuses a closed thread that is not legacy', function (): void {
    Queue::fake();
    $this->mock(SessionSync::class)->shouldReceive('seedFromLegacyTranscript')->andReturn(false);
    $owner = User::factory()->create();
    $legacy = wiringLegacyThread($owner);
    $legacy->forceFill(['visibility' => ThreadVisibility::Private])->save();
    $guest = User::factory()->create();
    ThreadShare::factory()->create(['thread_id' => $legacy->id, 'user_id' => $guest->id]);

    $this->actingAs(User::factory()->create())->post(route('threads.messages.store', $legacy), ['message' => 'Hi'])->assertNotFound();
    expect(Thread::query()->withoutGlobalScopes()->count())->toBe(1);

    assertReachesTheAction($this->actingAs($guest)->post(route('threads.messages.store', $legacy), ['message' => 'Hi']));

    $closed = Thread::factory()->closed()->create();
    $this->actingAs($owner)->post(route('threads.messages.store', $closed), ['message' => 'Hi'])->assertSessionHas('error');
});

it('lets only the owner send into a private continuation through the legacy thread', function (): void {
    Queue::fake();
    $this->mock(SessionSync::class)->shouldReceive('seedFromLegacyTranscript')->andReturn(false);
    $owner = User::factory()->create();
    ClaudeAccount::factory()->create(['owner_user_id' => $owner->id, 'is_default' => true]);
    $root = wiringOldConversation($owner);
    $legacy = app(LegacyTaskThreads::class)->convert($root);
    $child = app(FollowUpTaskFactory::class)->create($root->conversation()->last(), 'Continue', 'linear');
    $continuation = app(ThreadFactory::class)->forTask($child);
    $continuation->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id])->save();
    $tasks = YakTask::query()->withoutGlobalScopes()->count();

    $response = $this->actingAs(User::factory()->create())->postJson(route('threads.messages.store', $legacy), ['message' => 'Sneaky']);

    $response->assertStatus(422)->assertJsonPath('message', 'You cannot send messages to this thread.');
    expect($response->getContent())->not->toContain($continuation->public_id)
        ->and(YakTask::query()->withoutGlobalScopes()->count())->toBe($tasks)
        ->and(Thread::query()->withoutGlobalScopes()->count())->toBe(2);

    $this->actingAs($owner)->post(route('threads.messages.store', $legacy), ['message' => 'Go on'])
        ->assertRedirect(route('threads.show', $continuation));
});

it('answers sent and keeps one follow-up when opening the new thread fails', function (): void {
    Queue::fake();
    $this->mock(SessionSync::class)->shouldReceive('seedFromLegacyTranscript')->andThrow(new RuntimeException('transcript unreadable'));
    $user = User::factory()->create();
    $legacy = wiringLegacyThread($user);
    $before = YakTask::query()->count();
    $reported = wiringReports();

    $this->actingAs($user)->post(route('threads.messages.store', $legacy), ['message' => 'Please continue'])
        ->assertRedirect(route('threads.show', $legacy))->assertSessionHas('success');

    expect(YakTask::query()->count())->toBe($before + 1)->and($reported->getArrayCopy())->toBe(['transcript unreadable']);
});

it('gives finished and stale conversations a legacy thread in the migration and leaves live work alone', function (): void {
    $make = function (string $state, ?YakTask $parent = null, ?Thread $thread = null): YakTask {
        return YakTask::factory()->{$state}()->create(['thread_id' => $thread?->id, 'parent_task_id' => $parent?->id, 'repo' => 'acme/widgets']);
    };

    $waiting = $make('awaitingClarification');
    $done = $make('success');

    $staleRoot = $make('success');
    $staleFirst = $make('success', $staleRoot);
    $stale = $make('pending', $staleFirst);
    $stale->forceFill(['updated_at' => now()->subDays(30)])->saveQuietly();

    $recentRoot = $make('success');
    $recentFirst = $make('success', $recentRoot);
    $recentSecond = $make('pending', $recentFirst);

    $live = Thread::factory()->create();
    $liveRoot = $make('success', thread: $live);
    $liveLast = $make('success', $make('success', $liveRoot));
    $updatedAt = $liveLast->fresh()->updated_at;

    $private = Thread::factory()->private()->create();
    $privateFollowUp = $make('success', $make('success', thread: $private));

    $this->travel(1)->minute();
    wiringLegacyMigration();
    wiringLegacyMigration();

    foreach (['waiting' => $waiting, 'recent root' => $recentRoot, 'recent follow-up' => $recentFirst, 'recent last' => $recentSecond, 'private follow-up' => $privateFollowUp] as $name => $task) {
        expect($task->fresh()->thread_id)->toBeNull($name);
    }

    $closed = Thread::query()->withoutGlobalScopes()->findOrFail($done->fresh()->thread_id);
    $staleThread = Thread::query()->withoutGlobalScopes()->findOrFail($staleRoot->fresh()->thread_id);

    expect($closed->is_legacy)->toBeTrue()
        ->and($closed->isOpen())->toBeFalse()
        ->and($staleThread->is_legacy)->toBeTrue()
        ->and(YakTask::query()->where('thread_id', $staleThread->id)->count())->toBe(3)
        ->and($stale->fresh()->status->value)->toBe('pending')
        ->and(YakTask::query()->where('thread_id', $live->id)->count())->toBe(3)
        ->and($liveLast->fresh()->updated_at->equalTo($updatedAt))->toBeTrue()
        ->and(Thread::query()->withoutGlobalScopes()->count())->toBe(4);
});

it('reports a conversation that fails to convert and converts the others', function (): void {
    $bad = YakTask::factory()->success()->create(['thread_id' => null, 'repo' => 'acme/widgets']);
    $good = YakTask::factory()->success()->create(['thread_id' => null, 'repo' => 'acme/widgets']);
    Thread::creating(fn (Thread $thread) => $thread->legacy_root_task_id === $bad->id ? throw new RuntimeException('boom') : null);
    $reported = wiringReports();

    wiringLegacyMigration();

    expect($reported->getArrayCopy())->toBe(['boom'])
        ->and($bad->fresh()->thread_id)->toBeNull()
        ->and($good->fresh()->thread_id)->not->toBeNull();
});

it('leaves a conversation alone when one of its tasks already has a thread', function (): void {
    $root = wiringOldConversation(User::factory()->create());
    $followUp = YakTask::query()->where('parent_task_id', $root->id)->sole();
    $private = Thread::factory()->private()->create();
    $followUp->forceFill(['thread_id' => $private->id])->saveQuietly();

    expect(app(LegacyTaskThreads::class)->convert($root))->toBeNull();
    wiringLegacyMigration();

    expect(Thread::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and($followUp->fresh()->thread_id)->toBe($private->id)
        ->and($root->fresh()->thread_id)->toBeNull();
});
