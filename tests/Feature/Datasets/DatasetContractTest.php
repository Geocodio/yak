<?php

use App\DataTransferObjects\DatasetUnitState;
use App\Enums\DatasetUpdateStatus;
use App\Enums\DatasetVersionStatus;
use App\Models\Dataset;
use App\Models\DatasetUpdate;
use App\Models\Repository;
use App\Services\Datasets\DatasetConfig;
use App\Services\Datasets\DatasetSandbox;
use App\Services\Datasets\DatasetSecrets;
use App\Services\Datasets\DatasetUpdates;
use Carbon\CarbonImmutable;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\Support\LocalDatasetSandbox;

/*
 * Three sample data commands run end to end through DatasetUpdates and DatasetVersions. The command runs
 * for real on this machine (see LocalDatasetSandbox); only Incus is faked, and a snapshot is a copy of the
 * volume folder that keeps times and modes. No test touches the network: the commands read file:// URLs.
 */

beforeEach(function () {
    Queue::fake();
    config(['yak.sandbox.incus_pool' => 'tank', 'yak.threads.pool_watermark_percent' => 80]);
});

afterEach(function () {
    if (isset($this->fifo) && is_resource($this->fifo)) {
        fclose($this->fifo);
    }

    if (isset($this->local)) {
        $this->local->cleanUp();
    }
});

/** One dataset for a sample command, with the command's files as the source. */
function contractWorld(string $script, array $source): void
{
    $test = test();
    $test->local = new LocalDatasetSandbox(base_path("tests/Fixtures/datasets/{$script}.sh"));
    contractSource($source);
    $url = 'file://' . $test->local->sourcePath();
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: sample\n  mount_path: /data/geo\n  command: \"SOURCE_URL={$url} .yak/data.sh\"\n"]);

    $test->repository = Repository::factory()->create(['slug' => 'sample']);
    app()->instance(DatasetSandbox::class, $test->local);
    Process::fake(fn (PendingProcess $process) => $test->local->answer($process));

    $updates = app(DatasetUpdates::class);
    $test->dataset = $updates->sync($test->repository);
    expect($updates->enable($test->dataset, null, $test->dataset->secret_names ?? [], $test->dataset->declared_size_gb))->toBeNull();
    $test->clock = CarbonImmutable::parse('2026-12-14 03:00:00');
}

/** @param array<string, string> $files path below the source folder => content */
function contractSource(array $files): void
{
    foreach ($files as $path => $content) {
        $file = test()->local->sourcePath() . '/' . $path;
        is_dir(dirname($file)) || mkdir(dirname($file), 0755, true);
        file_exists($file) && unlink($file);
        file_put_contents($file, $content);
    }
}

/** Starts an update an hour after the last one and returns it when it has ended, or after it was killed. */
function contractRun(bool $isCutOff = false): DatasetUpdate
{
    $test = test();
    $test->clock = $test->clock->addHour();
    $test->travelTo($test->clock);
    Dataset::whereKey($test->dataset->id)->update(['next_check_at' => now()->subMinute()]);

    app(DatasetUpdates::class)->advance($test->dataset->fresh());

    if ($isCutOff) {
        return $test->dataset->updates()->latest('id')->firstOrFail();
    }

    $test->local->waitForExit();
    app(DatasetUpdates::class)->advance($test->dataset->fresh());

    return $test->dataset->updates()->latest('id')->firstOrFail();
}

/**
 * Makes `$path` of the source a pipe that has delivered half of its data and no more, so the command stops
 * in the middle of the download, and ends the command once its half-written file is on the volume.
 */
function contractCutOff(string $path, string $partialInVolume): void
{
    $test = test();
    $source = $test->local->sourcePath() . '/' . $path;
    file_exists($source) && unlink($source);
    posix_mkfifo($source, 0644);
    $test->fifo = fopen($source, 'r+');
    fwrite($test->fifo, 'half of the data');
    fflush($test->fifo);

    $partial = $test->local->volumePath() . '/' . $partialInVolume;
    $test->local->waitUntil(function () use ($test, $partial, $partialInVolume): bool {
        expect($test->local->state(''))->toBe(DatasetUnitState::Running, "The command ended before {$partialInVolume} appeared: " . $test->local->output());

        return file_exists($partial);
    }, "the half-written file {$partialInVolume}");

    $test->local->kill();
    fclose($test->fifo);
    unlink($source);
}

