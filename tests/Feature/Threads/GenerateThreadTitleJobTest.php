<?php

use App\Ai\Agents\TaskTitleAgent;
use App\Enums\ThreadKind;
use App\Enums\ThreadTitleSource;
use App\Jobs\SendEmailAcknowledgmentJob;
use App\Jobs\Threads\GenerateThreadTitleJob;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadPlan;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\ChildSpawner;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    config(['yak.thread_title_writer.enabled' => true]);
});

function threadWithRequest(string $description = "Hi Yak,\nplease look at the invite limit", array $thread = []): Thread
{
    $thread = Thread::factory()->create(['title' => 'Hi Yak,', ...$thread]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'description' => $description]);

    return $thread;
}

it('gives a new thread a generated title', function () {
    TaskTitleAgent::fake(['  Raise the invite limit.  ']);
    $thread = threadWithRequest();

    GenerateThreadTitleJob::dispatchSync($thread->id, 'start');

    expect($thread->fresh())->title->toBe('Raise the invite limit')
        ->title_source->toBe(ThreadTitleSource::Generated)
        ->and(ThreadEvent::query()->where('type', 'action')->count())->toBe(0);
});

it('never changes a typed title', function (string $reason) {
    TaskTitleAgent::fake(['Something else']);
    $thread = threadWithRequest(thread: ['title' => 'My own name', 'title_source' => ThreadTitleSource::Typed]);
    ThreadPlan::factory()->create(['thread_id' => $thread->id]);

    GenerateThreadTitleJob::dispatchSync($thread->id, $reason);

    expect($thread->fresh())->title->toBe('My own name')->title_source->toBe(ThreadTitleSource::Typed);
    TaskTitleAgent::assertNeverPrompted();
})->with(['start', 'plan']);

it('marks a renamed thread as typed', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['owner_user_id' => $user->id, 'created_by_user_id' => $user->id]);

    $this->actingAs($user)->patch(route('threads.title.update', $thread), ['title' => 'Mine'])->assertRedirect();

    expect($thread->fresh())->title->toBe('Mine')->title_source->toBe(ThreadTitleSource::Typed);
});

it('makes the title again when a plan is proposed', function () {
    TaskTitleAgent::fake(['Export orders in the API and dashboard']);
    $thread = threadWithRequest(thread: ['title' => 'Raise the invite limit', 'title_source' => ThreadTitleSource::Generated]);
    ThreadPlan::factory()->create(['thread_id' => $thread->id, 'headline' => 'Add the export in the API and the dashboard']);

    GenerateThreadTitleJob::dispatchSync($thread->id, 'plan');

    expect($thread->fresh())->title->toBe('Export orders in the API and dashboard')
        ->title_source->toBe(ThreadTitleSource::Generated);
    TaskTitleAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Add the export in the API and the dashboard'));
    expect(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->sole()->payload)
        ->toMatchArray(['kind' => 'thread.renamed', 'from' => 'Raise the invite limit', 'text' => 'Export orders in the API and dashboard']);
});

it('does not title a thread twice at the start', function () {
    TaskTitleAgent::fake(['Second']);
    $thread = threadWithRequest(thread: ['title' => 'First', 'title_source' => ThreadTitleSource::Generated]);

    GenerateThreadTitleJob::dispatchSync($thread->id, 'start');

    expect($thread->fresh()->title)->toBe('First');
});

it('does nothing when the AI helpers are off', function () {
    config(['yak.thread_title_writer.enabled' => false]);
    TaskTitleAgent::fake(['Never used']);
    $thread = threadWithRequest();

    GenerateThreadTitleJob::dispatchSync($thread->id, 'start');

    expect($thread->fresh()->title)->toBe('Hi Yak,');
    TaskTitleAgent::assertNeverPrompted();
});

it('has the AI helpers off in the phpunit environment', function () {
    config(['yak.thread_title_writer.enabled' => (bool) env('YAK_THREAD_TITLE_WRITER_ENABLED', true)]);

    expect(config('yak.thread_title_writer.enabled'))->toBeFalse();
});

it('keeps the first line when the call fails', function () {
    TaskTitleAgent::fake(fn () => throw new RuntimeException('model down'));
    $thread = threadWithRequest();

    GenerateThreadTitleJob::dispatchSync($thread->id, 'start');

    expect($thread->fresh())->title->toBe('Hi Yak,')->title_source->toBe(ThreadTitleSource::FirstLine);
});

it('starts a title job for a new dashboard or channel thread but not for email', function () {
    Queue::fake();
    $slack = YakTask::factory()->create(['source' => 'slack']);
    $email = YakTask::factory()->create(['source' => 'email']);

    Queue::assertPushed(GenerateThreadTitleJob::class, fn (GenerateThreadTitleJob $job) => $job->threadId === $slack->fresh()->thread_id && $job->reason === 'start');
    Queue::assertNotPushed(GenerateThreadTitleJob::class, fn (GenerateThreadTitleJob $job) => $job->threadId === $email->fresh()->thread_id);
});

it('uses one title in the email acknowledgement and on the thread', function () {
    Mail::fake();
    TaskTitleAgent::fake(['Investigate Sentry error consumption']);
    $task = YakTask::factory()->create([
        'source' => 'email',
        'context' => json_encode(['email' => ['from' => 'jane@example.test', 'subject' => 'Fwd: Budget', 'message_id' => 'm1@example.test', 'instruction' => 'Hi Yak, look at this']]),
    ]);

    (new SendEmailAcknowledgmentJob([$task->id]))->handle();

    $thread = Thread::query()->withoutGlobalScopes()->findOrFail($task->fresh()->thread_id);
    expect($task->fresh()->title)->toBe('Investigate Sentry error consumption')
        ->and($thread)->title->toBe('Investigate Sentry error consumption')
        ->title_source->toBe(ThreadTitleSource::Generated);
    TaskTitleAgent::assertPrompted(fn () => true);
});

it('keeps a typed title when the email acknowledgement has its own', function () {
    Mail::fake();
    TaskTitleAgent::fake(['Generated']);
    $task = YakTask::factory()->create([
        'source' => 'email',
        'context' => json_encode(['email' => ['from' => 'jane@example.test', 'subject' => 'Budget', 'message_id' => 'm2@example.test', 'instruction' => 'Look']]),
    ]);
    Thread::query()->withoutGlobalScopes()->whereKey($task->fresh()->thread_id)->update(['title' => 'Typed', 'title_source' => ThreadTitleSource::Typed]);

    (new SendEmailAcknowledgmentJob([$task->id]))->handle();

    expect(Thread::query()->withoutGlobalScopes()->findOrFail($task->fresh()->thread_id)->title)->toBe('Typed');
});

it('gives a sub-thread the title from the plan', function () {
    $parent = Thread::factory()->create();

    $fromPlan = app(ChildSpawner::class)->spawn($parent, 'fix-dst-bug', "Requested by Jane Cooper. Linear: ACME-1 (https://example.test)\nrest", ThreadKind::Implement, null, title: 'Fix the daylight saving bug');
    $fromName = app(ChildSpawner::class)->spawn($parent, 'invite-limit', "Requested by Jane Cooper. Linear: ACME-1\nrest", ThreadKind::Implement, null);

    expect($fromPlan->title)->toBe('Fix the daylight saving bug')
        ->and($fromName->title)->toBe('Invite Limit');
});
