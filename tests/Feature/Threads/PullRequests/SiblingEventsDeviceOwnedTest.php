<?php

use App\Enums\HeldEventKind;
use App\Enums\TaskRunKind;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadVisibility;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Jobs\Threads\StartRepositoryTurnJob;
use App\Mail\ThreadNoticeMail;
use App\Models\HeldThreadEvent;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Teleport\HeldEvents;
use App\Services\Threads\PullRequests\RepositoryCiRetry;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Mail::fake();
    Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'acme/web']);
    $this->thread = Thread::factory()->create(['owner_side' => ThreadOwnerSide::Device]);
    YakTask::factory()->create(['thread_id' => $this->thread->id]);
    $this->web = ThreadRepository::factory()->for($this->thread)->changes()->withPullRequest(12)->create(['repo' => 'acme-web', 'branch' => 'yak/x']);
});

it('holds a sibling CI failure while a device owns the thread', function () {
    app(RepositoryCiRetry::class)->handleResult($this->web, false, 'lint failed', 'abc');

    Queue::assertNotPushed(RetryRepositoryCiJob::class);
    $event = HeldThreadEvent::query()->where('thread_id', $this->thread->id)->sole();
    expect($event->kind)->toBe(HeldEventKind::CiFailed)
        ->and($event->title)->toContain('acme/web#12')
        ->and($event->pull_request_url)->toBe($this->web->pull_request_url);
});

it('holds a sibling comment while a device owns the thread', function () {
    $turns = $this->mock(ThreadTurns::class);
    $turns->shouldNotReceive('start');
    $turns->shouldNotReceive('steer');

    (new StartRepositoryTurnJob($this->web->id, 'Repository: acme/web. Rename it.', 5))->handle($turns, app(HeldEvents::class));

    $event = HeldThreadEvent::query()->where('thread_id', $this->thread->id)->sole();
    expect($event->kind)->toBe(HeldEventKind::ReviewComment)->and($event->title)->toContain('acme/web#12');
});

it('names the repo in the held-event notice of a private thread, unless it read a sensitive connection', function (bool $isSensitive) {
    $owner = User::factory()->create();
    $this->thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id])->save();
    $isSensitive && readsSensitiveConnection($this->thread);

    app(RepositoryCiRetry::class)->handleResult($this->web, false, 'lint failed', 'abc');

    Mail::assertSent(ThreadNoticeMail::class, fn (ThreadNoticeMail $mail): bool => str_contains($mail->render(), 'acme/web#12') !== $isSensitive);
})->with(['private' => false, 'sensitive' => true]);

it('starts a sibling comment turn as a repository event run', function () {
    $this->thread->forceFill(['owner_side' => ThreadOwnerSide::Yak])->save();
    $turns = $this->mock(ThreadTurns::class);
    $turns->shouldReceive('start')->once()->withArgs(fn ($task, $prompt, $driver, $model, $kind) => $kind === TaskRunKind::RepositoryEvent);

    (new StartRepositoryTurnJob($this->web->id, 'Repository: acme/web. Rename it.', 5))->handle($turns, app(HeldEvents::class));
});
