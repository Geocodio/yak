<?php

use App\Actions\RecordPullRequestOutcome;
use App\DataTransferObjects\TaskStop;
use App\Enums\StopKind;
use App\Enums\TaskStatus;
use App\Jobs\HandleEndedFixJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RetryYakJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Models\CiFailureClaim;
use App\Models\FlakyTestClaim;
use App\Models\GitHubInstallationToken;
use App\Models\Prompt;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CiFailure\CiFailureTaskCreator;
use App\Services\CiFailure\KnownCiFixes;
use App\Services\DefaultBranchCi;
use App\Services\Threads\PullRequests\AskToFix;
use App\Services\Threads\PullRequests\CiCheckDetails;
use App\Services\Threads\PullRequests\RepositoryCiRetry;
use App\YakPromptBuilder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const TASKS_G3_FIX_URL = 'https://github.com/acme/widgets/pull/3305';
const TASKS_G3_AUDIT = "## Security Audit (https://github.com/acme/widgets/actions/runs/1/job/2)\n\nFound 1 advisory";

beforeEach(function (): void {
    Queue::fake();
    config()->set('yak.channels.github.installation_id', 99999);
    config()->set('yak.max_attempts', 2);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test_token', 'expires_at' => now()->addWeek()]);
    $this->repository = Repository::factory()->create(['slug' => 'org/widgets', 'github_full_name' => 'acme/widgets', 'default_branch' => 'main', 'ci_system' => 'github_actions']);
    // The default branch passed its last run, from before the advisory came out.
    Http::fake([
        '*commits/yak/fix/check-runs*' => fn () => ($this->onBranch ?? null)?->__invoke() ?? Http::response(['check_runs' => [['id' => 1, 'name' => 'Security Audit', 'conclusion' => 'failure', 'html_url' => 'https://github.com/acme/widgets/actions/runs/1/job/2', 'output' => ['summary' => str_repeat('Checking a package. ', 50) . 'lodash is vulnerable']]]]),
        '*commits/main/check-runs*' => fn () => Http::response(['check_runs' => [['id' => 2, 'name' => 'Security Audit', 'conclusion' => $this->onDefaultBranch ?? 'success']]]),
        '*compare/main...*' => fn () => Http::response(['behind_by' => $this->behindBy ?? 0]),
        '*branches/main' => Http::response(['commit' => ['sha' => 'default-sha-1']]),
        '*pulls/7/update-branch' => Http::response([], 202),
        '*pulls/7' => Http::response([], 404),
    ]);
});

/** Runs the job that a look at the waits queued for a branch whose fix ended. */
function tasksG3RunEndedFixJob(): void
{
    app(DefaultBranchCi::class)->unparkReadyTasks(test()->repository);
    $job = unserialize(serialize(Queue::pushed(HandleEndedFixJob::class)->sole()));
    app()->call($job->handle(...));
}

/** @param  array<string, mixed>  $task */
function tasksG3Fix(array $task = [], array $claim = []): YakTask
{
    $fix = YakTask::factory()->running()->create(['repo' => 'org/widgets', 'source' => CiFailureTaskCreator::SOURCE, 'thread_id' => Thread::factory(), ...$task]);
    CiFailureClaim::factory()->create(['repo' => 'org/widgets', 'job_name' => 'Security Audit', 'yak_task_id' => $fix->id, ...$claim]);

    return $fix;
}

function tasksG3Row(array $checks = ['Security Audit']): ThreadRepository
{
    return ThreadRepository::factory()->for(Thread::factory())->changes()->withPullRequest(7)->create([
        'repo' => 'org/widgets', 'branch' => 'yak/fix', 'pull_request_state' => 'open', 'last_pushed_sha' => 'yak/fix', 'ci_status' => 'failing',
        'ci_checks' => array_map(fn (string $name): array => ['name' => $name, 'state' => 'failing', 'testClasses' => []], $checks),
    ]);
}

function tasksG3Red(ThreadRepository $row): ThreadRepository
{
    app(RepositoryCiRetry::class)->handleResult($row, false, TASKS_G3_AUDIT, 'yak/fix');

    return $row->refresh();
}