/** @return array<string, string> the text files below a folder by path */
function contractFiles(string $folder): array
{
    $files = [];
    foreach (test()->local->records($folder) as $path => $details) {
        if (! str_ends_with($path, '.sqlite')) {
            $files[$path] = (string) file_get_contents("{$folder}/{$path}");
        }
    }

    ksort($files);

    return $files;
}

/** @return array<string, string> size and time of each file, to see which ones a run rewrote */
function contractTimes(string $folder): array
{
    return test()->local->records($folder);
}

function contractSnapshotNames(): array
{
    $names = glob(test()->local->snapshotPath('*')) ?: [];

    return array_map('basename', $names);
}

/** The snapshot is a copy: the same files with the same sizes, times and modes. */
function contractExpectSnapshotIsCopy(string $name): void
{
    $local = test()->local;
    $modes = fn (string $folder): array => array_map(fn (string $path): int => fileperms("{$folder}/{$path}") & 0777, array_keys($local->records($folder)));

    expect($local->records($local->snapshotPath($name)))->toBe($local->records($local->volumePath()))
        ->and($modes($local->snapshotPath($name)))->toBe($modes($local->volumePath()));
}

dataset('commands', [
    'files.sh' => [[
        'script' => 'files',
        'first' => ['regions.csv' => "north,1\n", 'prices.csv' => "pen,2\n", 'notes.txt' => "first\n"],
        'firstVolume' => ['regions.csv' => "north,1\n", 'prices.csv' => "pen,2\n", 'notes.txt' => "first\n"],
        'change' => ['prices.csv' => "pen,3\npencil,4\n"],
        'changedVolume' => ['regions.csv' => "north,1\n", 'prices.csv' => "pen,3\npencil,4\n", 'notes.txt' => "first\n"],
        'changed' => ['prices.csv'],
        'kept' => ['regions.csv', 'notes.txt'],
        'cutOff' => ['source' => 'notes.txt', 'partial' => 'notes.txt.partial', 'before' => ['prices.csv' => "pen,5\n"], 'after' => ['notes.txt' => "second\n"]],
        'finalVolume' => ['regions.csv' => "north,1\n", 'prices.csv' => "pen,5\n", 'notes.txt' => "second\n"],
    ]],
    'search-index.sh' => [[
        'script' => 'search-index',
        'first' => ['main/words.txt' => "the red green red the\n", 'main/stopwords.txt' => "the\n"],
        'firstVolume' => ['main/index.tsv' => "green\t1\nred\t2\n", 'main/stopwords.txt' => "the\n"],
        'change' => ['main/words.txt' => "the red green blue red\n"],
        'changedVolume' => ['main/index.tsv' => "blue\t1\ngreen\t1\nred\t2\n", 'main/stopwords.txt' => "the\n"],
        'changed' => ['main/index.tsv'],
        'kept' => ['main/stopwords.txt'],
        'cutOff' => ['source' => 'main/words.txt', 'partial' => 'main/words.partial', 'before' => [], 'after' => ['main/words.txt' => "red blue the\n"]],
        'finalVolume' => ['main/index.tsv' => "blue\t1\nred\t1\n", 'main/stopwords.txt' => "the\n"],
    ]],
    'seeded-database.sh' => [[
        'script' => 'seeded-database',
        'first' => ['accounts.sql' => "create table accounts (name text);\ninsert into accounts values ('ada');\n", 'catalog.sql' => "create table items (name text);\ninsert into items values ('pen');\n"],
        'firstVolume' => ['accounts.sql' => "create table accounts (name text);\ninsert into accounts values ('ada');\n", 'catalog.sql' => "create table items (name text);\ninsert into items values ('pen');\n"],
        'change' => ['accounts.sql' => "create table accounts (name text);\ninsert into accounts values ('ada'), ('grace');\n"],
        'changedVolume' => ['accounts.sql' => "create table accounts (name text);\ninsert into accounts values ('ada'), ('grace');\n", 'catalog.sql' => "create table items (name text);\ninsert into items values ('pen');\n"],
        'changed' => ['accounts.sql', 'accounts.sqlite'],
        'kept' => ['catalog.sql', 'catalog.sqlite'],
        'cutOff' => ['source' => 'catalog.sql', 'partial' => 'catalog.sql.partial', 'before' => ['accounts.sql' => "create table accounts (name text);\ninsert into accounts values ('linus');\n"], 'after' => ['catalog.sql' => "create table items (name text);\ninsert into items values ('ink');\n"]],
        'finalVolume' => ['accounts.sql' => "create table accounts (name text);\ninsert into accounts values ('linus');\n", 'catalog.sql' => "create table items (name text);\ninsert into items values ('ink');\n"],
    ]],
]);

