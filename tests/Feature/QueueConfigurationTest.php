<?php

use App\Enums\NotificationType;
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

    $config = file_get_contents(base_path('docker/supervisord.conf'));

    expect($config)->toContain('--queue=yak-claude,yak-one-shots ')
        ->and($config)->toMatch('/\[program:yak-thread-worker\]\n(?:.*\n)*?command=[^\n]*--queue=yak-claude --/');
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
| Supervisord Configuration
|--------------------------------------------------------------------------
*/

test('supervisord config exists', function () {
    expect(file_exists(base_path('docker/supervisord.conf')))->toBeTrue();
});

test('supervisord config has yak-claude worker with correct settings', function () {
    $config = file_get_contents(base_path('docker/supervisord.conf'));

    expect($config)
        ->toContain('[program:yak-claude-worker]')
        ->toContain('--queue=yak-claude')
        ->toContain('--timeout=3600')
        ->toContain('numprocs=4');
});

test('supervisord config has default worker with correct settings', function () {
    $config = file_get_contents(base_path('docker/supervisord.conf'));

    expect($config)
        ->toContain('[program:default-worker]')
        ->toContain('--queue=default')
        ->toContain('--timeout=30')
        ->toContain('numprocs=3');
});

/*
|--------------------------------------------------------------------------
| Production Supervisord Configuration
|--------------------------------------------------------------------------
|
| docker/supervisord.conf is the file that actually ships — Dockerfile
| copies it to /etc/supervisor/conf.d/yak.conf and runs it as the CMD.
| (base_path('docker/supervisord.conf') above is a local-dev leftover.)
|
*/

/**
 * Parse docker/supervisord.conf into [program name => [directive => value]].
 *
 * @return array<string, array<string, string>>
 */
function productionSupervisordPrograms(): array
{
    $path = base_path('docker/supervisord.conf');
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

    if ($lines === false) {
        throw new RuntimeException("Unable to read {$path}");
    }

    $programs = [];
    $current = null;

    foreach ($lines as $line) {
        $line = trim($line);

        if (str_starts_with($line, '#') || str_starts_with($line, ';')) {
            continue;
        }

        if (preg_match('/^\[program:(.+)\]$/', $line, $matches) === 1) {
            $current = $matches[1];
            $programs[$current] = [];

            continue;
        }

        if (str_starts_with($line, '[')) {
            $current = null;

            continue;
        }

        if ($current !== null && str_contains($line, '=')) {
            [$key, $value] = explode('=', $line, 2);
            $programs[$current][trim($key)] = trim($value);
        }
    }

    return $programs;
}

test('every supervisord program that runs artisan runs as www-data', function () {
    // supervisord itself runs as root, so a program with no `user=` inherits
    // root. Any program that drives the Laravel app must drop to www-data:
    // /data, /app/storage and the shared CLAUDE_CONFIG_DIR are all www-data
    // owned, and root-owned files landing there lock www-data out.
    $programs = productionSupervisordPrograms();

    $artisanPrograms = array_filter(
        $programs,
        fn (array $directives): bool => str_contains($directives['command'] ?? '', 'artisan'),
    );

    expect($artisanPrograms)->not->toBeEmpty();

    foreach ($artisanPrograms as $name => $directives) {
        expect($directives['user'] ?? null)->toBe('www-data', "[program:{$name}] must declare user=www-data");
    }
});

test('scheduler runs as www-data so scheduled commands cannot leave root-owned state', function () {
    // Scheduled commands write files the www-data workers read later; as
    // root they would leave root-owned files behind.
    $programs = productionSupervisordPrograms();

    expect($programs)->toHaveKey('scheduler');
    expect($programs['scheduler']['user'] ?? null)->toBe('www-data');
});

test('every queue jobs dispatch to has a supervisord worker consuming it', function () {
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

    foreach (productionSupervisordPrograms() as $directives) {
        if (preg_match('/--queue=(\S+)/', $directives['command'] ?? '', $matches) === 1) {
            foreach (explode(',', $matches[1]) as $queue) {
                $consumedQueues[$queue] = true;
            }
        }
    }

    foreach (array_keys($dispatchedQueues) as $queue) {
        expect($consumedQueues)->toHaveKey($queue, "No supervisord worker consumes the '{$queue}' queue");
    }
});

test('every queue a job is sent to has a worker in the container', function () {
    $supervisor = file_get_contents(base_path('docker/supervisord.conf'));
    preg_match_all('/queue:work redis --queue=([a-z0-9,-]+)/', $supervisor, $workers);
    $served = collect($workers[1])->flatMap(fn (string $list): array => explode(',', $list))->unique()->all();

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
    $supervisor = file_get_contents(base_path('docker/supervisord.conf'));
    preg_match('/\[program:yak-interactive-worker\](.*?)(\n\[|$)/s', $supervisor, $block);

    expect($block[1] ?? '')->toContain('--timeout=900')
        ->and((int) Str::match('/stopwaitsecs=(\d+)/', $block[1]))->toBeGreaterThan(900)
        ->and(PrepareThreadTurnJob::TIMEOUT_SECONDS)->toBeLessThanOrEqual(900)
        ->and(ThreadActionJob::TIMEOUT_SECONDS)->toBeLessThanOrEqual(900)
        ->and(RunSkillActionJob::TIMEOUT_SECONDS)->toBeLessThanOrEqual(900);
});
