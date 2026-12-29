<?php

/**
 * Plants bugs in source files, one at a time, and counts how many the tests catch. The sample depends only on the
 * source, so two sets of tests for the same source are judged by the same bugs.
 *
 * php tests/Harness/mutate.php app/Services/CoOwner --tests=tests/Feature/CoOwner [--sample=300] [--skip=0] [--processes=4] [--json=report.json]
 *
 * Needs the pcov extension. `pest --mutate` has no sample and counts "no test matched the filter" as a caught bug.
 */

namespace Tests\Harness;

use Pest\Mutate\Cache\NullStore;
use Pest\Mutate\Mutation;
use Pest\Mutate\Mutators\Sets\DefaultSet;
use Pest\Mutate\Support\MutationGenerator;
use Pest\Support\Container;
use Psr\SimpleCache\CacheInterface;
use SebastianBergmann\CodeCoverage\CodeCoverage;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

require __DIR__ . '/support.php';

[$paths, $options] = readArguments($argv);
$testPaths = array_filter(explode(',', $options['tests'] ?? ''));
if ($paths === [] || $testPaths === []) {
    stop("Name the source and --tests=path,path.\n");
}
if (! extension_loaded('pcov')) {
    stop("Mutation tests need the pcov extension (apt package php8.5-pcov).\n");
}
ini_set('memory_limit', '2G');
chdir(ROOT);

$sources = [];
foreach ($paths as $path) {
    foreach (is_dir($path) ? (new Finder)->files()->in($path)->name('*.php')->sortByName() : [new SplFileInfo($path, dirname($path), $path)] as $file) {
        $sources[] = $file;
    }
}

Container::getInstance()->add(CacheInterface::class, new NullStore);
@mkdir('vendor/pestphp/pest-plugin-mutate/.temp/mutations', recursive: true);
$mutations = [];
foreach ($sources as $source) {
    array_push($mutations, ...(new MutationGenerator)->generate($source, DefaultSet::mutators()));
}
$possible = count($mutations);
/** The same bug keeps its number in every checkout, which the id of Pest does not. */
$numberOf = static fn (Mutation $mutation): string => hash('xxh3', str_replace(realpath(ROOT) . '/', '', (string) $mutation->file->getRealPath()) . $mutation->mutator . $mutation->modifiedSource());
usort($mutations, static fn (Mutation $first, Mutation $second): int => $numberOf($first) <=> $numberOf($second));
$mutations = array_slice($mutations, (int) ($options['skip'] ?? 0), (int) ($options['sample'] ?? 300));

$coverageFile = tempnam(sys_get_temp_dir(), 'coverage');
$start = microtime(true);
$run = pest([...$testPaths, "--coverage-php={$coverageFile}"], timeout: 1800);
$run->run();
$timeout = 30 + 2 * (microtime(true) - $start);
if (! $run->isSuccessful()) {
    unlink($coverageFile);
    stop("The tests must pass before bugs are planted.\n" . $run->getOutput());
}
/** @var CodeCoverage $coverage */
$coverage = require $coverageFile;
unlink($coverageFile);
$lines = $coverage->getData()->lineCoverage();

/**
 * The Pest arguments for the tests that ran one of the lines, or that ran the source file at all when the lines hold no
 * code to run, as a constant. Coverage names a test `P\Tests\ATest::__pest_evaluable_a_name#data`, the filter sees `Tests\ATest::it a name`.
 */
$testsFor = static function (Mutation $mutation) use ($lines): array {
    $ofFile = $lines[$mutation->file->getRealPath()] ?? [];
    $touched = array_filter(array_intersect_key($ofFile, array_flip(range($mutation->startLine, $mutation->endLine))), is_array(...));
    $files = [];
    $names = [];
    foreach (array_unique(array_merge(...array_values($touched ?: array_filter($ofFile, is_array(...))))) as $test) {
        [$class, $method] = explode('::', $test, 2);
        $files[lcfirst(str_replace('\\', '/', preg_replace('/^P\\\\/', '', $class) ?? '')) . '.php'] = true;
        $name = str_replace('__pest_evaluable_', '', explode('#', $method, 2)[0]);
        $names[preg_replace_callback('/_+/', static fn (array $match): string => strlen($match[0]) === 1 ? '.' : '.{1,' . strlen($match[0]) . '}', $name)] = true;
    }

    // PHP refuses a very long expression, and then every test of the files is as good.
    if ($files === [] || count($names) > 100) {
        return array_keys($files);
    }

    return [...array_keys($files), '--filter=/::(?:.* )?(?:' . implode('|', array_keys($names)) . ')(?: with .*)?$/u'];
};

