<?php

use App\Ai\Agents\TaskTitleAgent;
use App\Enums\TaskMode;
use App\Enums\ThreadKind;
use App\Enums\ThreadTitleSource;
use App\Jobs\SendEmailAcknowledgmentJob;
use App\Jobs\Threads\GenerateThreadTitleJob;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadPlan;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadStarter;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

function wiringTitledThread(array $attributes = []): Thread
{
    $thread = Thread::factory()->create(['title' => 'Hi Yak,', ...$attributes]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'description' => "Hi Yak,\nplease look at the invite limit"]);

    return $thread;
}

function wiringEmailTask(string $messageId): YakTask
{
    return YakTask::factory()->create([
        'source' => 'email',
        'context' => json_encode(['email' => ['from' => 'jane@example.test', 'subject' => 'Fwd: Budget', 'message_id' => $messageId, 'instruction' => 'Hi Yak, look at this']]),
    ]);
}

it('titles a new thread once, again for its plan, and keeps the first line when the call fails', function (): void {
    expect(config('yak.thread_title_writer.enabled'))->toBeFalse();
    $thread = wiringTitledThread();
    TaskTitleAgent::fake(['Never used']);
    GenerateThreadTitleJob::dispatchSync($thread->id, 'start');
    TaskTitleAgent::assertNeverPrompted();
    expect($thread->fresh()->title)->toBe('Hi Yak,');

    config(['yak.thread_title_writer.enabled' => true]);
    TaskTitleAgent::fake(['  Raise the invite limit.  ']);
    GenerateThreadTitleJob::dispatchSync($thread->id, 'start');

    expect($thread->fresh())->title->toBe('Raise the invite limit')
        ->title_source->toBe(ThreadTitleSource::Generated)
        ->and(ThreadEvent::query()->where('type', 'action')->count())->toBe(0);

    TaskTitleAgent::fake(['Ignored at a repeated start', 'Export orders in the API and dashboard']);
    GenerateThreadTitleJob::dispatchSync($thread->id, 'start');
    expect($thread->fresh()->title)->toBe('Raise the invite limit');

    ThreadPlan::factory()->create(['thread_id' => $thread->id, 'headline' => 'Add the export in the API and the dashboard']);
    GenerateThreadTitleJob::dispatchSync($thread->id, 'plan');

    expect($thread->fresh())->title->toBe('Export orders in the API and dashboard')
        ->title_source->toBe(ThreadTitleSource::Generated)
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->sole()->payload)
        ->toMatchArray(['kind' => 'thread.renamed', 'from' => 'Raise the invite limit', 'text' => 'Export orders in the API and dashboard']);
    TaskTitleAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Add the export in the API and the dashboard'));

    TaskTitleAgent::fake(fn () => throw new RuntimeException('model down'));
    $failing = wiringTitledThread();
    GenerateThreadTitleJob::dispatchSync($failing->id, 'start');

    expect($failing->fresh())->title->toBe('Hi Yak,')->title_source->toBe(ThreadTitleSource::FirstLine);
});

it('never changes a title that a person typed', function (): void {
    config(['yak.thread_title_writer.enabled' => true]);
    TaskTitleAgent::fake(['Something else']);
    $user = User::factory()->create();
    $thread = wiringTitledThread(['owner_user_id' => $user->id, 'created_by_user_id' => $user->id]);
    ThreadPlan::factory()->create(['thread_id' => $thread->id]);

    $this->actingAs($user)->patch(route('threads.title.update', $thread), ['title' => 'My own name'])->assertRedirect();
    expect($thread->fresh())->title->toBe('My own name')->title_source->toBe(ThreadTitleSource::Typed);

    foreach (['start', 'plan'] as $reason) {
        GenerateThreadTitleJob::dispatchSync($thread->id, $reason);
        expect($thread->fresh()->title)->toBe('My own name', $reason);
    }

    TaskTitleAgent::assertNeverPrompted();

    $private = Thread::factory()->private()->create(['title' => 'Private name']);
    $this->actingAs($user)->patch(route('threads.title.update', $private), ['title' => 'Taken over'])->assertNotFound();
    expect($private->fresh()->title)->toBe('Private name');
});