it('finds the fix that works or has an open pull request, and none that ended', function (array $task, ?string $state): void {
    tasksG3Fix($task);

    expect((app(KnownCiFixes::class)->forRow(tasksG3Row())['Security Audit'] ?? null)?->state)->toBe($state);
})->with([
    'at work' => [[], 'working'],
    'open pull request' => [['status' => TaskStatus::Success, 'pr_url' => TASKS_G3_FIX_URL], 'open'],
    'merged' => [['status' => TaskStatus::Success, 'pr_url' => TASKS_G3_FIX_URL, 'pr_merged_at' => now()], null],
    'closed unmerged' => [['status' => TaskStatus::Success, 'pr_url' => TASKS_G3_FIX_URL, 'pr_closed_at' => now()], null],
    'failed' => [['status' => TaskStatus::Failed], null],
]);

it('matches a test job by its test classes, and only when every failing class is being fixed', function (): void {
    $output = fn (string ...$classes): string => "## Tests (https://github.com/acme/widgets/actions/runs/1/job/3)\n\n" . implode("\n", array_map(fn (string $class): string => "   FAILED  {$class} > it works", $classes));
    $flaky = YakTask::factory()->running()->create(['repo' => 'org/widgets', 'source' => 'flaky-test', 'thread_id' => Thread::factory()]);
    FlakyTestClaim::factory()->create(['repo' => 'org/widgets', 'test_class' => 'Tests\Feature\ReportTest', 'yak_task_id' => $flaky->id]);
    $covering = fn (string $text): array => array_keys(app(KnownCiFixes::class)->covering('org/widgets', CiCheckDetails::build([], $text), null));

    expect($covering($output('Tests\Feature\ReportTest')))->toBe(['Tests'])
        ->and($covering($output('Tests\Feature\ReportTest', 'Tests\Feature\OtherTest')))->toBe([]);
});

it('matches no fix for a check that was stored before its test names were read', function (): void {
    tasksG3Fix();
    $row = tasksG3Row();
    $row->update(['ci_checks' => [['name' => 'Security Audit', 'state' => 'failing']]]);

    expect(app(KnownCiFixes::class)->forRow($row))->toBe([]);
});

it('matches no fix for a job whose log could not be read', function (): void {
    tasksG3Fix();
    $checks = fn (string $log): array => CiCheckDetails::build([], "## Security Audit (https://github.com/acme/widgets/actions/runs/1/job/2){$log}");

    expect(app(KnownCiFixes::class)->covering('org/widgets', $checks(''), null))->toBe([])
        ->and(app(KnownCiFixes::class)->covering('org/widgets', $checks("\n\nFound 1 advisory"), null))->toHaveKey('Security Audit');
});

it('never lets the thread of a fix wait for another fix', function (): void {
    tasksG3Fix();
    $row = tasksG3Row();
    YakTask::factory()->create(['repo' => 'org/widgets', 'source' => CiFailureTaskCreator::SOURCE, 'thread_id' => $row->thread_id]);

    expect(app(KnownCiFixes::class)->forRow($row))->toBe([]);
});

it('never lets a thread wait for its own pull request, which another job found to cover the check', function (): void {
    $row = tasksG3Row();
    YakTask::factory()->create(['repo' => 'org/widgets', 'source' => 'manual', 'status' => TaskStatus::Success, 'pr_url' => TASKS_G3_FIX_URL, 'thread_id' => $row->thread_id]);
    tasksG3Fix(['status' => TaskStatus::Success], ['skipped_pr_url' => TASKS_G3_FIX_URL]);

    expect(app(KnownCiFixes::class)->forRow($row))->toBe([])
        ->and(app(KnownCiFixes::class)->forRow(tasksG3Row()))->toHaveKey('Security Audit');
});

it('waits without a turn for a fix that covers every failing check, and updates the branch once the fix merges', function (): void {
    $fix = tasksG3Fix(['status' => TaskStatus::Success, 'pr_url' => TASKS_G3_FIX_URL, 'pr_number' => 3305]);
    $row = tasksG3Red(tasksG3Row());

    expect($row->awaited_fix_task_ids)->toBe([$fix->id])->and($row->ci_status)->toBe('failing')->and($row->ci_retry_count)->toBe(0);
    Queue::assertNotPushed(RetryRepositoryCiJob::class);

    // The default branch still shows its old pass, which says nothing while the fix is open.
    $this->behindBy = 1;
    $updates = fn (): int => Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'update-branch'))->count();
    app(DefaultBranchCi::class)->unparkReadyTasks($this->repository);
    expect($row->refresh()->waiting_on_default_branch_at)->not->toBeNull()->and($updates())->toBe(0);

    $this->travel(3)->days();
    app(RepositoryCiRetry::class)->endOverdueDefaultBranchWaits();
    expect($row->refresh()->waiting_on_default_branch_at)->not->toBeNull();

    // The default branch has the fix, but its own run of the check has not passed yet.
    $this->onDefaultBranch = 'failure';
    $fix->update(['pr_merged_at' => now()]);
    expect(app(KnownCiFixes::class)->forRow($row)['Security Audit']->state)->toBe('merged');

    app(DefaultBranchCi::class)->unparkReadyTasks($this->repository);

    expect($row->refresh()->waiting_on_default_branch_at)->toBeNull()->and($row->ci_status)->toBe('running')->and($updates())->toBe(1);
});

