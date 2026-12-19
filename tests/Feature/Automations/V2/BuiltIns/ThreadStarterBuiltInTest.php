<?php

use App\Enums\TaskMode;
use App\Enums\ThreadSource;
use App\Jobs\RunYakJob;
use App\Models\ClaudeAccount;
use App\Models\FlakyTestClaim;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadStarter;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/widgets']);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $this->user->id]);
    config(['yak.default_model' => 'opus']);
    Queue::fake();
});

it('starts a thread whose task keeps the source, the external id, the context and the responsible person of a built-in job', function () {
    $thread = app(ThreadStarter::class)->start(
        $this->user, 'acme/widgets', TaskMode::Fix, 'Fix flaky test: AlphaTest', null, null,
        source: ThreadSource::Automation,
        taskSource: 'flaky-test',
        externalId: 'flaky-test:commit:abc',
        context: ['commit_sha' => 'abc'],
        responsible: $this->user,
    );

    $task = $thread->tasks()->sole();
    expect($task->source)->toBe('flaky-test')
        ->and($task->external_id)->toBe('flaky-test:commit:abc')
        ->and(json_decode((string) $task->context, true))->toBe(['commit_sha' => 'abc'])
        ->and($task->responsible_user_id)->toBe($this->user->id)
        ->and($task->responsible_name)->toBe($this->user->name)
        ->and($thread->source)->toBe(ThreadSource::Automation);
    Queue::assertPushed(RunYakJob::class, fn (RunYakJob $job) => $job->task->is($task));
});

it('writes the claim in the transaction of the thread and its task, so a failed claim leaves neither', function () {
    $start = fn (Closure $claim) => app(ThreadStarter::class)->start($this->user, 'acme/widgets', TaskMode::Fix, 'Fix it', null, null, taskSource: 'flaky-test', claim: $claim);

    $thread = $start(fn (YakTask $task) => FlakyTestClaim::create(['repo' => 'acme/widgets', 'test_class' => 'AlphaTest', 'yak_task_id' => $task->id, 'created_at' => now()]));

    expect(FlakyTestClaim::query()->where('yak_task_id', $thread->tasks()->sole()->id)->exists())->toBeTrue();

    expect(fn () => $start(fn (YakTask $task) => throw new RuntimeException('lost the race')))->toThrow(RuntimeException::class, 'lost the race');
    expect(YakTask::query()->where('source', 'flaky-test')->count())->toBe(1);
});

it('starts exactly as before when none of the new arguments is given', function () {
    $thread = app(ThreadStarter::class)->start($this->user, 'acme/widgets', TaskMode::Fix, 'Fix the login bug', null, null);

    $task = $thread->tasks()->sole();
    expect($task->source)->toBe('dashboard')->and($task->external_id)->toStartWith('DASH-')->and($task->context)->toBeNull()->and($task->responsible_user_id)->toBeNull();
});