it('queues a title for a channel thread but not for email', function (): void {
    config(['yak.thread_title_writer.enabled' => true]);
    Queue::fake();
    $slack = YakTask::factory()->create(['source' => 'slack']);
    $email = YakTask::factory()->create(['source' => 'email']);

    Queue::assertPushed(GenerateThreadTitleJob::class, fn (GenerateThreadTitleJob $job) => $job->threadId === $slack->fresh()->thread_id && $job->reason === 'start');
    Queue::assertNotPushed(GenerateThreadTitleJob::class, fn (GenerateThreadTitleJob $job) => $job->threadId === $email->fresh()->thread_id);
});

it('uses one title in the email acknowledgement and on the thread, unless a person typed one', function (): void {
    config(['yak.thread_title_writer.enabled' => true]);
    Mail::fake();
    TaskTitleAgent::fake(['Investigate Sentry error consumption', 'Generated']);
    $task = wiringEmailTask('m1@example.test');

    (new SendEmailAcknowledgmentJob([$task->id]))->handle();

    expect($task->fresh()->title)->toBe('Investigate Sentry error consumption')
        ->and(Thread::query()->withoutGlobalScopes()->findOrFail($task->fresh()->thread_id))
        ->title->toBe('Investigate Sentry error consumption')
        ->title_source->toBe(ThreadTitleSource::Generated);

    $typed = wiringEmailTask('m2@example.test');
    Thread::query()->withoutGlobalScopes()->whereKey($typed->fresh()->thread_id)->update(['title' => 'Typed', 'title_source' => ThreadTitleSource::Typed]);

    (new SendEmailAcknowledgmentJob([$typed->id]))->handle();

    expect(Thread::query()->withoutGlobalScopes()->findOrFail($typed->fresh()->thread_id)->title)->toBe('Typed');
});

it('gives a sub-thread the title from the plan, else one from its name', function (): void {
    $parent = Thread::factory()->create();
    $spawn = fn (string $name, ?string $title): Thread => app(ChildSpawner::class)->spawn($parent, $name, "Requested by Jane Cooper. Linear: ACME-1\nrest", ThreadKind::Implement, null, title: $title);

    expect($spawn('fix-dst-bug', 'Fix the daylight saving bug')->title)->toBe('Fix the daylight saving bug')
        ->and($spawn('invite-limit', null)->title)->toBe('Invite Limit');
});

it('titles a thread without attachment tokens and strips them from existing titles', function (): void {
    Queue::fake();
    config(['yak.default_model' => 'opus']);
    Repository::factory()->create(['slug' => 'acme/widgets']);
    $user = User::factory()->create();
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id]);

    $started = app(ThreadStarter::class)->start($user, 'acme/widgets', TaskMode::Fix, "Fix this tooltip [Image #1]\nmore", null, null);
    $fromTask = app(ThreadFactory::class)->forTask(YakTask::factory()->create(['repo' => 'acme/widgets', 'description' => 'Fix the overlay [Image #1] please']));

    expect($started->title)->toBe('Fix this tooltip')->and($fromTask->title)->toBe('Fix the overlay please');

    $tokened = Thread::factory()->create(['title' => 'Fix this tooltip on the apikey page [Image #1]']);
    $plain = Thread::factory()->create(['title' => 'Fix the login redirect']);

    (require database_path('migrations/2026_11_13_201803_strip_attachment_tokens_from_thread_titles.php'))->up();

    expect($tokened->refresh()->title)->toBe('Fix this tooltip on the apikey page')
        ->and($plain->refresh()->title)->toBe('Fix the login redirect');
});
