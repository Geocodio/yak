<?php

use App\Enums\NotificationType;
use App\Jobs\Ask\AdvanceAskJob;
use App\Jobs\Ask\AnswerAskToolCallJob;
use App\Jobs\Ask\CloseAskSessionJob;
use App\Jobs\Ask\PrepareAskSandboxJob;
use App\Jobs\CleanupJob;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\ProcessWebhookJob;
use App\Jobs\ResearchYakJob;
use App\Jobs\RetryYakJob;
use App\Jobs\RunYakJob;
use App\Jobs\RunYakReviewJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Settings\RunSkillActionJob;
use App\Jobs\SetupYakJob;
use App\Jobs\Threads\PrepareThreadTurnJob;
use App\Jobs\Threads\ThreadActionJob;
use App\Models\YakTask;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Finder\SplFileInfo;

/*
|--------------------------------------------------------------------------
| Queue Configuration
|--------------------------------------------------------------------------
*/

test('database queue retry_after defaults above the longest job timeout', function () {
    expect(config('queue.connections.database.retry_after'))->toBe(7800);
});

test('redis queue retry_after defaults above the longest job timeout', function () {
    expect(config('queue.connections.redis.retry_after'))->toBe(7800);
});

/*
|--------------------------------------------------------------------------
| yak-claude Queue Jobs
|--------------------------------------------------------------------------
*/

test('yak-claude jobs dispatch to yak-claude queue', function () {
    $jobs = [
        new RunYakJob(YakTask::factory()->pending()->make()),
        new RetryYakJob(YakTask::factory()->retrying()->make()),
        new ResearchYakJob(YakTask::factory()->pending()->make()),
    ];

    foreach ($jobs as $job) {
        expect($job->queue)->toBe('yak-claude');
    }
});

test('one-shot agent jobs dispatch to their own queue, so they never take every worker a thread needs', function () {
    expect((new SetupYakJob(YakTask::factory()->pending()->make()))->queue)->toBe('yak-one-shots')
        ->and((new RunYakReviewJob(YakTask::factory()->pending()->make()))->queue)->toBe('yak-one-shots');

    $processes = containerProcesses();

    expect($processes['yak-claude-worker']['command'])->toContain('--queue=yak-claude,yak-one-shots')
        ->and($processes['yak-thread-worker']['command'])->toContain('--queue=yak-claude');
});

test('the before-turn job has a short timeout and the agent jobs share 3600 seconds', function () {
    expect((new RunYakJob(YakTask::factory()->pending()->make()))->timeout)->toBe(900);

    // Laravel enforces $timeout via pcntl_alarm → posix_kill(getmypid(), SIGKILL).
    // Agent sessions with browser capture regularly exceed 10 minutes; a lower
    // cap silently murders the worker mid-stream (tasks 4406/4407/4408 hit this).
    $jobs = [
        new RetryYakJob(YakTask::factory()->retrying()->make()),
        new ResearchYakJob(YakTask::factory()->pending()->make()),
    ];

    foreach ($jobs as $job) {
        expect($job->timeout)->toBe(3600);
    }
});

test('setup job gets a 7200 second timeout', function () {
    // Setup on heavy repos (local docker image builds, npm/composer installs,
    // migrations, verification) legitimately exceeds an hour: task 5431 for
    // Acme/acme finished the setup twice and was killed during final
    // wrap-up at exactly 3600s both times.
    $job = new SetupYakJob(YakTask::factory()->pending()->make());

    expect($job->timeout)->toBe(7200);
});

test('per-task yak-claude jobs have exponential backoff', function () {
    $jobs = [
        new RunYakJob(YakTask::factory()->pending()->make()),
        new RetryYakJob(YakTask::factory()->retrying()->make()),
        new ResearchYakJob(YakTask::factory()->pending()->make()),
    ];

    foreach ($jobs as $job) {
        expect($job->backoff)->toBe([1, 5, 10]);
    }
});

