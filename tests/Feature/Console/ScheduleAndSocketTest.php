<?php

use Illuminate\Console\Scheduling\Schedule;

it('schedules each recovery and cleanup command once, at its own interval', function (string $command, string $expression) {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => preg_match('/\s' . preg_quote($command, '/') . '($|\s)/', (string) $event->command) === 1);

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe($expression);
})->with([
    ['yak:cleanup', '0 * * * *'],
    ['yak:video:prune', '0 0 * * *'],
    ['yak:healthcheck', '*/15 * * * *'],
    ['yak:reap-account-slots', '* * * * *'],
]);

it('runs the scheduled health check so that a failing check is not an error of the scheduler', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'yak:healthcheck'));

    expect($event->command)->toContain('--exit-zero');
});

it('lets no overlap lock outlive a few runs of its command', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event) => $event->withoutOverlapping);
    expect($events)->not->toBeEmpty();

    foreach ($events as $event) {
        // A killed run keeps its lock until it expires; the 24-hour default once stalled a sweep for a day.
        expect($event->expiresAt)->toBeLessThan(1440, "{$event->getSummaryForDisplay()} keeps the 24-hour overlap lock");
    }
});

it('refuses to serve the credential socket without its path and its user', function (string $path, ?int $uid) {
    config(['yak.threads.credential_socket' => $path, 'yak.threads.credential_socket_uid' => $uid]);

    $this->artisan('yak:credential-socket')->expectsOutputToContain('must be set')->assertFailed();
})->with([
    'no user' => ['/tmp/yak-unused.sock', null],
    'no path' => ['', 1],
]);

it('refuses to serve the credential socket in a folder that others can write', function () {
    $directory = sys_get_temp_dir() . '/yk-cmd-' . getmypid();
    @mkdir($directory, 0777);
    chmod($directory, 0777);
    config(['yak.threads.credential_socket' => "{$directory}/redeem.sock", 'yak.threads.credential_socket_uid' => 1]);

    try {
        $this->artisan('yak:credential-socket')->expectsOutputToContain('is not safe')->assertFailed();
    } finally {
        rmdir($directory);
    }
});