it('publishes the first run as a snapshot of the files', function (array $case) {
    contractWorld($case['script'], $case['first']);

    $update = contractRun();

    $dataset = $this->dataset->fresh();
    expect($update->status)->toBe(DatasetUpdateStatus::Changed)
        ->and($dataset->currentVersion->version)->toBe('20261214-040000')
        ->and($dataset->currentVersion->fingerprint)->toBe($this->local->fingerprint(''))
        ->and(contractFiles($this->local->volumePath()))->toEqual($case['firstVolume'])
        ->and(contractSnapshotNames())->toBe(['20261214-040000']);
    contractExpectSnapshotIsCopy('20261214-040000');
})->with('commands');

it('takes no new snapshot when nothing changed', function (array $case) {
    contractWorld($case['script'], $case['first']);
    contractRun();
    $times = contractTimes($this->local->volumePath());

    $update = contractRun();

    expect($update->status)->toBe(DatasetUpdateStatus::Unchanged)
        ->and($this->dataset->versions()->count())->toBe(1)
        ->and(contractSnapshotNames())->toBe(['20261214-040000'])
        ->and(contractTimes($this->local->volumePath()))->toBe($times);
})->with('commands');

it('takes a new snapshot for one changed file and leaves the other files alone', function (array $case) {
    contractWorld($case['script'], $case['first']);
    contractRun();
    $before = contractTimes($this->local->volumePath());
    contractSource($case['change']);

    $update = contractRun();

    $after = contractTimes($this->local->volumePath());
    $dataset = $this->dataset->fresh();
    expect($update->status)->toBe(DatasetUpdateStatus::Changed)
        ->and($dataset->currentVersion->version)->toBe('20261214-050000')
        ->and($dataset->versions()->where('status', DatasetVersionStatus::Retired)->pluck('version')->all())->toBe(['20261214-040000'])
        ->and(contractSnapshotNames())->toBe(['20261214-050000'])
        ->and(contractFiles($this->local->volumePath()))->toEqual($case['changedVolume']);
    foreach ($case['changed'] as $path) {
        expect($after[$path])->not->toBe($before[$path]);
    }
    foreach ($case['kept'] as $path) {
        expect($after[$path])->toBe($before[$path]);
    }
    contractExpectSnapshotIsCopy('20261214-050000');
})->with('commands');