test('setup job runs only once and does not retry', function () {
    $job = new SetupYakJob(YakTask::factory()->pending()->make());

    expect($job->tries)->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Default Queue Jobs
|--------------------------------------------------------------------------
*/

test('default queue jobs dispatch to default queue', function () {
    $jobs = [
        new ProcessCIResultJob(YakTask::factory()->awaitingCi()->make(), true),
        new ProcessWebhookJob,
        new CreatePullRequestJob(YakTask::factory()->awaitingCi()->make()),
        new SendNotificationJob(YakTask::factory()->pending()->make(), NotificationType::Progress, 'test'),
        new CleanupJob,
    ];

    foreach ($jobs as $job) {
        expect($job->queue)->toBe('default');
    }
});

test('default queue jobs have 30 second timeout', function () {
    $jobs = [
        new ProcessCIResultJob(YakTask::factory()->awaitingCi()->make(), true),
        new ProcessWebhookJob,
        new CreatePullRequestJob(YakTask::factory()->awaitingCi()->make()),
        new SendNotificationJob(YakTask::factory()->pending()->make(), NotificationType::Progress, 'test'),
        new CleanupJob,
    ];

    foreach ($jobs as $job) {
        expect($job->timeout)->toBe(30);
    }
});

test('default queue jobs have exponential backoff', function () {
    $jobs = [
        new ProcessCIResultJob(YakTask::factory()->awaitingCi()->make(), true),
        new ProcessWebhookJob,
        new CreatePullRequestJob(YakTask::factory()->awaitingCi()->make()),
        new SendNotificationJob(YakTask::factory()->pending()->make(), NotificationType::Progress, 'test'),
        new CleanupJob,
    ];

    foreach ($jobs as $job) {
        expect($job->backoff)->toBe([1, 5, 10]);
    }
});

/*
|--------------------------------------------------------------------------
| retry_after Exceeds Timeouts
|--------------------------------------------------------------------------
*/

test('retry_after exceeds yak-claude job timeout', function () {
    $retryAfter = config('queue.connections.database.retry_after');

    expect($retryAfter)->toBeGreaterThan(600);
});

test('retry_after exceeds setup job timeout', function () {
    $retryAfter = config('queue.connections.database.retry_after');
    $setupTimeout = (new SetupYakJob(YakTask::factory()->pending()->make()))->timeout;

    expect($retryAfter)->toBeGreaterThan($setupTimeout);
});

test('retry_after exceeds default job timeout', function () {
    $retryAfter = config('queue.connections.database.retry_after');

    expect($retryAfter)->toBeGreaterThan(30);
});

/*
|--------------------------------------------------------------------------
| Container processes
|--------------------------------------------------------------------------
|
| docker/cbox-init/{all,web,worker}.yaml is what cbox-init runs in the production
| container; containerProcesses() reads it the way the entrypoint selects it.
|
*/

test('the yak-claude worker runs eight processes for an hour each', function () {
    $worker = containerProcesses()['yak-claude-worker'];

    expect($worker['command'])->toContain('--queue=yak-claude,yak-one-shots')
        ->toContain('--timeout=3600')
        ->and($worker['scale'])->toBe(8);
});

test('the default worker runs three processes with a short timeout', function () {
    $worker = containerProcesses()['default-worker'];

    expect($worker['command'])->toContain('--queue=default')
        ->toContain('--timeout=30')
        ->and($worker['scale'])->toBe(3);
});

test('the scheduler starts a run every minute, also while the previous run is busy', function (string $role) {
    // A task that repeats within the minute keeps `schedule:run` alive until the minute ends, so a loop that waits for
    // it and then sleeps skips minutes, and the ten-minute, hourly and daily tasks with them.
    expect(containerProcesses($role)['scheduler']['command'])
        ->toBe(['run-logged', 'scheduler.log', '-', 'php', '/app/artisan', 'schedule:work', '--no-interaction']);
})->with(['all', 'web']);

test('every process that runs artisan runs as www-data with its supplementary groups', function () {
    // cbox-init runs as root, so a process that does not drop privileges runs
    // as root. Any process that drives the Laravel app must run as www-data:
    // /data, /app/storage and the shared CLAUDE_CONFIG_DIR are all www-data
    // owned, and root-owned files landing there lock www-data out. run-logged
    // drops to www-data with setpriv --init-groups; cbox-init's own `user:`
    // would also drop the incus-admin and credential broker groups the
    // entrypoint gives www-data.
    $artisanProcesses = array_filter(
        containerProcesses(),
        fn (array $process): bool => str_contains(implode(' ', $process['command']), 'artisan'),
    );

    expect($artisanProcesses)->toHaveKeys(['scheduler', 'yak-thread-drivers', 'yak-credential-socket', 'reverb', 'yak-claude-worker']);

    foreach ($artisanProcesses as $name => $process) {
        expect($process['command'][0])->toBe('run-logged', "{$name} must start through run-logged")
            ->and($process)->not->toHaveKey('user', "{$name} must leave the switch to www-data to run-logged");
    }

    expect((string) file_get_contents(base_path('docker/run-logged.sh')))
        ->toContain('exec setpriv --reuid=www-data --regid=www-data --init-groups -- "$0" "$@"');
});

test('every queue jobs dispatch to has a worker consuming it', function () {
    // A queue with no worker is a silent black hole: jobs pile up in the
    // `jobs` table forever and the feature just never runs. PollPullRequest-
    // ReactionsJob accumulated 3,160 rows on `yak-poll` between April and
    // August 2026 before anyone noticed (issue #19).
    $dispatchedQueues = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path()));

    foreach ($files as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        if (preg_match_all("/onQueue\('([^']+)'\)/", (string) file_get_contents($file->getPathname()), $matches) > 0) {
            foreach ($matches[1] as $queue) {
                $dispatchedQueues[$queue] = true;
            }
        }
    }

    expect($dispatchedQueues)->not->toBeEmpty();

    $consumedQueues = [];

    foreach (containerProcesses('worker') as $process) {
        if (preg_match('/--queue=(\S+)/', implode(' ', $process['command']), $matches) === 1) {
            foreach (explode(',', $matches[1]) as $queue) {
                $consumedQueues[$queue] = true;
            }
        }
    }

    foreach (array_keys($dispatchedQueues) as $queue) {
        expect($consumedQueues)->toHaveKey($queue, "No worker consumes the '{$queue}' queue");
    }
});

