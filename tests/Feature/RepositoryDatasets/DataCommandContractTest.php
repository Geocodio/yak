<?php

use App\Enums\DatasetUpdateStatus;
use App\Models\Dataset;
use App\Models\DatasetUpdate;
use App\Models\Repository;
use App\Services\Datasets\DatasetSandbox;
use App\Services\Datasets\DatasetUpdates;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\Support\LocalDatasetSandbox;

/*
 * The sample data commands run end to end through DatasetUpdates and DatasetVersions. The command runs for
 * real on this machine (see LocalDatasetSandbox); only Incus is faked, and a snapshot is a copy of the
 * volume folder that keeps times and modes. The commands read file:// URLs.
 */

afterEach(function () {
    if (isset($this->fifo) && is_resource($this->fifo)) {
        fclose($this->fifo);
    }

    if (isset($this->local)) {
        $this->local->cleanUp();
    }
});

/** @param array<string, string> $files path below the source folder => content */
function dataUpdateSource(array $files): void
{
    foreach ($files as $path => $content) {
        $file = test()->local->sourcePath() . '/' . $path;
        is_dir(dirname($file)) || mkdir(dirname($file), 0755, true);
        file_exists($file) && unlink($file);
        file_put_contents($file, $content);
    }
}

/** Starts an update an hour after the last one and, unless it is left running, takes it to its end. */
function dataUpdateContractRun(bool $leavesRunning = false): DatasetUpdate
{
    $test = test();
    $test->travel(1)->hours();
    Dataset::whereKey($test->dataset->id)->update(['next_check_at' => now()]);
    app(DatasetUpdates::class)->advance($test->dataset->fresh());

    if (! $leavesRunning) {
        $test->local->waitForExit();
        app(DatasetUpdates::class)->advance($test->dataset->fresh());
    }

    return $test->dataset->updates()->latest('id')->firstOrFail();
}

/** Makes a source file a pipe that stops in the middle, and kills the command once it has written a half file. */
function dataUpdateCutOff(string $path, string $partial): void
{
    $test = test();
    $source = $test->local->sourcePath() . '/' . $path;
    unlink($source);
    posix_mkfifo($source, 0644);
    $test->fifo = fopen($source, 'r+');
    fwrite($test->fifo, 'half of the data');
    fflush($test->fifo);

    $test->local->waitUntil(fn (): bool => file_exists($test->local->volumePath() . '/' . $partial), "the half-written file {$partial}");
    $test->local->kill();
    fclose($test->fifo);
    unlink($source);
}

/** @return array<string, string> the text files of the volume by path */
function dataUpdateVolumeFiles(): array
{
    $files = [];

    foreach (array_keys(test()->local->records(test()->local->volumePath())) as $path) {
        if (! str_ends_with($path, '.sqlite')) {
            $files[$path] = (string) file_get_contents(test()->local->volumePath() . "/{$path}");
        }
    }

    ksort($files);

    return $files;
}

/** The only snapshot left is a copy of the volume: the same files with the same sizes, times and modes. */
function dataUpdateExpectOnlySnapshot(string $name): void
{
    $local = test()->local;
    $modes = fn (string $folder): array => array_map(fn (string $path): int => fileperms("{$folder}/{$path}") & 0777, array_keys($local->records($folder)));

    expect(array_map('basename', glob($local->snapshotPath('*')) ?: []))->toBe([$name])
        ->and($local->records($local->snapshotPath($name)))->toBe($local->records($local->volumePath()))
        ->and($modes($local->snapshotPath($name)))->toBe($modes($local->volumePath()));
}