$results = [];
$running = [];
$waiting = $mutations;
while ($waiting !== [] || $running !== []) {
    for ($slot = 0; $slot < (int) ($options['processes'] ?? 4) && $waiting !== []; $slot++) {
        if (isset($running[$slot])) {
            continue;
        }
        $mutation = array_shift($waiting);
        $tests = $testsFor($mutation);
        if ($tests === []) {
            $results[$mutation->id] = 'not covered';
            $slot--;

            continue;
        }
        $process = pest([...$tests, '--bail'], [
            'PEST_MUTATION_TESTING' => $mutation->file->getRealPath(),
            'PEST_MUTATION_FILE' => $mutation->modifiedSourcePath,
        ] + worker("mutant{$slot}"), $timeout);
        $process->start();
        $running[$slot] = [$mutation, $process];
    }
    foreach ($running as $slot => [$mutation, $process]) {
        try {
            $process->checkTimeout();
        } catch (ProcessTimedOutException) {
            $results[$mutation->id] = 'timed out';
            unset($running[$slot]);

            continue;
        }
        if (! $process->isRunning()) {
            if (str_contains($process->getOutput(), 'No tests found')) {
                stop("The filter found no test for {$mutation->file->getFilename()}:{$mutation->startLine}. Fix testsFor.\n");
            }
            $results[$mutation->id] = match (true) {
                $process->isSuccessful() => 'missed',
                preg_match('/Tests:\s.*\d+ failed/', $process->getOutput()) === 1 => 'caught',
                default => 'crashed',
            };
            unset($running[$slot]);
        }
    }
    usleep(20_000);
}

$counts = array_count_values($results) + ['caught' => 0, 'timed out' => 0, 'crashed' => 0, 'missed' => 0, 'not covered' => 0];
$rows = [];
$byFile = [];
foreach ($mutations as $mutation) {
    $file = str_replace(realpath(ROOT) . '/', '', (string) $mutation->file->getRealPath());
    $isCaught = in_array($results[$mutation->id], ['caught', 'timed out', 'crashed'], true);
    $byFile[$file] ??= ['caught' => 0, 'bugs' => 0];
    $byFile[$file]['caught'] += (int) $isCaught;
    $byFile[$file]['bugs']++;
    $rows[] = ['id' => $numberOf($mutation), 'result' => $results[$mutation->id], 'at' => "{$file}:{$mutation->startLine}", 'mutator' => class_basename($mutation->mutator), 'diff' => trim((string) preg_replace('/<\/?[^>]*>/', '', implode("\n", preg_grep('/^\s*<fg=(red|green)>/', explode("\n", $mutation->diff)) ?: [])))];
}
ksort($byFile);

$executable = 0;
$covered = 0;
foreach ($sources as $source) {
    foreach ($lines[$source->getRealPath()] ?? [] as $tests) {
        $executable += (int) is_array($tests);
        $covered += (int) (is_array($tests) && $tests !== []);
    }
}
$caught = $counts['caught'] + $counts['timed out'] + $counts['crashed'];
$report = [
    'score' => round(100 * $caught / max(1, count($mutations)), 1),
    'bugs' => count($mutations),
    'possible_bugs' => $possible,
    'counts' => $counts,
    'line_coverage' => round(100 * $covered / max(1, $executable), 1),
    'by_file' => $byFile,
    'bug_list' => $rows,
];
saveJson($report, $options['json'] ?? null);

echo "Caught {$caught} of {$report['bugs']} planted bugs: {$report['score']}% (sample of {$possible}). Line coverage: {$report['line_coverage']}%.\n";
echo json_encode($counts) . "\n";
foreach ($byFile as $file => $row) {
    echo "  {$row['caught']}/{$row['bugs']}  {$file}\n";
}