it('still counts a fix as merged after its thread pushed again, but not for a wait that starts later', function (string $source): void {
    $fix = tasksG3Fix(['status' => TaskStatus::Success, 'pr_url' => TASKS_G3_FIX_URL, 'source' => $source]);
    $fixRow = ThreadRepository::factory()->create(['thread_id' => $fix->thread_id, 'repo' => 'org/widgets', 'pull_request_url' => TASKS_G3_FIX_URL, 'pull_request_state' => 'open', 'last_pushed_sha' => 'fix-1', 'pull_request_head_sha' => 'fix-1']);
    $row = tasksG3Red(tasksG3Row());
    $this->travel(2)->days();
    app(RecordPullRequestOutcome::class)->record(TASKS_G3_FIX_URL, merged: true);
    $fix->thread->update(['status' => 'open', 'closed_at' => null]);
    $fixRow->refresh()->recordPush($fix->thread->refresh(), 'fix-2');

    expect($fix->refresh()->pr_url)->toBeNull()
        ->and(app(KnownCiFixes::class)->awaitedState($row))->toBe('merged')
        ->and(app(KnownCiFixes::class)->forRow($row)['Security Audit'])->state->toBe('merged')->pullRequestNumber->toBeNull();

    // The branch waited two days, and still gets a day for the update after the merge.
    app(RepositoryCiRetry::class)->endOverdueDefaultBranchWaits();
    expect($row->refresh()->waiting_on_default_branch_at)->not->toBeNull();

    // The next fix of the same thread is still open, so a branch that waits for that one is not updated again and again.
    $this->travel(1)->hours();
    $fix->update(['pr_url' => TASKS_G3_FIX_URL . '9']);
    expect(app(KnownCiFixes::class)->awaitedState(tasksG3Red($row)))->toBe('under_way');
})->with([CiFailureTaskCreator::SOURCE, 'flaky-test']);

it('gives up a day after the merge when GitHub keeps refusing to update the branch', function (): void {
    $fix = tasksG3Fix(['status' => TaskStatus::Success, 'pr_url' => TASKS_G3_FIX_URL]);
    $row = tasksG3Red(tasksG3Row());
    YakTask::factory()->create(['repo' => 'org/widgets', 'thread_id' => $row->thread_id]);
    $this->travel(3)->days();
    $fix->update(['pr_merged_at' => now()]);

    app(RepositoryCiRetry::class)->endOverdueDefaultBranchWaits();
    expect($row->refresh()->waiting_on_default_branch_at)->not->toBeNull();

    $this->travel(25)->hours();
    app(RepositoryCiRetry::class)->endOverdueDefaultBranchWaits();
    expect($row->refresh()->waiting_on_default_branch_at)->toBeNull();
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => str_contains($job->message, 'trying to update the branch from main'));
});

it('fixes the failure here when the awaited fix ends without a merge', function (): void {
    $fix = tasksG3Fix(['status' => TaskStatus::Success, 'pr_url' => TASKS_G3_FIX_URL]);
    $row = tasksG3Red(tasksG3Row());
    $fix->update(['pr_closed_at' => now()]);

    tasksG3RunEndedFixJob();

    expect($row->refresh()->waiting_on_default_branch_at)->toBeNull();
    Queue::assertPushed(RetryRepositoryCiJob::class, fn (RetryRepositoryCiJob $job): bool => str_contains((string) $job->output, 'ended without a merge') && str_contains((string) $job->output, '## Security Audit') && str_contains((string) $job->output, 'lodash is vulnerable'));
});

