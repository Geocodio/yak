<?php

use App\Enums\DeploymentStatus;
use App\Exceptions\PreviewStartTooSlow;
use App\Jobs\Reviews\RunReviewCopyJob;
use App\Models\ClaudeAccount;
use App\Models\DeploymentLog;
use App\Models\ReviewCopy;
use App\Models\User;
use App\Models\YakTask;
use App\Services\DeploymentContainerManager;
use App\Services\PreviewRepair\PreviewFailureFingerprint;
use App\Services\Reviews\App\ReviewCaseRunner;
use App\Services\Reviews\App\ReviewCopies;
use App\Services\Reviews\App\ReviewCopyOutput;
use App\Services\Reviews\App\ReviewStartLimit;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimedOut;
use Symfony\Component\Process\Process as SymfonyProcess;

require_once __DIR__ . '/../../../Support/ReviewCopyHelpers.php';

beforeEach(function (): void {
    reviewWorld($this);
    Queue::fake();
    $this->commandFailures = ['test -f' => ''];
    $this->repository->update(['preview_manifest' => ['port' => 8000, 'health_probe_path' => '/up', 'cold_start' => 'docker compose up -d', 'cold_start_timeout_seconds' => 600, 'checkout_refresh' => 'make build', 'checkout_refresh_timeout_seconds' => 2400]]);
    $this->copy = ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id, 'template_version' => 4]);
});

/** A command that runs into the limit that Yak gave it. */
function timesOut(string $command, int $seconds = 2400): Closure
{
    return fn () => throw new ProcessTimedOutException(new SymfonyTimedOut(tap(SymfonyProcess::fromShellCommandline($command))->setTimeout($seconds), SymfonyTimedOut::TYPE_GENERAL), Process::result());
}

test('a start has room for its whole recipe, and no second start runs while it can still be busy', function (): void {
    $start = new RunReviewCopyJob($this->copy->id, 'start');
    $case = new RunReviewCopyJob($this->copy->id, 'case', 'run');
    /** @var WithoutOverlapping $lock */
    $lock = $start->middleware()[0];

    expect($start->timeout)->toBeGreaterThan(3000)->toBeLessThan(3600)
        ->and($lock->expiresAfter)->toBeGreaterThan($start->timeout)
        ->and($start->retryUntil()->getTimestamp())->toBeGreaterThan(now()->addSeconds($lock->expiresAfter)->getTimestamp())
        ->and(ReviewStartLimit::LOST_SECONDS)->toBeGreaterThan($lock->expiresAfter)
        ->and($case->timeout)->toBe(900)
        ->and($start->timeout - ReviewStartLimit::MAX_SECONDS)->toBeGreaterThan(2 * (int) config('yak.review_app.case_timeout_seconds') + 120);

    $limits = [];
    $this->commandAnswers = ['make build' => function (string $command, $process) use (&$limits) {
        $limits[] = $process->timeout;

        return Process::result('built');
    }];

    expect(runReviewCopyJob($this->copy, 'start')->status)->toBe(DeploymentStatus::Running)
        ->and($limits)->toBe([2400]);
});

test('a command that reaches its limit names its step and how long the recipe allows', function (): void {
    $this->commandAnswers = ['make build' => timesOut('make build')];

    $copy = runReviewCopyJob($this->copy, 'start');

    expect($copy->status)->toBe(DeploymentStatus::Failed)
        ->and($copy->review_state['code'])->toBe('too_slow')
        ->and($copy->failure_reason)->toBe('The recipe allows 40 minutes for “Build this branch”. It was still busy.');
});

test('the whole start stops at the longest time Yak waits, and the page says that the recipe allows more', function (): void {
    $this->repository->update(['preview_manifest' => [...$this->repository->preview_manifest, 'checkout_refresh_timeout_seconds' => 3600]]);
    $this->commandAnswers = ['make build' => function () {
        $this->travel(56)->minutes();

        return Process::result('still building');
    }];

    $copy = runReviewCopyJob($this->copy, 'start');

    expect($copy->review_state['code'])->toBe('too_slow')
        ->and($copy->failure_reason)->toBe('Yak waits 48 minutes for a start of this repository. “Wait for the app to answer” was still busy.');
    $this->actingAs($this->person)->getJson('/reviews/acme/widgets/7/app')
        ->assertJsonPath('copies.head.limitNote', 'This recipe allows 76 minutes for a start. Yak waits 48 minutes at most.');
});

