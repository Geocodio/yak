<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * People copy the example command of docs/datasets.md, so it runs here for real, against file:// addresses.
 */
beforeEach(function (): void {
    $this->root = sys_get_temp_dir() . '/yak-dataset-docs-' . Str::random(8);
    File::makeDirectory($this->root . '/source', recursive: true);
    File::makeDirectory($this->root . '/data');
    $script = Str::betweenFirst(File::get(base_path('docs/datasets.md')), "```bash\n#!/usr", "\n```");
    File::put($this->root . '/data.sh', '#!/usr' . $script);
    $this->publish = function (string $content, ?string $checksum = null): void {
        File::put($this->root . '/source/test.sqlite', $content);
        File::put($this->root . '/source/test.sqlite.sha256', ($checksum ?? hash('sha256', $content)) . "  test.sqlite\n");
    };
    $this->download = function (): Process {
        $process = new Process(['bash', $this->root . '/data.sh'], env: ['YAK_DATA_DIR' => $this->root . '/data', 'DATABASE_TOKEN' => 'token', 'SOURCE_URL' => 'file://' . $this->root . '/source']);
        $process->run();

        return $process;
    };
});

afterEach(fn () => File::deleteDirectory($this->root));

it('downloads the data, does nothing when it did not change, and replaces it when it did', function (): void {
    ($this->publish)('first');
    expect(($this->download)()->getExitCode())->toBe(0)
        ->and(File::get($this->root . '/data/test.sqlite'))->toBe('first');

    touch($this->root . '/data/test.sqlite', 1_700_000_000);
    expect(($this->download)()->getOutput())->toBe("Nothing changed.\n");
    clearstatcache();
    expect(filemtime($this->root . '/data/test.sqlite'))->toBe(1_700_000_000);

    ($this->publish)('second');
    expect(($this->download)()->getExitCode())->toBe(0)
        ->and(File::get($this->root . '/data/test.sqlite'))->toBe('second');
});

it('fails and keeps the old data when the download is broken, and recovers with the next run', function (): void {
    ($this->publish)('first');
    ($this->download)();
    ($this->publish)('broken', hash('sha256', 'second'));

    expect(($this->download)()->getExitCode())->not->toBe(0)
        ->and(File::get($this->root . '/data/test.sqlite'))->toBe('first');

    ($this->publish)('second');
    expect(($this->download)()->getExitCode())->toBe(0)
        ->and(File::get($this->root . '/data/test.sqlite'))->toBe('second')
        ->and(File::glob($this->root . '/data/*.partial'))->toBe([]);
});

it('has a heading for every link from the dataset pages into the docs', function (): void {
    $anchors = collect(config('docs.anchors'))->filter(fn (string $path, string $key): bool => str_starts_with($key, 'datasets'));
    $headings = Str::of(File::get(base_path('docs/datasets.md')))->matchAll('/^#+ (.+)$/m')->map(fn (string $heading): string => Str::slug($heading));

    expect($anchors)->not->toBeEmpty();
    foreach ($anchors as $path) {
        expect($path)->toStartWith('datasets/');
        str_contains($path, '#') && expect($headings)->toContain(Str::after($path, '#'));
    }
});
