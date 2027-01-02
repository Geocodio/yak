<?php

use App\Services\Automations\AutomationSchedule;
use App\Services\Automations\Steps\ScriptResult;
use App\Services\Automations\Steps\ScriptStep;
use Symfony\Component\Process\Process;

it('marks the time limit only when timeout stopped the script, in real bash', function (): void {
    $cases = [
        'stopped by TERM' => ["echo started\nsleep 10\n", 1, 124, true],
        'ignores TERM and is killed' => ["trap '' TERM\necho started\nsleep 10\n", 1, 137, true],
        // Bash counts whole seconds, so these stay far from their limit.
        'exits 124 by itself' => ["echo started\nexit 124\n", 60, 124, false],
        'exits 137 by itself' => ["echo started\nexit 137\n", 60, 137, false],
    ];
    $directory = sys_get_temp_dir() . '/yak-step-' . bin2hex(random_bytes(6));
    mkdir($directory);
    $running = [];

    // All at once: the two that reach their limit wait for it together.
    foreach ($cases as $name => [$body, $limit]) {
        $file = "{$directory}/" . str_replace(' ', '-', $name);
        file_put_contents("{$file}.sh", $body);
        $running[$name] = new Process(['bash', '-c', ScriptStep::command($directory, $file, keepBytes: 100, limit: $limit, killAfter: 1)]);
        $running[$name]->start();
    }

    $results = array_map(function (Process $process): array {
        $process->wait();

        return [$process->getExitCode(), str_contains($process->getErrorOutput(), ScriptStep::TIMED_OUT_MARKER), str_starts_with($process->getOutput(), 'started')];
    }, $running);
    array_map(unlink(...), glob("{$directory}/*") ?: []);
    rmdir($directory);

    expect($results)->toBe(array_map(fn (array $case): array => [$case[2], $case[3], true], $cases));
});

it('gives the script two minutes unless a test says otherwise', function (): void {
    expect(ScriptStep::command('/w', '/tmp/step', 16385))->toContain("timeout -k 5 120 bash '/tmp/step.sh'")->toContain("tail -c 16385 '/tmp/step.out'");
});

it('takes the last line that holds text, cut at 200 characters', function (string $output, string $line): void {
    expect((new ScriptResult(78, $output))->lastLine())->toBe($line);
})->with([
    'trailing blank lines' => ["Checked 14 issues.\n  Nothing is older.  \n\n \n", 'Nothing is older.'],
    'no output' => ["\n \n", ''],
    'long' => [str_repeat('é', 201), str_repeat('é', 200)],
]);

it('allows an hourly schedule 24 runs a day and any other 4', function (?array $schedule, int $limit): void {
    expect(AutomationSchedule::dailyLimit($schedule))->toBe($limit);
})->with([
    [['every' => 'hour'], 24],
    [['every' => 'day'], 4],
    [null, 4],
]);
