<?php

use App\Enums\ThreadSandboxState;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\ArtifactPersister;
use App\Services\SharedFiles\SharedFileIds;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadArtifacts;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('artifacts');
    Queue::fake();
    $this->sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $this->sandboxes);
    $this->thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $this->task = YakTask::factory()->create(['thread_id' => $this->thread->id]);
    $this->dealBoard = (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html'));
});

/** The sandbox answers one mid-turn pull of a single shared file. */
function pullSharedFile(FakeSandboxManager $sandboxes, Thread $thread, string $name, string $content): void
{
    $sandboxes->queueExecResult(Process::result(strlen($content) . "\n/tmp/yak-pull.test"));
    $sandboxes->queueExecResult(Process::result(base64_encode($content)));
    app(ThreadArtifacts::class)->collectShared($thread, [$name]);
}

function sharedFile(YakTask $task): Artifact
{
    return $task->artifacts()->shared()->with('versions')->sole();
}

it('keeps version 1 of a new shared HTML file with ids and leaves the stored file as the sandbox had it', function () {
    pullSharedFile($this->sandboxes, $this->thread, 'board.html', $this->dealBoard);

    $file = sharedFile($this->task);
    $disk = Storage::disk('artifacts');

    expect($disk->get($file->versionPath(1)))->toContain('data-yak-id')
        ->and($disk->get($file->disk_path))->toBe($this->dealBoard)
        ->and($file->content_hash)->toBe(md5($this->dealBoard))
        ->and($file->kept_from_version)->toBe(1)
        ->and($file->currentVersion())->toBe(1)
        ->and($file->hasKeptVersion(1))->toBeTrue()
        ->and($file->versionPath(1))->toBe("{$this->task->id}/shared-versions/{$file->public_id}/1.html");
});

it('keeps each changed version under its number', function () {
    $second = str_replace('Harbor Supply', 'Lakeside Supply', $this->dealBoard);
    pullSharedFile($this->sandboxes, $this->thread, 'board.html', $this->dealBoard);
    pullSharedFile($this->sandboxes, $this->thread, 'board.html', $second);

    $file = sharedFile($this->task);
    $disk = Storage::disk('artifacts');

    expect($file->currentVersion())->toBe(2)
        ->and($disk->get($file->versionPath(1)))->toContain('Harbor Supply')
        ->and($disk->get($file->versionPath(2)))->toContain('Lakeside Supply')->not->toContain('Harbor Supply')
        ->and($disk->get($file->disk_path))->toBe($second)
        ->and($file->content_hash)->toBe(md5($second))
        ->and($file->kept_from_version)->toBe(1)
        ->and($file->hasKeptVersion(2))->toBeTrue()
        ->and($file->hasKeptVersion(3))->toBeFalse();
});

it('keeps no copy and adds no version when the file is unchanged', function () {
    pullSharedFile($this->sandboxes, $this->thread, 'board.html', $this->dealBoard);
    pullSharedFile($this->sandboxes, $this->thread, 'board.html', $this->dealBoard);

    $file = sharedFile($this->task);

    expect($file->versions)->toHaveCount(0)
        ->and(Storage::disk('artifacts')->exists($file->versionPath(2)))->toBeFalse();
});

it('adds no version when the stored folder is scanned again', function () {
    pullSharedFile($this->sandboxes, $this->thread, 'board.html', $this->dealBoard);
    $file = sharedFile($this->task);
    Storage::disk('artifacts')->put($file->disk_path, $this->dealBoard . '<!-- edited on disk -->');

    ArtifactPersister::persist($this->task);

    expect(sharedFile($this->task)->versions)->toHaveCount(0)
        ->and(Storage::disk('artifacts')->exists($file->versionPath(2)))->toBeFalse();
});

it('starts keeping at the next version of a file saved before Yak kept versions', function () {
    pullSharedFile($this->sandboxes, $this->thread, 'board.html', $this->dealBoard);
    $file = sharedFile($this->task);
    Storage::disk('artifacts')->delete($file->versionPath(1));
    $file->update(['kept_from_version' => null]);
    expect($file->fresh()->hasKeptVersion(1))->toBeFalse();

    pullSharedFile($this->sandboxes, $this->thread, 'board.html', str_replace('Harbor Supply', 'Lakeside Supply', $this->dealBoard));

    $file = sharedFile($this->task);
    expect($file->currentVersion())->toBe(2)
        ->and($file->kept_from_version)->toBe(2)
        ->and($file->hasKeptVersion(1))->toBeFalse()
        ->and($file->hasKeptVersion(2))->toBeTrue()
        ->and(Storage::disk('artifacts')->exists($file->versionPath(1)))->toBeFalse()
        ->and(Storage::disk('artifacts')->exists($file->versionPath(2)))->toBeTrue();
});