it('hands the stored checks back when GitHub has no output, and keeps waiting when GitHub does not answer', function (Closure $onBranch, bool $isHandedBack): void {
    $fix = tasksG3Fix(['status' => TaskStatus::Success, 'pr_url' => TASKS_G3_FIX_URL]);
    $row = tasksG3Row();
    $row->update(['ci_checks' => [['name' => 'Security Audit', 'state' => 'failing', 'excerpt' => 'Found 1 advisory', 'url' => 'https://github.com/acme/widgets/actions/runs/1/job/2', 'testClasses' => []]]]);
    tasksG3Red($row);
    $fix->update(['pr_closed_at' => now()]);
    $this->onBranch = $onBranch;

    tasksG3RunEndedFixJob();

    expect($row->refresh()->waiting_on_default_branch_at === null)->toBe($isHandedBack);
    $isHandedBack
        ? Queue::assertPushed(RetryRepositoryCiJob::class, fn (RetryRepositoryCiJob $job): bool => str_contains((string) $job->output, "## Security Audit (https://github.com/acme/widgets/actions/runs/1/job/2)\n\nFound 1 advisory"))
        : Queue::assertNotPushed(RetryRepositoryCiJob::class);
})->with([
    'no output' => [fn () => fn () => Http::response([], 500), true],
    'no answer' => [fn () => fn () => throw new ConnectionException('timed out'), false],
]);

it('keeps a parked task waiting when GitHub does not answer after its fix ended', function (): void {
    $fix = tasksG3Fix();
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'org/widgets', 'branch_name' => 'yak/fix', 'source' => 'manual', 'thread_id' => Thread::factory(), 'waiting_on_default_branch_at' => now(), 'awaited_fix_task_ids' => [$fix->id]]);
    $fix->update(['status' => TaskStatus::Failed]);
    $this->onBranch = fn () => throw new ConnectionException('timed out');

    tasksG3RunEndedFixJob();

    expect($task->refresh()->waiting_on_default_branch_at)->not->toBeNull();
    Queue::assertNotPushed(ProcessCIResultJob::class);
});

it('starts a turn when only some checks are covered, and tells it which ones to leave alone', function (): void {
    tasksG3Fix(['status' => TaskStatus::Success, 'pr_url' => TASKS_G3_FIX_URL]);
    $row = tasksG3Red(tasksG3Row(['Security Audit', 'Tests']));
    $note = fn (array $checks): ?string => app(KnownCiFixes::class)->promptNote('org/widgets', $checks, $row->thread_id);

    expect($row->waiting_on_default_branch_at)->toBeNull()
        ->and($note($row->ci_checks))->toContain('Security Audit: fixed in ' . TASKS_G3_FIX_URL)->not->toContain('Tests:')
        // A person who asks for the fix here although all of it is covered gets it.
        ->and($note(tasksG3Row()->ci_checks))->toBeNull();
    Queue::assertPushed(RetryRepositoryCiJob::class);
});

it('keeps fixing here after a person asked for it, also when a later push is red again', function (): void {
    tasksG3Fix(['status' => TaskStatus::Success, 'pr_url' => TASKS_G3_FIX_URL]);
    $row = tasksG3Red(tasksG3Row());
    expect($row->waiting_on_default_branch_at)->not->toBeNull();

    app(AskToFix::class)->request($row->thread, $row->id, User::factory()->create());
    $row = tasksG3Red($row->refresh());

    expect($row->waiting_on_default_branch_at)->toBeNull()->and($row->ci_retry_count)->toBe(1)
        // The page still names the other fix, and a check of the branch's own does not bring the wait back.
        ->and(app(KnownCiFixes::class)->forRow($row)['Security Audit']->isAwaited)->toBeFalse()
        ->and(app(KnownCiFixes::class)->promptNote('org/widgets', tasksG3Row(['Security Audit', 'Tests'])->ci_checks, $row->thread_id))->toBeNull();
    Queue::assertPushed(RetryRepositoryCiJob::class);
});

it('declines a newer fix too when the person asks for the fix here again', function (): void {
    $first = tasksG3Fix(['status' => TaskStatus::Success, 'pr_url' => TASKS_G3_FIX_URL]);
    $second = tasksG3Fix([], ['job_name' => 'Lint']);
    $row = tasksG3Row(['Security Audit', 'Lint']);
    $row->update(['declined_fix_task_ids' => [$first->id]]);

    app(AskToFix::class)->request($row->thread, $row->id, User::factory()->create());

    expect($row->refresh()->declined_fix_task_ids)->toBe([$first->id, $second->id])
        ->and(app(KnownCiFixes::class)->promptNote('org/widgets', $row->ci_checks, $row->thread_id))->toBeNull();
});

