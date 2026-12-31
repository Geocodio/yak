<?php

use App\Services\Threads\PullRequests\CiCheckDetails;

it('gives each check run its state, and only a failing one an excerpt of at most 500 characters', function () {
    $output = "## tests (https://github.com/acme/web/runs/1)\n\n**Failed**\n\n" . str_repeat('x', 800) . "\n\n---\n\n## lint (https://github.com/acme/web/runs/2)\n\nbad style";
    $run = fn (string $name, ?string $conclusion, ?int $seconds = null, ?string $url = null): array => ['name' => $name, 'conclusion' => $conclusion, 'durationSeconds' => $seconds, 'url' => $url];

    $checks = CiCheckDetails::build([
        $run('tests', 'failure', 160, 'https://github.com/acme/web/runs/1'), $run('lint', 'timed_out'), $run('build', 'success'),
        $run('docs', 'neutral'), $run('screens', 'skipped'), $run('deploy', null),
    ], $output);

    expect(array_column($checks, 'state', 'name'))->toBe(['tests' => 'failing', 'lint' => 'failing', 'build' => 'passing', 'docs' => 'passing', 'screens' => 'passing', 'deploy' => 'running'])
        ->and(mb_strlen($checks[0]['excerpt']))->toBe(500)->and($checks[0]['excerpt'])->toStartWith('**Failed**')
        ->and($checks[0]['durationSeconds'])->toBe(160)->and($checks[0]['url'])->toBe('https://github.com/acme/web/runs/1')
        ->and($checks[1]['excerpt'])->toBe('bad style')->and($checks[2]['excerpt'])->toBeNull();
});

it('names failing checks from the output alone, and keeps names apart that differ only in brackets', function () {
    expect(CiCheckDetails::build([], "## tests (https://x/1)\n\nboom"))
        ->toBe([['name' => 'tests', 'state' => 'failing', 'durationSeconds' => null, 'excerpt' => 'boom', 'url' => null, 'testClasses' => []]]);

    $output = "## Test (Feature) (https://x/1)\n\nfeature boom\n\n---\n\n## Test (Browser) (https://x/2)\n\nbrowser boom";

    expect(array_column(CiCheckDetails::build([], $output), 'excerpt', 'name'))->toBe(['Test (Feature)' => 'feature boom', 'Test (Browser)' => 'browser boom']);
});