it('ends a cut off run as failed and finishes with what is there on the next run', function (array $case) {
    contractWorld($case['script'], $case['first']);
    contractRun();
    contractSource($case['cutOff']['before']);

    contractRun(isCutOff: true);
    contractCutOff($case['cutOff']['source'], $case['cutOff']['partial']);
    app(DatasetUpdates::class)->advance($this->dataset->fresh());

    $failed = $this->dataset->updates()->latest('id')->firstOrFail();
    expect($failed->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($failed->sandbox_name)->toBeNull()
        ->and($this->dataset->fresh()->currentVersion->version)->toBe('20261214-040000')
        ->and(contractSnapshotNames())->toBe(['20261214-040000'])
        ->and(file_exists($this->local->volumePath() . '/' . $case['cutOff']['partial']))->toBeTrue();

    contractSource($case['cutOff']['after']);
    $update = contractRun();

    expect($update->status)->toBe(DatasetUpdateStatus::Changed)
        ->and($this->dataset->fresh()->currentVersion->version)->toBe('20261214-060000')
        ->and(contractFiles($this->local->volumePath()))->toEqual($case['finalVolume'])
        ->and(array_filter(array_keys(contractTimes($this->local->volumePath())), fn (string $path): bool => str_contains($path, '.partial')))->toBe([])
        ->and(contractSnapshotNames())->toBe(['20261214-060000']);
    contractExpectSnapshotIsCopy('20261214-060000');
})->with('commands');

it('keeps the modes of the database files in the snapshot', function () {
    contractWorld('seeded-database', [
        'accounts.sql' => "create table accounts (name text);\ninsert into accounts values ('ada');\n",
        'catalog.sql' => "create table items (name text);\ninsert into items values ('pen');\n",
    ]);

    contractRun();

    $snapshot = $this->local->snapshotPath('20261214-040000');
    $query = new SymfonyProcess(['sqlite3', "{$snapshot}/accounts.sqlite", 'select name from accounts']);
    $query->mustRun();
    expect(fileperms("{$snapshot}/accounts.sqlite") & 0777)->toBe(0660)
        ->and(fileperms("{$snapshot}/catalog.sqlite") & 0777)->toBe(0660)
        ->and(fileperms("{$snapshot}/accounts.sql") & 0777)->toBe(0644)
        ->and(trim($query->getOutput()))->toBe('ada');
});

it('builds an index per wanted version and removes the one that is no longer wanted', function () {
    contractWorld('search-index', [
        'main/words.txt' => "red green red\n", 'main/stopwords.txt' => "green\n",
        'alpha/words.txt' => "one two\n", 'alpha/stopwords.txt' => "two\n",
        'beta/words.txt' => "three\n", 'beta/stopwords.txt' => "\n",
    ]);
    $run = fn (array $versions): ?string => contractSandboxRun($versions);

    $withAll = $run(['main', 'alpha', 'beta']);
    $times = contractTimes($this->local->volumePath());

    expect(contractFiles($this->local->volumePath()))->toBe([
        'alpha/index.tsv' => "one\t1\n",
        'alpha/stopwords.txt' => "two\n",
        'beta/index.tsv' => "three\t1\n",
        'beta/stopwords.txt' => "\n",
        'main/index.tsv' => "red\t2\n",
        'main/stopwords.txt' => "green\n",
    ]);

    $withTwo = $run(['main', 'alpha']);

    expect($withTwo)->not->toBe($withAll)
        ->and(array_keys(contractFiles($this->local->volumePath())))->toBe(['alpha/index.tsv', 'alpha/stopwords.txt', 'main/index.tsv', 'main/stopwords.txt'])
        ->and(is_dir($this->local->volumePath() . '/beta'))->toBeFalse()
        ->and(contractTimes($this->local->volumePath()))->toBe(array_diff_key($times, ['beta/index.tsv' => true, 'beta/stopwords.txt' => true]));
});

it('refuses a version that is not a plain folder name before it touches a file', function (array $versions) {
    contractWorld('search-index', ['main/words.txt' => "red\n", 'main/stopwords.txt' => "the\n"]);
    contractSandboxRun(['main']);
    $outside = fn (): array => array_filter(
        $this->local->records(dirname($this->local->volumePath())),
        fn (string $path): bool => ! str_starts_with($path, 'run/') && ! str_starts_with($path, 'workspace/'),
        ARRAY_FILTER_USE_KEY,
    );

    $this->local->create($this->dataset, $this->repository, DatasetConfig::fromRepository($this->repository));
    file_put_contents($this->local->workspacePath() . '/notes', 'a file in the working directory');
    mkdir($this->local->volumePath() . '/other');
    file_put_contents($this->local->volumePath() . '/other/keep.txt', 'a folder that no version names');
    $before = $outside();
    $this->local->start($this->dataset, DatasetConfig::fromRepository($this->repository), $versions);
    $this->local->waitForExit();

    expect($this->local->state(''))->toBe(DatasetUnitState::Failed)
        ->and($this->local->outputTail('', DatasetSecrets::for(DatasetConfig::fromRepository($this->repository))))->toContain('refusing version')
        ->and($outside())->toBe($before);
})->with([[['..']], [['-p']], [['a/b']], [['*']], [['main', '*']]]);

it('builds the main version when the list of versions only holds white space', function () {
    contractWorld('search-index', ['main/words.txt' => "red\n", 'main/stopwords.txt' => "the\n"]);
    mkdir($this->local->volumePath() . '/old');
    file_put_contents($this->local->volumePath() . '/old/index.tsv', "gone\t1\n");

    contractSandboxRun(['  ']);

    expect(array_keys(contractFiles($this->local->volumePath())))->toBe(['main/index.tsv', 'main/stopwords.txt']);
});

/** One run of the command in the sandbox itself, with the wanted versions; returns the fingerprint. */
function contractSandboxRun(array $versions): ?string
{
    $test = test();
    $config = DatasetConfig::fromRepository($test->repository);
    $test->local->create($test->dataset, $test->repository, $config);
    $test->local->start($test->dataset, $config, $versions);
    $test->local->waitForExit();
    expect($test->local->state(''))->toBe(DatasetUnitState::Succeeded);
    $test->local->remove('');

    return $test->local->fingerprint('');
}