it('publishes, stays unchanged, updates one file and recovers from a cut off run', function (array $case) {
    Queue::fake();
    config(['yak.sandbox.incus_pool' => 'tank', 'yak.threads.pool_watermark_percent' => 80]);
    $this->travelTo('2026-12-14 03:00:00');
    $this->local = new LocalDatasetSandbox(base_path("tests/Fixtures/datasets/{$case['script']}.sh"));
    dataUpdateSource($case['first']);
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: sample\n  mount_path: /data/geo\n  command: \"SOURCE_URL=file://{$this->local->sourcePath()} .yak/data.sh\"\n"]);
    app()->instance(DatasetSandbox::class, $this->local);
    Process::fake(fn (PendingProcess $process) => $this->local->answer($process));
    $repository = Repository::factory()->create(['slug' => 'sample']);
    $this->dataset = app(DatasetUpdates::class)->sync($repository);
    app(DatasetUpdates::class)->enable($this->dataset, null, [], null);

    $first = dataUpdateContractRun();

    expect($first->status)->toBe(DatasetUpdateStatus::Changed)
        ->and($this->dataset->fresh()->currentVersion->version)->toBe('20261214-040000')
        ->and($this->dataset->fresh()->currentVersion->fingerprint)->toBe($this->local->fingerprint(''))
        ->and(dataUpdateVolumeFiles())->toEqual($case['first volume']);
    dataUpdateExpectOnlySnapshot('20261214-040000');
    $before = $this->local->records($this->local->volumePath());

    expect(dataUpdateContractRun()->status)->toBe(DatasetUpdateStatus::Unchanged)
        ->and($this->dataset->versions()->count())->toBe(1)
        ->and($this->local->records($this->local->volumePath()))->toBe($before);

    dataUpdateSource($case['change']);
    $changed = dataUpdateContractRun();

    $after = $this->local->records($this->local->volumePath());
    expect($changed->status)->toBe(DatasetUpdateStatus::Changed)
        ->and($this->dataset->fresh()->currentVersion->version)->toBe('20261214-060000')
        ->and(dataUpdateVolumeFiles())->toEqual($case['changed volume'])
        ->and(array_keys(array_diff_assoc($after, $before)))->toBe($case['rewritten']);
    dataUpdateExpectOnlySnapshot('20261214-060000');

    dataUpdateSource($case['before cut off']);
    dataUpdateContractRun(leavesRunning: true);
    dataUpdateCutOff($case['cut off'], $case['partial']);
    app(DatasetUpdates::class)->advance($this->dataset->fresh());

    $failed = $this->dataset->updates()->latest('id')->firstOrFail();
    expect($failed->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($failed->sandbox_name)->toBeNull()
        ->and($this->dataset->fresh()->currentVersion->version)->toBe('20261214-060000')
        ->and(array_map('basename', glob($this->local->snapshotPath('*')) ?: []))->toBe(['20261214-060000'])
        ->and(file_exists($this->local->volumePath() . '/' . $case['partial']))->toBeTrue();

    dataUpdateSource($case['after cut off']);

    expect(dataUpdateContractRun()->status)->toBe(DatasetUpdateStatus::Changed)
        ->and(dataUpdateVolumeFiles())->toEqual($case['final volume'])
        ->and(array_filter(array_keys($this->local->records($this->local->volumePath())), fn (string $path): bool => str_contains($path, '.partial')))->toBe([]);
    dataUpdateExpectOnlySnapshot('20261214-080000');

    if ($case['script'] === 'seeded-database') {
        $snapshot = $this->local->snapshotPath('20261214-080000');
        $query = new SymfonyProcess(['sqlite3', "{$snapshot}/accounts.sqlite", 'select name from accounts']);
        $query->mustRun();

        expect(fileperms("{$snapshot}/accounts.sqlite") & 0777)->toBe(0660)
            ->and(fileperms("{$snapshot}/catalog.sqlite") & 0777)->toBe(0660)
            ->and(fileperms("{$snapshot}/accounts.sql") & 0777)->toBe(0644)
            ->and(trim($query->getOutput()))->toBe('linus');
    }
})->with([
    'files.sh' => [[
        'script' => 'files',
        'first' => ['regions.csv' => "north,1\n", 'prices.csv' => "pen,2\n", 'notes.txt' => "first\n"],
        'first volume' => ['regions.csv' => "north,1\n", 'prices.csv' => "pen,2\n", 'notes.txt' => "first\n"],
        'change' => ['prices.csv' => "pen,3\npencil,4\n"],
        'changed volume' => ['regions.csv' => "north,1\n", 'prices.csv' => "pen,3\npencil,4\n", 'notes.txt' => "first\n"],
        'rewritten' => ['prices.csv'],
        'before cut off' => ['prices.csv' => "pen,5\n"],
        'cut off' => 'notes.txt',
        'partial' => 'notes.txt.partial',
        'after cut off' => ['notes.txt' => "second\n"],
        'final volume' => ['regions.csv' => "north,1\n", 'prices.csv' => "pen,5\n", 'notes.txt' => "second\n"],
    ]],
    'search-index.sh' => [[
        'script' => 'search-index',
        'first' => ['main/words.txt' => "the red green red the\n", 'main/stopwords.txt' => "the\n"],
        'first volume' => ['main/index.tsv' => "green\t1\nred\t2\n", 'main/stopwords.txt' => "the\n"],
        'change' => ['main/words.txt' => "the red green blue red\n"],
        'changed volume' => ['main/index.tsv' => "blue\t1\ngreen\t1\nred\t2\n", 'main/stopwords.txt' => "the\n"],
        'rewritten' => ['main/index.tsv'],
        'before cut off' => [],
        'cut off' => 'main/words.txt',
        'partial' => 'main/words.partial',
        'after cut off' => ['main/words.txt' => "red blue the\n"],
        'final volume' => ['main/index.tsv' => "blue\t1\nred\t1\n", 'main/stopwords.txt' => "the\n"],
    ]],
    'seeded-database.sh' => [[
        'script' => 'seeded-database',
        'first' => ['accounts.sql' => "create table accounts (name text);\ninsert into accounts values ('ada');\n", 'catalog.sql' => "create table items (name text);\ninsert into items values ('pen');\n"],
        'first volume' => ['accounts.sql' => "create table accounts (name text);\ninsert into accounts values ('ada');\n", 'catalog.sql' => "create table items (name text);\ninsert into items values ('pen');\n"],
        'change' => ['accounts.sql' => "create table accounts (name text);\ninsert into accounts values ('ada'), ('grace');\n"],
        'changed volume' => ['accounts.sql' => "create table accounts (name text);\ninsert into accounts values ('ada'), ('grace');\n", 'catalog.sql' => "create table items (name text);\ninsert into items values ('pen');\n"],
        'rewritten' => ['accounts.sql', 'accounts.sqlite'],
        'before cut off' => ['accounts.sql' => "create table accounts (name text);\ninsert into accounts values ('linus');\n"],
        'cut off' => 'catalog.sql',
        'partial' => 'catalog.sql.partial',
        'after cut off' => ['catalog.sql' => "create table items (name text);\ninsert into items values ('ink');\n"],
        'final volume' => ['accounts.sql' => "create table accounts (name text);\ninsert into accounts values ('linus');\n", 'catalog.sql' => "create table items (name text);\ninsert into items values ('ink');\n"],
    ]],
]);