test('a command that would start after the limit does not start', function (): void {
    app(DeploymentContainerManager::class)->start($this->copy, deadline: now()->getTimestamp() - 1);
})->throws(PreviewStartTooSlow::class);

test('a killed job names the busy step', function (): void {
    $this->copy->update(['status' => DeploymentStatus::Starting]);
    $this->copy->putState(['step' => 'start', 'started_at' => now()->subMinutes(58)->getTimestamp()]);
    DeploymentLog::record($this->copy, 'info', 'refresh', '$ make build');

    (new RunReviewCopyJob($this->copy->id, 'start'))->failed(null);

    expect($this->copy->refresh()->failure_reason)->toBe('Yak stopped waiting after 58 minutes. “Build this branch” was still busy.');
});

test('a process that was killed for memory is named', function (): void {
    $this->commandFailures += ['make build' => 'Killed'];
    $this->commandAnswers = ['memory.events' => "low 0\noom 1\noom_kill 1\n"];

    expect(runReviewCopyJob($this->copy, 'start')->failure_reason)->toStartWith('A process was stopped because the copy ran out of memory. A copy has 4 GB.');
});

test('only some starts run at once, so the workers stay free for other work', function (): void {
    ReviewCopy::factory()->count(ReviewStartLimit::STARTS_AT_ONCE)->create(['repository_id' => $this->repository->id, 'status' => DeploymentStatus::Starting]);

    expect(app(ReviewCopies::class)->takePlace($this->copy))->toBeFalse();
});

test('the output is for its owner, has no secret, and each poll gets only what is new', function (): void {
    $this->copy->update(['status' => DeploymentStatus::Starting]);
    $log = DeploymentLog::record($this->copy, 'info', 'refresh', '$ make build');
    // A secret split over two chunks, and a line that is not finished yet.
    $log->chunks()->create(['chunk' => "\e[32mstep one\e[0m\ntoken ghs_abcdefghij", 'created_at' => now()]);
    $first = ReviewCopyOutput::read($this->copy);
    $log->chunks()->create(['chunk' => "klmnopqrstuvwxyz\nstep th", 'created_at' => now()]);
    $second = ReviewCopyOutput::read($this->copy, $first['cursor']);
    $log->chunks()->create(['chunk' => 'ree', 'created_at' => now()]);
    $log->update(['metadata' => ['exit_code' => 0]]);
    $third = ReviewCopyOutput::read($this->copy, $second['cursor']);

    expect(array_column($first['lines'], 'text'))->toBe(['$ make build', 'step one'])
        ->and(array_column($second['lines'], 'text'))->toBe(['token [redacted]'])
        ->and(array_column($third['lines'], 'text'))->toBe(['step three'])
        ->and(ReviewCopyOutput::read($this->copy, $third['cursor'])['lines'])->toBe([]);

    $url = '/reviews/acme/widgets/7/app/output';
    $this->actingAs($this->person)->getJson($url)->assertOk()->assertJsonPath('lines.0.isCommand', true)->assertDontSee('klmnop');
    $this->actingAs(User::factory()->create())->getJson($url)->assertNotFound();
});

test('a very long log sends its last part, and a new start leaves out the earlier one', function (): void {
    $log = DeploymentLog::record($this->copy, 'info', 'refresh', '$ make build');

    foreach (range(1, 250) as $number) {
        $log->chunks()->create(['chunk' => "line {$number}\n", 'created_at' => now()]);
    }

    $output = ReviewCopyOutput::read($this->copy);

    // The first line of the cut part can be half of one, so it is dropped.
    expect($output['isCut'])->toBeTrue()
        ->and(array_column(array_slice($output['lines'], 0, 2), 'text'))->toBe(['$ make build', 'line 52'])
        ->and(end($output['lines'])['text'])->toBe('line 250');

    app(ReviewCopies::class)->restart($this->copy);

    expect(ReviewCopyOutput::read($this->copy)['lines'])->toBe([]);
});