test('every worker gets the stop signal alone and a stop window that outlasts its job timeout', function () {
    foreach (containerProcesses('worker') as $name => $process) {
        $timeout = (int) Str::match('/--timeout=(\d+)/', implode(' ', $process['command']));

        expect($process['command'][0])->toBe('run-logged')
            ->and($process['command'][1])->toBe('--worker', "{$name} must keep SIGTERM away from the children of its job")
            ->and($process['shutdown']['signal'])->toBe('SIGTERM')
            ->and($process['shutdown']['kill_signal'])->toBe('SIGUSR1')
            ->and($process['depends_on'] ?? [])->toBe([], "{$name} must stop together with the other workers")
            // cbox-init never waits longer than 3600 s, so an hour-long job gets exactly its timeout.
            ->and($process['shutdown']['timeout'])->toBe($timeout >= 3600 ? 3600 : $timeout + 10, "{$name} stop window");
    }
});

test('every queue a job is sent to has a worker in the container', function () {
    $served = collect(containerProcesses('worker'))
        ->map(fn (array $process): string => (string) Str::match('/queue:work redis --queue=([a-z0-9,-]+)/', implode(' ', $process['command'])))
        ->flatMap(fn (string $list): array => explode(',', $list))
        ->unique()
        ->all();

    $used = collect(File::allFiles(app_path()))
        ->flatMap(function (SplFileInfo $file): array {
            preg_match_all("/onQueue\\('([a-z0-9-]+)'\\)/", $file->getContents(), $matches);

            return $matches[1];
        })
        ->unique()
        ->values()
        ->all();

    expect($used)->toContain('yak-interactive')
        ->and(array_values(array_diff($used, $served)))->toBe([]);
});

test('the interactive worker outlives the longest job a person waits on', function () {
    $worker = containerProcesses('worker')['yak-interactive-worker'];

    expect($worker['command'])->toContain('--timeout=900')
        ->and($worker['shutdown']['timeout'])->toBeGreaterThan(900)
        ->and(PrepareThreadTurnJob::TIMEOUT_SECONDS)->toBeLessThanOrEqual(900)
        ->and(ThreadActionJob::TIMEOUT_SECONDS)->toBeLessThanOrEqual(900)
        ->and(RunSkillActionJob::TIMEOUT_SECONDS)->toBeLessThanOrEqual(900);
});

test('a private conversation never holds a worker that a thread waits for, and has more workers than sandboxes', function () {
    $worker = containerProcesses('worker')['yak-ask-worker'];

    expect($worker['command'])->toContain('--queue=yak-ask')
        ->and($worker['scale'])->toBe(6)->toBeGreaterThan(config('yak.ask.places'));

    foreach ([new AdvanceAskJob(1), new AnswerAskToolCallJob(1, 1, 'c1', 'run_in_repository', []), new CloseAskSessionJob(1), new PrepareAskSandboxJob(1, 1)] as $job) {
        expect($job->queue)->toBe('yak-ask')->and($job->timeout)->toBeLessThan(900);
    }
});
