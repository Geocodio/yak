<?php

/**
 * Says what tests cost, and whether they pass in another order, at another time and on a busy machine.
 *
 * php tests/Harness/diagnose.php tests/Feature/CoOwner [--repeat=5] [--json=report.json] [--no-stress]
 */

namespace Tests\Harness;

require __DIR__ . '/support.php';

const SLOW_SECONDS = 0.1;

[$paths, $options] = readArguments($argv);
if ($paths === []) {
    exit("Name at least one test file or folder.\n");
}

/** @return list<string> */
$listTemporaryFiles = static fn (): array => array_values(array_diff(scandir(sys_get_temp_dir()) ?: [], ['.', '..']));
$directory = sys_get_temp_dir() . '/yak-harness-' . getmypid();
mkdir($directory);
$problems = [];

// Quiet runs, one after the other: the cost of each test is the median of them.
$samples = [];
$wall = [];
$cpu = [];
$filesBefore = $listTemporaryFiles();
for ($run = 1; $run <= max(1, (int) ($options['repeat'] ?? 5)); $run++) {
    $usageBefore = getrusage(1);
    $start = microtime(true);
    $process = pest([...$paths, "--log-junit={$directory}/{$run}.xml"]);
    $process->run();
    $wall[] = microtime(true) - $start;
    $usage = getrusage(1);
    $cpu[] = ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] - $usageBefore['ru_utime.tv_sec'] - $usageBefore['ru_stime.tv_sec'])
        + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'] - $usageBefore['ru_utime.tv_usec'] - $usageBefore['ru_stime.tv_usec']) / 1e6;
    $tests = readReport("{$directory}/{$run}.xml");
    foreach ($tests as $name => $test) {
        $samples[$name][] = $test['seconds'];
        if ($test['result'] === 'failed') {
            $problems[] = "failed in quiet run {$run}: {$name}";
        }
    }
    if (! $process->isSuccessful() && array_filter($tests, static fn (array $test): bool => $test['result'] === 'failed') === []) {
        $problems[] = "Pest stopped with code {$process->getExitCode()} in quiet run {$run}: " . trim(substr($process->getOutput() . $process->getErrorOutput(), -300));
    }
}
$left = array_values(array_diff($listTemporaryFiles(), $filesBefore));

$seconds = array_map(static fn (array $runs): float => percentile($runs, 0.5), $samples);
arsort($seconds);

// Stress runs, all at the same time, so that they also compete for the processor.
$stress = isset($options['no-stress']) ? [] : [
    'random order 1' => [['--order-by=random', '--random-order-seed=1'], []],
    'random order 2' => [['--order-by=random', '--random-order-seed=2'], []],
    'year end' => [[], ['YAK_TEST_NOW' => '2026-12-31 23:59:50 UTC']],
    'leap day' => [[], ['YAK_TEST_NOW' => '2028-02-29 12:00:00 UTC']],
    'clock change in the US' => [[], ['YAK_TEST_NOW' => '2027-03-14 06:59:50 UTC']],
    'end of a month' => [[], ['YAK_TEST_NOW' => '2027-01-31 23:59:50 UTC']],
];
$processes = [];
foreach (array_keys($stress) as $number => $name) {
    [$arguments, $environment] = $stress[$name];
    $processes[$name] = pest([...$paths, ...$arguments, "--log-junit={$directory}/stress-{$number}.xml"], $environment + worker($number));
    $processes[$name]->start();
}
$stressResults = [];
foreach (array_keys($stress) as $number => $name) {
    $processes[$name]->wait();
    $failed = array_keys(array_filter(readReport("{$directory}/stress-{$number}.xml"), static fn (array $test): bool => $test['result'] === 'failed'));
    $stressResults[$name] = $failed === [] && $processes[$name]->isSuccessful() ? 'passed' : 'failed';
    foreach ($failed as $test) {
        $problems[] = "failed under stress ({$name}): {$test}";
    }
    if ($failed === [] && ! $processes[$name]->isSuccessful()) {
        $problems[] = "Pest stopped with code {$processes[$name]->getExitCode()} under stress ({$name}).";
    }
}
array_map(unlink(...), glob("{$directory}/*") ?: []);
rmdir($directory);

$byFile = [];
foreach ($seconds as $name => $time) {
    $file = $tests[$name]['file'] ?? '';
    $byFile[$file] = ['tests' => ($byFile[$file]['tests'] ?? 0) + 1, 'seconds' => round(($byFile[$file]['seconds'] ?? 0) + $time, 4)];
}
$report = [
    'tests' => count($seconds),
    'unit_tests' => count(array_filter(array_keys($seconds), static fn (string $name): bool => str_starts_with($name, 'tests/Unit/'))),
    'assertions' => array_sum(array_column($tests, 'assertions')),
    'test_seconds' => round(array_sum($seconds), 3),
    'process_wall_seconds' => ['median' => round(percentile($wall, 0.5), 2), 'all' => array_map(static fn (float $time): float => round($time, 2), $wall)],
    'process_cpu_seconds' => ['median' => round(percentile($cpu, 0.5), 2), 'all' => array_map(static fn (float $time): float => round($time, 2), $cpu)],
    'median_ms' => round(percentile(array_values($seconds), 0.5) * 1000, 1),
    'p90_ms' => round(percentile(array_values($seconds), 0.9) * 1000, 1),
    'slowest_ms' => round(max($seconds) * 1000, 1),
    'slow_tests' => count(array_filter($seconds, static fn (float $time): bool => $time > SLOW_SECONDS)),
    'stress' => $stressResults,
    'files_left_in_temp' => $left,
    'problems' => $problems,
    'by_file' => $byFile,
    'by_test' => array_map(static fn (float $time): float => round($time, 4), $seconds),
];
saveJson($report, $options['json'] ?? null);

echo "{$report['tests']} tests ({$report['unit_tests']} unit), {$report['assertions']} assertions\n";
echo "Tests: {$report['test_seconds']} s. Whole process: {$report['process_wall_seconds']['median']} s wall, {$report['process_cpu_seconds']['median']} s CPU, median of " . count($wall) . " runs.\n";
echo "One test: median {$report['median_ms']} ms, p90 {$report['p90_ms']} ms, slowest {$report['slowest_ms']} ms. Over 100 ms: {$report['slow_tests']}.\n";
foreach (array_slice($seconds, 0, 5, true) as $name => $time) {
    echo '  ' . round($time * 1000) . " ms  {$name}\n";
}
foreach ($stressResults as $name => $result) {
    echo "Stress, {$name}: {$result}\n";
}
echo 'Files left in the temp folder: ' . ($left === [] ? 'none' : implode(', ', array_slice($left, 0, 10))) . "\n";
echo $problems === [] ? "No problems.\n" : "Problems:\n  " . implode("\n  ", $problems) . "\n";
exit($problems === [] && $left === [] ? 0 : 1);
