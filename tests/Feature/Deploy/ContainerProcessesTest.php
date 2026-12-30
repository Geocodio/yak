<?php

use App\Jobs\Ask\AdvanceAskJob;
use App\Jobs\Ask\AnswerAskToolCallJob;
use App\Jobs\Ask\CloseAskSessionJob;
use App\Jobs\Ask\PrepareAskSandboxJob;
use App\Jobs\Settings\RunSkillActionJob;
use App\Jobs\Threads\PrepareThreadTurnJob;
use App\Jobs\Threads\ThreadActionJob;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Finder\SplFileInfo;

$webProcesses = ['nginx', 'php-fpm', 'reverb', 'scheduler', 'yak-credential-socket', 'yak-thread-drivers'];

$workerProcesses = [
    'default-worker',
    'yak-api-requests-worker',
    'yak-ask-worker',
    'yak-claude-worker',
    'yak-deployments-worker',
    'yak-interactive-worker',
    'yak-poll-worker',
    'yak-render-worker',
    'yak-scripts-worker',
    'yak-thread-worker',
];

it('starts the web server, websockets, scheduler and thread drivers in a web container', function () use ($webProcesses) {
    expect(array_keys(containerProcesses('web')))->toEqualCanonicalizing($webProcesses);
});

it('starts every queue worker and nothing else in a worker container', function () use ($workerProcesses) {
    expect(array_keys(containerProcesses('worker')))->toEqualCanonicalizing($workerProcesses);
});

it('starts exactly the web and worker processes in the all-in-one container', function () {
    expect(containerProcesses('all'))->toBe(containerProcesses('web') + containerProcesses('worker'));
});

it('runs php-fpm without permission to run its pool as root', function () {
    expect(containerProcesses('web')['php-fpm']['command'])->toBe(['php-fpm', '-F']);
});

test('the yak-claude worker runs eight processes for an hour each', function () {
    $worker = containerProcesses()['yak-claude-worker'];

    expect($worker['command'])->toContain('--queue=yak-claude,yak-one-shots')
        ->toContain('--timeout=3600')
        ->and($worker['scale'])->toBe(8)
        // One-shot runs never take every worker a thread needs.
        ->and(containerProcesses()['yak-thread-worker']['command'])->toContain('--queue=yak-claude');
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