test('the steps leave out what the recipe does not have', function (): void {
    $this->copy->forceFill(['preview_manifest' => ['cold_start' => '', 'checkout_refresh' => '']])->saveQuietly();

    expect(array_column(ReviewCopyOutput::progress($this->copy)['steps'], 'key'))->toBe(['copy', 'branch', 'probe', 'data']);
});

test('no read starts in the middle of a line, where half a secret would pass', function (): void {
    $this->copy->update(['status' => DeploymentStatus::Starting]);
    $log = DeploymentLog::record($this->copy, 'info', 'refresh', '$ make build');
    $log->chunks()->create(['chunk' => str_repeat('x', 70000) . ' ghs_abcdefghij', 'created_at' => now()]);
    $first = ReviewCopyOutput::read($this->copy);
    $log->chunks()->create(['chunk' => "klmnopqrstuvwxyz\nnext\n", 'created_at' => now()]);

    expect(array_column($first['lines'], 'text'))->toBe(['$ make build', '[a very long line was left out]'])
        ->and(array_column(ReviewCopyOutput::read($this->copy, $first['cursor'])['lines'], 'text'))->toBe(['next'])
        // A cursor that a person wrote is not one of Yak's, so the read starts over.
        ->and(ReviewCopyOutput::read($this->copy, (string) json_encode([$this->copy->id, $log->id, $log->chunks()->min('id'), 70010, 0]))['lines'][0]['text'])->toBe('$ make build');
});

test('one person cannot take every start', function (): void {
    ReviewCopy::factory()->count(2)->sequence(['pr_number' => 8], ['pr_number' => 9])->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id, 'status' => DeploymentStatus::Starting]);

    expect(app(ReviewCopies::class)->takePlace($this->copy))->toBeFalse();
});

test('the request to fix a copy fits in the text of a task, and keeps the end of the output', function (): void {
    $this->copy->forceFill(['status' => DeploymentStatus::Failed, 'failure_reason' => 'Boom'])->saveQuietly();
    $log = DeploymentLog::record($this->copy, 'error', 'refresh', '$ make build');
    $log->chunks()->create(['chunk' => str_repeat(str_repeat('é', 1500) . "\n", 100) . 'the last line', 'created_at' => now()]);
    ClaudeAccount::factory()->system()->default()->create();

    $this->actingAs($this->person)->postJson('/reviews/acme/widgets/7/app/fix')->assertCreated();

    $description = (string) YakTask::query()->withoutGlobalScopes()->latest('id')->value('description');

    expect(strlen($description))->toBeLessThan(65535)
        ->and($description)->toContain('the last line');
});

test('two timeouts of one slow recipe are one cause, whatever they printed', function (): void {
    $hashes = [];

    foreach (['installing alpha', 'installing omega'] as $progress) {
        $this->commandAnswers = ['docker compose up -d' => function (string $command) use ($progress) {
            DeploymentLog::query()->latest('id')->firstOrFail()->chunks()->create(['chunk' => $progress, 'created_at' => now()]);

            return timesOut($command)();
        }];

        try {
            app(DeploymentContainerManager::class)->start($this->copy);
        } catch (ProcessTimedOutException $exception) {
            $hashes[] = PreviewFailureFingerprint::for($this->copy, $exception->getMessage())->hash;
        }
    }

    expect($hashes)->toHaveCount(2)->and($hashes[0])->toBe($hashes[1]);
});

