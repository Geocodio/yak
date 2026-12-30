<?php

use Symfony\Component\Process\Process;

/* The sample search index command takes the versions that Yak asks for. It needs no app, so it runs on its own. */

beforeEach(function () {
    $this->folder = sys_get_temp_dir() . '/yak-sample-' . bin2hex(random_bytes(6));
    mkdir($this->folder . '/volume', 0755, true);

    foreach (['main' => ["red green red\n", "green\n"], 'alpha' => ["one two\n", "two\n"], 'beta' => ["three\n", "\n"]] as $version => [$words, $stopWords]) {
        mkdir("{$this->folder}/source/{$version}", 0755, true);
        file_put_contents("{$this->folder}/source/{$version}/words.txt", $words);
        file_put_contents("{$this->folder}/source/{$version}/stopwords.txt", $stopWords);
    }
});

afterEach(fn () => (new Process(['rm', '-rf', $this->folder]))->mustRun());

function dataUpdateBuildIndex(string $versions): Process
{
    $process = new Process(['bash', dirname(__DIR__, 2) . '/Fixtures/datasets/search-index.sh'], test()->folder, [
        'SOURCE_URL' => 'file://' . test()->folder . '/source',
        'YAK_DATA_DIR' => test()->folder . '/volume',
        'YAK_DATA_VERSIONS' => $versions,
    ]);
    $process->run();

    return $process;
}

/** @return array<string, string> content and modification time of each file of the volume, by path */
function dataUpdateIndexFiles(): array
{
    clearstatcache();
    $files = [];

    foreach (glob(test()->folder . '/volume/*/*') ?: [] as $file) {
        $files[substr($file, strlen(test()->folder . '/volume/'))] = filemtime($file) . ':' . file_get_contents($file);
    }

    return $files;
}

it('builds an index per wanted version, removes the others, and reads blank as main', function () {
    expect(dataUpdateBuildIndex('main alpha beta')->isSuccessful())->toBeTrue();
    $all = dataUpdateIndexFiles();

    expect(array_map(fn (string $file): string => substr($file, strpos($file, ':') + 1), $all))->toBe([
        'alpha/index.tsv' => "one\t1\n",
        'alpha/stopwords.txt' => "two\n",
        'beta/index.tsv' => "three\t1\n",
        'beta/stopwords.txt' => "\n",
        'main/index.tsv' => "red\t2\n",
        'main/stopwords.txt' => "green\n",
    ]);

    expect(dataUpdateBuildIndex('main alpha')->isSuccessful())->toBeTrue()
        ->and(dataUpdateIndexFiles())->toBe(array_diff_key($all, ['beta/index.tsv' => true, 'beta/stopwords.txt' => true]))
        ->and(is_dir($this->folder . '/volume/beta'))->toBeFalse();

    expect(dataUpdateBuildIndex('  ')->isSuccessful())->toBeTrue()
        ->and(array_keys(dataUpdateIndexFiles()))->toBe(['main/index.tsv', 'main/stopwords.txt']);
});

it('refuses a version that is not a plain folder name before it touches a file', function (string $versions) {
    mkdir($this->folder . '/volume/other');
    file_put_contents($this->folder . '/volume/other/keep.txt', 'a folder that no version names');
    file_put_contents($this->folder . '/notes', 'a file in the working directory');
    $before = (new Process(['find', $this->folder]))->mustRun()->getOutput();

    $process = dataUpdateBuildIndex($versions);

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getErrorOutput())->toContain('refusing version')
        ->and((new Process(['find', $this->folder]))->mustRun()->getOutput())->toBe($before);
})->with(['..', '-p', 'a/b', '*', 'main *']);
