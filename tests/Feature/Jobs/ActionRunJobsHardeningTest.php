<?php

use App\Actions\OpenConfigMigrationPullRequest;
use App\Channels\Linear\OAuthService;
use App\Enums\ClaudeAccountStatus;
use App\Exceptions\RepositoryActionRefused;
use App\Jobs\Repositories\OpenConfigMigrationPullRequestJob;
use App\Jobs\Settings\ConnectLinearJob;
use App\Jobs\Settings\ValidateClaudeAccountJob;
use App\Jobs\Threads\ApplyThreadCoOwnerDecisionJob;
use App\Models\ActionRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ThreadActionQueue;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

it('runs the decision of each person and each task in its own run', function (): void {
    Queue::fake();
    $thread = Thread::factory()->create();
    $first = User::factory()->create();
    $second = User::factory()->create();
    $queue = app(ThreadActionQueue::class);
    $headTask = YakTask::factory()->create(['thread_id' => $thread->id]);
    $otherTask = YakTask::factory()->create(['thread_id' => $thread->id]);

    $queue->decision($thread, $first, 'approve', ApplyThreadCoOwnerDecisionJob::APPROVE, taskId: $headTask->id);
    $queue->decision($thread, $first, 'approve', ApplyThreadCoOwnerDecisionJob::APPROVE, taskId: $headTask->id);
    $queue->decision($thread, $second, 'approve', ApplyThreadCoOwnerDecisionJob::APPROVE, taskId: $headTask->id);
    $queue->decision($thread, $first, 'approve', ApplyThreadCoOwnerDecisionJob::APPROVE, taskId: $otherTask->id);
    $queue->earlyWarning($thread, $first, 'decline', 'decline', taskId: $headTask->id);
    $queue->earlyWarning($thread, $second, 'decline', 'decline', taskId: $headTask->id);

    Queue::assertPushed(ApplyThreadCoOwnerDecisionJob::class, 3);
    expect(ActionRun::query()->pluck('kind')->sort()->values()->all())->toBe([
        "co-owner.approve:u{$first->id}:t{$headTask->id}",
        "co-owner.approve:u{$first->id}:t{$otherTask->id}",
        "co-owner.approve:u{$second->id}:t{$headTask->id}",
        "early-warning.decline:u{$first->id}:t{$headTask->id}",
        "early-warning.decline:u{$second->id}:t{$headTask->id}",
    ]);
});

it('never puts the text of a failed outside call on a repository action run', function (Throwable $exception): void {
    $repository = Repository::factory()->create();
    $run = ActionRuns::start($repository, OpenConfigMigrationPullRequestJob::KIND);
    $this->mock(OpenConfigMigrationPullRequest::class)->shouldReceive('handle')->andThrow($exception);
    Exceptions::fake();

    (new OpenConfigMigrationPullRequestJob($run->id))->handle();

    expect($run->fresh())->status->toBe('failed')->message->toBe('Something went wrong on our side. Try again.');
})->with([
    'a database error' => fn () => new QueryException('mysql', 'select * from secrets where token = ?', ['hunter2'], new RuntimeException('SQLSTATE[HY000] hunter2')),
    'a request error' => fn () => new RequestException(new Illuminate\Http\Client\Response(new Response(500, [], 'internal token ghs_secret'))),
]);

it('shows the sentence of a refusal written for the person', function (): void {
    $repository = Repository::factory()->create();
    $run = ActionRuns::start($repository, OpenConfigMigrationPullRequestJob::KIND);
    $this->mock(OpenConfigMigrationPullRequest::class)->shouldReceive('handle')->andThrow(new RepositoryActionRefused('This repository already has .yak/ files'));

    (new OpenConfigMigrationPullRequestJob($run->id))->handle();

    expect($run->fresh())->message->toBe('This repository already has .yak/ files');
});

it('does not repeat the text of a Linear failure on the run', function (): void {
    $user = User::factory()->create();
    $run = ActionRuns::start($user, ConnectLinearJob::RUN_KIND, $user);
    Http::fake(['*' => Http::response('{"error":"secret detail"}', 400)]);

    (new ConnectLinearJob('the-code', $user->id, $run->id))->handle(app(OAuthService::class));

    expect($run->fresh())->status->toBe('failed')->message->toBe('Linear did not accept the sign-in. Try again.');
});

it('does nothing in a job whose run already ended', function (): void {
    $user = User::factory()->create();
    $run = ActionRuns::start($user, ConnectLinearJob::RUN_KIND, $user);
    $run->fail('Yak stopped hearing from this job. Try again.');
    Http::preventStrayRequests();

    (new ConnectLinearJob('the-code', $user->id, $run->id))->handle(app(OAuthService::class));

    expect($run->fresh())->status->toBe('failed');
});

it('turns an account whose check crashed from checking into invalid, and keeps it out of the pickers', function (): void {
    $user = User::factory()->create();
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $user->id, 'status' => ClaudeAccountStatus::Checking, 'validated_at' => null]);
    $run = ActionRuns::start($user, ValidateClaudeAccountJob::runKind($account), $user);

    expect(ClaudeAccount::query()->checked()->whereKey($account->id)->exists())->toBeFalse()
        ->and(ClaudeAccount::query()->listed()->whereKey($account->id)->exists())->toBeTrue();

    (new ValidateClaudeAccountJob($account->id, $run->id))->failed(new RuntimeException('timed out'));

    expect($account->fresh())->status->toBe(ClaudeAccountStatus::Invalid)->last_error->not->toBeNull()
        ->and($run->fresh())->status->toBe('failed');
});

it('leaves the status of an account alone when a replacement secret fails to check', function (): void {
    $user = User::factory()->create();
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $user->id, 'status' => ClaudeAccountStatus::Active, 'validated_at' => now()]);
    $run = ActionRuns::start($user, ValidateClaudeAccountJob::runKind($account), $user);

    (new ValidateClaudeAccountJob($account->id, $run->id, replacementSecret: 'new-secret'))->failed(new RuntimeException('timed out'));

    expect($account->fresh()->status)->toBe(ClaudeAccountStatus::Active);
});
