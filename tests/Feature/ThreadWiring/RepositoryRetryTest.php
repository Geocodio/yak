<?php

use App\Enums\RepositorySetupStatus;
use App\Enums\ThreadStatus;
use App\Events\ThreadRepositoryChanged;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\RetryRepositorySetupJob;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Repos\RepositorySetupRetry;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\BusyRow;

beforeEach(function (): void {
    Queue::fake();
    $this->owner = User::factory()->create();
    $this->thread = Thread::factory()->create(['owner_user_id' => $this->owner->id]);
});

function wiringExtraRepository(Thread $thread, string $repo, RepositorySetupStatus $status): ThreadRepository
{
    return ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => $repo, 'setup_status' => $status, 'setup_error' => $status === RepositorySetupStatus::Failed ? 'boom' : null]);
}

it('retries a failed setup once and refuses a primary, a ready row and a closed thread', function (): void {
    Event::fake([ThreadRepositoryChanged::class]);
    $retry = app(RepositorySetupRetry::class);
    $row = wiringExtraRepository($this->thread, 'example/web', RepositorySetupStatus::Failed);

    expect($retry->retry($this->thread, $row))->toBeTrue()
        ->and($row->fresh()->setup_status)->toBe(RepositorySetupStatus::Pending)
        ->and($row->fresh()->setup_error)->toBeNull()
        ->and($retry->retry($this->thread, $row->fresh()))->toBeFalse();
    Queue::assertPushed(RetryRepositorySetupJob::class, 1);
    Queue::assertPushed(RetryRepositorySetupJob::class, fn (RetryRepositorySetupJob $job): bool => $job->afterCommit === true);
    Event::assertDispatched(ThreadRepositoryChanged::class, 1);

    $primary = ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'example/api', 'role' => 'primary']);
    $ready = wiringExtraRepository($this->thread, 'example/docs', RepositorySetupStatus::Ready);
    $failed = wiringExtraRepository($this->thread, 'example/closed', RepositorySetupStatus::Failed);

    foreach ([$primary, $ready] as $refused) {
        expect(fn () => $retry->retry($this->thread, $refused))
            ->toThrow(fn (ThreadActionRefused $refusal) => expect($refusal->errorCode)->toBe('nothing_to_retry')->and($refusal->getMessage())->toBe('Only a failed setup of an extra repository can be retried.'));
    }

    $this->thread->forceFill(['status' => ThreadStatus::Closed, 'closed_at' => now(), 'close_reason' => 'manual'])->save();

    expect(fn () => $retry->retry($this->thread->fresh(), $failed))
        ->toThrow(fn (ThreadActionRefused $refusal) => expect($refusal->errorCode)->toBe('thread_closed')->and($refusal->getMessage())->toBe('This thread is closed.'))
        ->and($failed->fresh()->setup_status)->toBe(RepositorySetupStatus::Failed);
    Queue::assertPushed(RetryRepositorySetupJob::class, 1);
});

it('answers busy when the row lock wait runs out', function (): void {
    $row = wiringExtraRepository($this->thread, 'example/web', RepositorySetupStatus::Failed);
    BusyRow::on(ThreadRepository::class, $row);

    expect(fn () => app(RepositorySetupRetry::class)->retry($this->thread, $row))
        ->toThrow(fn (HttpException $exception) => expect($exception->getStatusCode())->toBe(503))
        ->and($row->fresh()->setup_status)->toBe(RepositorySetupStatus::Failed);
    Queue::assertNothingPushed();
});

it('says on the web why nothing is retried and hides a private thread', function (): void {
    $primary = ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'example/api', 'role' => 'primary']);
    $ready = wiringExtraRepository($this->thread, 'example/web', RepositorySetupStatus::Ready);
    $pending = wiringExtraRepository($this->thread, 'example/docs', RepositorySetupStatus::Pending);
    $this->actingAs($this->owner);

    $this->postJson(route('threads.repositories.retry', [$this->thread, $primary]))->assertUnprocessable()->assertJsonValidationErrors(['repository' => 'Only an extra repository has a setup to retry.']);
    $this->postJson(route('threads.repositories.retry', [$this->thread, $ready]))->assertUnprocessable()->assertJsonValidationErrors(['repository' => 'Only a failed setup can be retried.']);
    $this->postJson(route('threads.repositories.retry', [$this->thread, $pending]))->assertRedirect();

    $failed = wiringExtraRepository($this->thread, 'example/lib', RepositorySetupStatus::Failed);
    $this->thread->forceFill(['visibility' => 'private'])->save();
    $this->actingAs(User::factory()->create())->postJson(route('threads.repositories.retry', [$this->thread, $failed]))->assertNotFound();

    expect($failed->fresh()->setup_status)->toBe(RepositorySetupStatus::Failed);
    Queue::assertNothingPushed();
});
