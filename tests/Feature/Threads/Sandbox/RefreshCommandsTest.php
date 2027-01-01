<?php

use App\Enums\ThreadSandboxState;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\RefreshTriggers;
use Illuminate\Support\Facades\Process;

function triggerThread(array $attributes = []): Thread
{
    return Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/app', ...$attributes]);
}

/** Queues what the sandbox answers, in order: a string is the output of a command that succeeds. */
function triggerAnswers(mixed ...$results): void
{
    foreach ($results as $result) {
        app(SandboxManager::class)->queueExecResult(is_string($result) ? Process::result($result) : $result);
    }
}

/** @return list<list<string>> */
function triggerCommands(): array
{
    return array_column(array_column(array_filter(app(SandboxManager::class)->calls, fn (array $call): bool => $call['operation'] === 'exec'), 'arguments'), 'command');
}

test('the matching commands run with the build credentials and the new commit is recorded', function () {
    Repository::factory()->create(['slug' => 'acme/app', 'build_credentials' => ['NOVA_TOKEN' => 'secret-value']]);
    $thread = triggerThread(['last_refresh_commit' => null]);
    triggerAnswers("refresh:\n  composer.lock: composer install\n  package-lock.json: npm ci\n", "composer.lock\nREADME.md\n", '', str_repeat('c', 40) . "\n");

    $results = app(RefreshTriggers::class)->run($thread);

    $environments = collect(app(SandboxManager::class)->calls)->filter(fn (array $call): bool => ($call['arguments']['env'] ?? []) !== [])
        ->mapWithKeys(fn (array $call): array => [$call['arguments']['command'][2] => $call['arguments']['env']])->all();
    expect(array_column($results, 'command'))->toBe(['composer install'])
        ->and(triggerCommands())->toBe([['cat', '.yak/config.yml'], ['git', 'ls-files'], ['sh', '-c', 'composer install'], ['git', 'rev-parse', 'HEAD']])
        ->and($environments)->toBe(['composer install' => ['NOVA_TOKEN' => 'secret-value']])
        ->and($thread->fresh()->last_refresh_commit)->toBe(str_repeat('c', 40));
});

test('a failed command stops the chain and keeps the last refresh commit', function () {
    $old = str_repeat('a', 40);
    $thread = triggerThread(['last_refresh_commit' => $old]);
    triggerAnswers("refresh:\n  composer.lock: composer install\n  package-lock.json: npm ci\n", "composer.lock\npackage-lock.json\n", Process::result('', 'boom', 3));

    $results = app(RefreshTriggers::class)->run($thread);

    expect($results)->toHaveCount(1)
        ->and($results[0]->exitCode)->toBe(3)
        ->and($results[0]->output)->toContain('boom')
        ->and(triggerCommands())->toContain(['git', 'diff', '--name-only', $old, 'HEAD'])
        ->and(triggerCommands())->not->toContain(['sh', '-c', 'npm ci'])
        ->and($thread->fresh()->last_refresh_commit)->toBe($old);
});

test('only a command from the refresh map can be asked for', function () {
    $thread = triggerThread();
    $config = "refresh:\n  composer.lock: composer install\n";
    triggerAnswers($config);

    expect(fn () => app(RefreshTriggers::class)->runRequested($thread, 'rm -rf /'))->toThrow(InvalidArgumentException::class)
        ->and(triggerCommands())->toBe([['cat', '.yak/config.yml']]);

    triggerAnswers($config);

    expect(app(RefreshTriggers::class)->runRequested($thread, 'composer install')->successful())->toBeTrue()
        ->and(triggerCommands())->toContain(['sh', '-c', 'composer install']);
});

test('a missing or broken config file has no triggers', function (string $output, int $exitCode) {
    $thread = triggerThread();
    triggerAnswers(Process::result($output, '', $exitCode));

    expect(app(RefreshTriggers::class)->run($thread))->toBe([])
        ->and(triggerCommands())->toBe([['cat', '.yak/config.yml']]);
})->with([
    'no file' => ["refresh:\n  composer.lock: composer install\n", 1],
    'invalid yaml' => ["refresh: [unclosed\n  - : :", 0],
    'a list instead of a command' => ["refresh:\n  composer.lock:\n    - a\n", 0],
]);

test('the destroy delay is a positive number of hours up to the server maximum', function (mixed $hours, ?int $expected, int $maximum = 168) {
    config()->set('yak.threads.max_destroy_after_hours', $maximum);

    expect(RefreshTriggers::clampDestroyAfterHours($hours))->toBe($expected);
})->with([
    'valid' => [168, 168],
    'oversized' => [1000000000, 168],
    'a lower maximum' => [100, 24, 24],
    'the ceiling of the column' => [9999999999, 4294967295, 9999999999],
    'zero' => [0, null],
    'negative' => [-5, null],
    'numeric string' => ['168', null],
    'float' => [1.5, null],
    'null' => [null, null],
]);

test('the destroy delay comes from the stored config of the repository, never from the sandbox', function () {
    $thread = triggerThread();
    fakeYakFiles(['config.yml' => "version: 1\ndestroy_after_hours: 48\n"]);
    triggerAnswers('destroy_after_hours: 100');

    expect(app(RefreshTriggers::class)->destroyAfterHours($thread))->toBeNull();

    Repository::factory()->create(['slug' => 'acme/app']);

    expect(app(RefreshTriggers::class)->destroyAfterHours($thread))->toBe(48)
        ->and(app(SandboxManager::class)->calls)->toBe([]);

    config()->set('yak.threads.max_destroy_after_hours', 168);
    fakeYakFiles(['config.yml' => "version: 1\ndestroy_after_hours: 100000\n"]);

    expect(app(RefreshTriggers::class)->destroyAfterHours($thread))->toBe(168);

    fakeYakFiles(['config.yml' => "version: 1\n"]);

    expect(app(RefreshTriggers::class)->destroyAfterHours($thread))->toBeNull();
});

test('a diff that fails falls back to every tracked file', function () {
    $thread = triggerThread(['last_refresh_commit' => str_repeat('a', 40)]);
    triggerAnswers("refresh:\n  composer.lock: composer install\n", Process::result('', 'bad revision', 128), "composer.lock\n");

    app(RefreshTriggers::class)->run($thread);

    expect(triggerCommands())->toContain(['git', 'ls-files'])
        ->toContain(['sh', '-c', 'composer install']);
});