it('keeps a non-HTML shared file byte for byte', function () {
    $bytes = "name,amount\nNorthwind,10\n";
    pullSharedFile($this->sandboxes, $this->thread, 'deals.csv', $bytes);

    $file = sharedFile($this->task);

    expect(Storage::disk('artifacts')->get($file->versionPath(1)))->toBe($bytes)
        ->and($file->versionPath(1))->toEndWith('/1.csv');
});

it('keeps the copy of a file collected at the end of a turn', function () {
    $source = sys_get_temp_dir() . '/yak-keep-' . uniqid();
    File::ensureDirectoryExists("{$source}/.yak-artifacts/shared");
    File::put("{$source}/.yak-artifacts/shared/board.html", $this->dealBoard);
    $archive = Process::run(['tar', '-cf', '-', '-C', $source, '.yak-artifacts'])->output();
    File::deleteDirectory($source);
    $this->sandboxes->queueExecResult(Process::result('', '', 0));
    $this->sandboxes->queueExecResult(Process::result());
    $this->sandboxes->queueExecResult(Process::result(strlen($archive) . "\n/tmp/yak-pull.test"));
    $this->sandboxes->queueExecResult(Process::result(base64_encode($archive)));

    app(ThreadArtifacts::class)->collect($this->thread);

    $file = sharedFile($this->task);
    expect(Storage::disk('artifacts')->get($file->versionPath(1)))->toContain('data-yak-id')
        ->and(Storage::disk('artifacts')->get($file->disk_path))->toBe($this->dealBoard);
});

it('records a shared file over the id caps and its next version, and keeps them without ids', function () {
    $table = fn (string $word): string => '<html><body><table>' . str_repeat("<tr><td>{$word}</td><td>b</td><td>c</td><td>d</td></tr>", 60_000) . '</table></body></html>';
    $started = microtime(true);

    pullSharedFile($this->sandboxes, $this->thread, 'large.html', $table('One'));
    pullSharedFile($this->sandboxes, $this->thread, 'large.html', $table('Two'));
    $file = sharedFile($this->task);

    expect(microtime(true) - $started)->toBeLessThan(10.0)
        ->and($file->currentVersion())->toBe(2)
        ->and(Storage::disk('artifacts')->get($file->versionPath(1)))->toBe($table('One'))
        ->and(Storage::disk('artifacts')->get($file->versionPath(2)))->toBe($table('Two'));
});

it('records a file and its next version that the id pass cannot parse within its memory limit, and keeps them as written, with little memory to spare', function (Closure $build) {
    $limit = ini_get('memory_limit');
    ini_set('memory_limit', (string) (memory_get_usage(true) + 96 * 1024 * 1024));

    try {
        pullSharedFile($this->sandboxes, $this->thread, 'heavy.html', $build('One'));
        pullSharedFile($this->sandboxes, $this->thread, 'heavy.html', $build('Two'));
    } finally {
        ini_set('memory_limit', $limit);
    }

    $file = sharedFile($this->task);

    expect($file->currentVersion())->toBe(2)
        ->and($file->content_hash)->toBe(md5($build('Two')))
        ->and(Storage::disk('artifacts')->get($file->versionPath(1)))->toBe($build('One'))
        ->and(Storage::disk('artifacts')->get($file->versionPath(2)))->toBe($build('Two'));
})->with([
    'formatting tags left open in front of many blocks' => [fn (string $word): string => "<html><body><p>{$word}" . implode('', array_map(fn (int $i): string => "<b a={$i}>", range(1, 100))) . str_repeat('<p>x', 5000)],
    'elements with many attributes' => [fn (string $word): string => "<html><body><h1>{$word}</h1>" . str_repeat('<div ' . implode(' ', array_map(fn (int $i): string => "a{$i}=1", range(1, 150))) . '>x</div>', 12000) . '</body></html>'],
]);

it('keeps a file over the byte cap as written without reading it whole', function () {
    $reads = recordArtifactReads();
    $large = fn (string $word): string => "<html><body><p>{$word}</p><!--" . str_repeat(' ', SharedFileIds::MAX_BYTES) . '--></body></html>';

    pullSharedFile($this->sandboxes, $this->thread, 'large.html', $large('One'));
    pullSharedFile($this->sandboxes, $this->thread, 'large.html', $large('Two'));
    $file = sharedFile($this->task);
    $readsDuringCollection = $reads->getArrayCopy();

    expect($readsDuringCollection)->not->toContain($file->disk_path)
        ->and($file->currentVersion())->toBe(2)
        ->and(md5_file(Storage::disk('artifacts')->path($file->versionPath(1))))->toBe(md5($large('One')))
        ->and(md5_file(Storage::disk('artifacts')->path($file->versionPath(2))))->toBe(md5($large('Two')));
});