test('a passthrough secret is in neither the output nor the failure reason', function (): void {
    config(['yak.agent_passthrough_env' => 'REVIEW_TEST_SECRET']);
    putenv('REVIEW_TEST_SECRET=plain-passthrough-value');
    $this->commandFailures += ['make build' => 'cannot log in with plain-passthrough-value'];

    $copy = runReviewCopyJob($this->copy, 'start');
    putenv('REVIEW_TEST_SECRET=plain-passthrough-value');
    $output = implode("\n", array_column(ReviewCopyOutput::read($copy)['lines'], 'text'));
    putenv('REVIEW_TEST_SECRET');

    expect($copy->failure_reason)->toContain('cannot log in with [redacted]')->not->toContain('plain-passthrough-value')
        ->and($output)->toContain('cannot log in with [redacted]')->not->toContain('plain-passthrough-value');
});

test('a start that an earlier release queued holds its lock only as long as it can run', function (): void {
    $job = new RunReviewCopyJob($this->copy->id, 'start');
    // The queued payload carries the limit of the release that made it.
    $job->timeout = 900;
    /** @var WithoutOverlapping $lock */
    $lock = $job->middleware()[0];

    expect($lock->expiresAfter)->toBe(960);
});

test('a command near the end of the start gets only the time that is left', function (): void {
    $this->freezeTime();
    $limits = [];
    $this->commandAnswers = ['docker compose up -d' => function (string $command, $process) use (&$limits) {
        $limits[] = $process->timeout;

        return Process::result('');
    }];

    app(DeploymentContainerManager::class)->start($this->copy, deadline: now()->getTimestamp() + 100);

    expect($limits)->toBe([100]);
});

test('the sweep leaves a long start alone, and calls it lost only after its lock is gone', function (): void {
    $this->copy->update(['status' => DeploymentStatus::Starting]);

    $this->travel(50)->minutes();
    app(ReviewCopies::class)->sweep();

    expect($this->copy->refresh()->status)->toBe(DeploymentStatus::Starting);

    $this->travel(ReviewStartLimit::LOST_SECONDS)->seconds();
    app(ReviewCopies::class)->sweep();

    expect($this->copy->refresh()->failure_reason)->toBe('The start of your copy was interrupted.')
        ->and(implode("\n", $this->ran))->toContain("incus stop {$this->copy->container_name}");
});

test('an app that does not answer its health path in time is named', function (): void {
    $this->repository->update(['preview_manifest' => [...$this->repository->preview_manifest, 'health_probe_path' => '/slow', 'health_probe_timeout_seconds' => 1]]);
    Http::fake(['http://10.0.0.5:8000/slow' => Http::response('', 500)]);

    expect(runReviewCopyJob($this->copy, 'start')->failure_reason)->toStartWith('The app did not answer at /slow within 1 seconds. The recipe sets this in health_probe_timeout_seconds.');
});

test('an earlier killed process does not hide that the start reached its limit', function (): void {
    $this->commandAnswers = ['make build' => timesOut('make build'), 'memory.events' => "oom_kill 1\n"];

    expect(runReviewCopyJob($this->copy, 'start')->review_state['code'])->toBe('too_slow');
});

test('a log that fits in one read exactly is not cut', function (): void {
    $log = DeploymentLog::record($this->copy, 'info', 'refresh', '$ make build');

    foreach (range(1, 200) as $number) {
        $log->chunks()->create(['chunk' => "line {$number}\n", 'created_at' => now()]);
    }

    $output = ReviewCopyOutput::read($this->copy);

    expect($output['isCut'])->toBeFalse()
        ->and($output['lines'][1]['text'])->toBe('line 1');
});

test('what a case command prints has no passthrough secret, also where the text is cut', function (): void {
    config(['yak.agent_passthrough_env' => 'REVIEW_TEST_SECRET']);
    putenv('REVIEW_TEST_SECRET=plain-passthrough-value');
    $printed = str_repeat('x', 990) . 'plain-passthrough-value';

    $answer = ReviewCaseRunner::clean(['error' => $printed, 'steps' => [$printed], 'ran' => [['command' => $printed, 'output' => $printed]], 'output' => $printed]);
    putenv('REVIEW_TEST_SECRET');

    expect(json_encode($answer))->not->toContain('plain-pass');
});