it('parks the run of a task on the fix, and looks at the failure again when the fix ends', function (): void {
    $fix = tasksG3Fix();
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'org/widgets', 'branch_name' => 'yak/fix', 'source' => 'manual', 'attempts' => 1, 'thread_id' => Thread::factory()]);

    (new ProcessCIResultJob($task, false, TASKS_G3_AUDIT))->handle();

    expect($task->refresh()->awaited_fix_task_ids)->toBe([$fix->id])->and($task->status)->toBe(TaskStatus::AwaitingCi)->and($task->attempts)->toBe(1);
    Queue::assertNotPushed(RetryYakJob::class);

    $fix->update(['status' => TaskStatus::Failed]);
    tasksG3RunEndedFixJob();

    expect($task->refresh()->waiting_on_default_branch_at)->toBeNull();
    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job): bool => ! $job->passed && str_contains((string) $job->output, 'lodash is vulnerable'));
});

it('stops a task whose awaited fix does not merge within a day, as a CI stop that names the checks', function (): void {
    tasksG3Fix();
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'org/widgets', 'branch_name' => 'yak/fix', 'source' => 'manual', 'thread_id' => Thread::factory()]);
    (new ProcessCIResultJob($task, false, TASKS_G3_AUDIT))->handle();

    $this->travel(25)->hours();
    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->stop_kind)->toBe(StopKind::YakStopped)
        ->and($task->stop_summary)->toContain('The fix in another thread did not merge')->toContain('Security Audit')
        ->and(TaskStop::isCiStop($task->stop_summary, null))->toBeTrue();
});

it('reads a CI stop stored with the former wording', function (string $summary): void {
    expect(TaskStop::isCiStop($summary, null))->toBeTrue();
})->with([
    "The automated checks on Yak's change didn't report back within 60 minutes, so Yak stopped waiting.",
    "Yak's change still fails the automated checks after 3 tries.",
    'The default branch kept failing the same checks, so Yak stopped waiting after 24 hours (tests).',
]);

it('says that a merged fix updates the branch only while the task still waits for it', function (TaskStatus $status, array $states): void {
    $fix = tasksG3Fix(['status' => TaskStatus::Success, 'pr_url' => TASKS_G3_FIX_URL, 'pr_merged_at' => now()]);
    $row = tasksG3Row();
    $row->update(['role' => 'primary']);
    YakTask::factory()->create(['repo' => 'org/widgets', 'status' => $status, 'thread_id' => $row->thread_id, 'waiting_on_default_branch_at' => now(), 'awaited_fix_task_ids' => [$fix->id]]);

    expect(array_column(app(KnownCiFixes::class)->forRow($row), 'state'))->toBe($states);
})->with(['waiting' => [TaskStatus::AwaitingCi, ['merged']], 'stopped' => [TaskStatus::Failed, []]]);

it('reads a fix of many test classes in as many queries as a fix of one', function (): void {
    $fix = tasksG3Fix();
    $row = tasksG3Row();
    $queries = function () use ($row): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        app(KnownCiFixes::class)->forRow($row);

        return count(DB::getQueryLog());
    };
    $forOne = $queries();
    CiFailureClaim::factory()->count(5)->sequence(fn ($sequence): array => ['test_class' => "Tests\\Feature\\Report{$sequence->index}Test"])->create(['repo' => 'org/widgets', 'job_name' => 'Tests', 'yak_task_id' => $fix->id]);

    expect($queries())->toBe($forOne);
});

it('names the covered checks in the retry prompt of a task', function (): void {
    tasksG3Fix(['status' => TaskStatus::Success, 'pr_url' => TASKS_G3_FIX_URL]);
    $task = YakTask::factory()->create(['repo' => 'org/widgets', 'thread_id' => Thread::factory()]);

    expect(YakPromptBuilder::retryPrompt($task, TASKS_G3_AUDIT . "\n\n---\n\n## Lint (https://github.com/acme/widgets/actions/runs/1/job/4)\n\nFailed"))->toContain('Yak already fixes these failing CI jobs')->toContain(TASKS_G3_FIX_URL);

    expect(YakPromptBuilder::retryPrompt($task, TASKS_G3_AUDIT))->not->toContain('Yak already fixes');

    // A template that a person changed gets the note too.
    Prompt::updateOrCreate(['slug' => 'tasks-retry'], ['content' => 'Our own retry prompt.', 'is_customized' => true]);
    expect(YakPromptBuilder::retryPrompt($task, TASKS_G3_AUDIT . "\n\n---\n\n## Lint (https://github.com/acme/widgets/actions/runs/1/job/4)\n\nFailed"))
        ->toContain('Our own retry prompt.')->toContain('Yak already fixes these failing CI jobs')->toContain(TASKS_G3_FIX_URL);
});
