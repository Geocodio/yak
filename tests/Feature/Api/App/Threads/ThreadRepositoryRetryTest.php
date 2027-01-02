<?php

use App\Enums\RepositorySetupStatus;
use App\Enums\ThreadStatus;
use App\Jobs\RetryRepositorySetupJob;
use App\Models\ThreadRepository;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BusyRow;
use Tests\Support\ContractFixture;

beforeEach(function () {
    Queue::fake();
    $owner = User::factory()->create(['name' => 'Test person']);
    $this->thread = privateThreadOf($owner, ['repo' => 'example/api']);
    $this->row = ThreadRepository::factory()->changes()->create(['thread_id' => $this->thread->id, 'repo' => 'example/web', 'setup_status' => RepositorySetupStatus::Failed, 'setup_error' => 'boom']);
    $headers = phoneHeadersFor($owner);
    $this->retry = fn (int|string $row) => $this->postJson(appThreadPath($this->thread, "/repositories/{$row}/retry"), [], $headers);
});

it('retries a failed setup once', function () {
    $response = ($this->retry)($this->row->id)->assertOk()->assertExactJson(['status' => 'retrying']);
    ($this->retry)($this->row->id)->assertOk()->assertExactJson(['status' => 'retrying']);

    ContractFixture::assertMatches('app', 'thread-repository-retry', $response->json());
    expect($this->row->fresh()->setup_status)->toBe(RepositorySetupStatus::Pending);
    Queue::assertPushed(RetryRepositorySetupJob::class, 1);
});

it('refuses what cannot be retried', function () {
    $primary = ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'example/api', 'role' => 'primary']);
    $ready = ThreadRepository::factory()->changes()->create(['thread_id' => $this->thread->id, 'repo' => 'example/docs', 'setup_status' => RepositorySetupStatus::Ready]);

    foreach ([$primary, $ready] as $row) {
        ($this->retry)($row->id)->assertStatus(409)->assertExactJson(['error' => 'nothing_to_retry', 'message' => 'Only a failed setup of an extra repository can be retried.']);
    }

    $this->thread->forceFill(['status' => ThreadStatus::Closed, 'closed_at' => now(), 'close_reason' => 'manual'])->save();
    ($this->retry)($this->row->id)->assertStatus(409)->assertJsonPath('error', 'thread_closed')->assertJsonPath('message', 'This thread is closed.');

    Queue::assertNothingPushed();
});

it('does not find the repository of another thread', function () {
    // Factory rows belong to a new thread of their own.
    $other = ThreadRepository::factory()->changes()->create(['repo' => 'example/web', 'setup_status' => RepositorySetupStatus::Failed]);

    $missing = ($this->retry)(999999)->assertNotFound();
    ($this->retry)($other->id)->assertNotFound()->assertExactJson($missing->json());
    ($this->retry)('abc')->assertNotFound();

    expect($other->fresh()->setup_status)->toBe(RepositorySetupStatus::Failed);
    Queue::assertNothingPushed();
});

it('answers busy when the lock wait runs out', function () {
    $busy = BusyRow::on(ThreadRepository::class, $this->row);

    ($this->retry)($this->row->id)->assertStatus(503)->assertJsonPath('error', 'unavailable');
    expect($this->row->fresh()->setup_status)->toBe(RepositorySetupStatus::Failed);

    $busy->busy = false;
    ($this->retry)($this->row->id)->assertOk();
});
