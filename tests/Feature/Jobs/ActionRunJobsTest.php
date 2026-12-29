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

function infraMigrateConfig(Throwable $failure): ActionRun
{
    $run = ActionRuns::start(Repository::factory()->create(), OpenConfigMigrationPullRequestJob::KIND);
    test()->mock(OpenConfigMigrationPullRequest::class)->shouldReceive('handle')->andThrow($failure);

    (new OpenConfigMigrationPullRequestJob($run->id))->handle();

    return $run->fresh();
}

function infraConnectLinear(ActionRun $run, User $user): void
{
    (new ConnectLinearJob('the-code', $user->id, $run->id))->handle(app(OAuthService::class));
}

it('runs the decision of each person and each task in its own run', function () {
    Queue::fake();
    $thread = Thread::factory()->create();
    [$first, $second] = User::factory()->count(2)->create();
    [$head, $other] = YakTask::factory()->count(2)->create(['thread_id' => $thread->id]);
    $queue = app(ThreadActionQueue::class);

    foreach ([[$first, $head], [$first, $head], [$second, $head], [$first, $other]] as [$user, $task]) {
        $queue->decision($thread, $user, 'approve', ApplyThreadCoOwnerDecisionJob::APPROVE, taskId: $task->id);
    }
    $queue->earlyWarning($thread, $first, 'decline', 'decline', taskId: $head->id);
    $queue->earlyWarning($thread, $second, 'decline', 'decline', taskId: $head->id);

    Queue::assertPushed(ApplyThreadCoOwnerDecisionJob::class, 3);
    expect(ActionRun::query()->pluck('kind')->all())->toEqualCanonicalizing([
        "co-owner.approve:u{$first->id}:t{$head->id}",
        "co-owner.approve:u{$first->id}:t{$other->id}",
        "co-owner.approve:u{$second->id}:t{$head->id}",
        "early-warning.decline:u{$first->id}:t{$head->id}",
        "early-warning.decline:u{$second->id}:t{$head->id}",
    ]);
});

it('never puts the text of an unexpected failure on a repository action run', function (Throwable $failure) {
    Exceptions::fake();

    expect(infraMigrateConfig($failure))->status->toBe('failed')->message->toBe('Something went wrong on our side. Try again.');
    Exceptions::assertReported($failure::class);
})->with([
    'a database error' => fn () => new QueryException('mysql', 'select * from secrets where token = ?', ['hunter2'], new RuntimeException('SQLSTATE[HY000] hunter2')),
    'a request error' => fn () => new RequestException(new Illuminate\Http\Client\Response(new Response(500, [], 'internal token ghs_secret'))),
]);

it('shows the sentence of a refusal written for the person', function () {
    expect(infraMigrateConfig(new RepositoryActionRefused('This repository already has .yak/ files')))
        ->status->toBe('failed')->message->toBe('This repository already has .yak/ files');
});

it('does not repeat the text of a Linear failure on the run', function () {
    $user = User::factory()->create();
    $run = ActionRuns::start($user, ConnectLinearJob::RUN_KIND, $user);
    Http::fake(['api.linear.app/*' => Http::response('{"error":"secret detail"}', 400)]);

    infraConnectLinear($run, $user);

    expect($run->fresh())->status->toBe('failed')->message->toBe('Linear did not accept the sign-in. Try again.');
});

it('asks Linear nothing for a run that already ended', function () {
    $user = User::factory()->create();
    $run = ActionRuns::start($user, ConnectLinearJob::RUN_KIND, $user);
    $run->fail('Yak stopped hearing from this job. Try again.');
    Http::fake(['api.linear.app/*' => Http::response([], 400)]);

    infraConnectLinear($run, $user);

    Http::assertNothingSent();
    expect($run->fresh()->message)->toBe('Yak stopped hearing from this job. Try again.');
});

it('turns an account whose check crashed from checking into invalid', function () {
    $user = User::factory()->create();
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $user->id, 'status' => ClaudeAccountStatus::Checking, 'validated_at' => null]);
    $run = ActionRuns::start($user, ValidateClaudeAccountJob::runKind($account), $user);

    expect(ClaudeAccount::query()->checked()->whereKey($account->id)->exists())->toBeFalse()
        ->and(ClaudeAccount::query()->listed()->whereKey($account->id)->exists())->toBeTrue();

    (new ValidateClaudeAccountJob($account->id, $run->id))->failed(new RuntimeException('timed out'));

    expect($account->fresh())->status->toBe(ClaudeAccountStatus::Invalid)
        ->last_error->toBe('Yak could not finish checking this key. Check it again by replacing the secret.')
        ->and($run->fresh()->status)->toBe('failed');
});

it('leaves the status of an account alone when a replacement secret fails to check', function () {
    $user = User::factory()->create();
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $user->id, 'status' => ClaudeAccountStatus::Active, 'validated_at' => now()]);
    $run = ActionRuns::start($user, ValidateClaudeAccountJob::runKind($account), $user);

    (new ValidateClaudeAccountJob($account->id, $run->id, replacementSecret: 'new-secret'))->failed(new RuntimeException('timed out'));

    expect($account->fresh())->status->toBe(ClaudeAccountStatus::Active)->last_error->toBeNull();
});
