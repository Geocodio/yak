<?php

use App\Models\Artifact;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\ArtifactPersister;
use App\Services\SharedFiles\SharedFileIds;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/Notes/NoteTestHelpers.php';

beforeEach(function () {
    Storage::fake('artifacts');
    $this->task = YakTask::factory()->create();
    $this->dealBoard = (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html'));
});

/** Records a shared file the way a collection does once the sandbox folder is on the artifacts disk. */
function persistSharedContent(YakTask $task, string $name, string $content): Artifact
{
    Storage::disk('artifacts')->put("{$task->id}/.yak-artifacts/shared/{$name}", $content);
    ArtifactPersister::persist($task);

    return $task->artifacts()->shared()->with('versions')->where('filename', $name)->sole();
}

it('keeps a copy with ids of each changed version and leaves the stored file as the sandbox had it', function () {
    $disk = Storage::disk('artifacts');
    $second = str_replace('Harbor Supply', 'Lakeside Supply', $this->dealBoard);

    $file = persistSharedContent($this->task, 'board.html', $this->dealBoard);

    expect($disk->get($file->versionPath(1)))->toContain('data-yak-id')
        ->and($disk->get($file->disk_path))->toBe($this->dealBoard)
        ->and($file->content_hash)->toBe(md5($this->dealBoard))
        ->and($file->kept_from_version)->toBe(1)
        ->and($file->currentVersion())->toBe(1)
        ->and($file->versionPath(1))->toBe("{$this->task->id}/shared-versions/{$file->public_id}/1.html");

    $file = persistSharedContent($this->task, 'board.html', $this->dealBoard);
    expect($file->versions)->toHaveCount(0)
        ->and($disk->exists($file->versionPath(2)))->toBeFalse();

    $disk->put($file->disk_path, $this->dealBoard . '<!-- edited on disk -->');
    ArtifactPersister::persist($this->task);
    expect($file->versions()->count())->toBe(0)
        ->and($disk->exists($file->versionPath(2)))->toBeFalse();

    $file = persistSharedContent($this->task, 'board.html', $second);

    expect($file->currentVersion())->toBe(2)
        ->and($disk->get($file->versionPath(1)))->toContain('Harbor Supply')
        ->and($disk->get($file->versionPath(2)))->toContain('Lakeside Supply')->toContain('data-yak-id')->not->toContain('Harbor Supply')
        ->and($disk->get($file->disk_path))->toBe($second)
        ->and($file->content_hash)->toBe(md5($second))
        ->and($file->kept_from_version)->toBe(1)
        ->and($file->hasKeptVersion(2))->toBeTrue()
        ->and($file->hasKeptVersion(3))->toBeFalse();
});

it('starts keeping at the next version of a file saved before Yak kept versions', function () {
    $file = persistSharedContent($this->task, 'deals.csv', 'a,b');
    Storage::disk('artifacts')->delete($file->versionPath(1));
    $file->update(['kept_from_version' => null]);
    expect($file->hasKeptVersion(1))->toBeFalse();

    $file = persistSharedContent($this->task, 'deals.csv', 'c,d');

    expect($file->currentVersion())->toBe(2)
        ->and($file->kept_from_version)->toBe(2)
        ->and($file->hasKeptVersion(1))->toBeFalse()
        ->and($file->hasKeptVersion(2))->toBeTrue()
        ->and(Storage::disk('artifacts')->exists($file->versionPath(1)))->toBeFalse()
        ->and(Storage::disk('artifacts')->get($file->versionPath(2)))->toBe('c,d')
        ->and($file->versionPath(2))->toEndWith('/2.csv');
});

it('keeps the copy of a file collected at the end of a turn', function () {
    $file = collectSharedHtml(Thread::findOrFail(tap($this->task)->update(['thread_id' => Thread::factory()->create()->id])->thread_id), $this->dealBoard);

    expect(Storage::disk('artifacts')->get($file->versionPath(1)))->toContain('data-yak-id')
        ->and(Storage::disk('artifacts')->get($file->disk_path))->toBe($this->dealBoard);
});

it('keeps a file over the tag cap as written, without ids', function () {
    $page = fn (string $word): string => '<html><body><p>' . $word . '</p>' . str_repeat('<br>', SharedFileIds::MAX_TAGS) . '</body></html>';

    persistSharedContent($this->task, 'large.html', $page('One'));
    $file = persistSharedContent($this->task, 'large.html', $page('Two'));

    expect($file->currentVersion())->toBe(2)
        ->and(Storage::disk('artifacts')->get($file->versionPath(1)))->toBe($page('One'))
        ->and(Storage::disk('artifacts')->get($file->versionPath(2)))->toBe($page('Two'));
});

it('keeps a file the id pass cannot parse within its memory limit as written, with little memory to spare', function (string $before, string $after) {
    // Formatting tags left open in front of many blocks are rebuilt inside every block.
    $html = $before . implode('', array_map(fn (int $i): string => "<b a={$i}>", range(1, 100))) . str_repeat('<p>x', 5000) . $after;
    $limit = (string) ini_get('memory_limit');
    ini_set('memory_limit', (string) (memory_get_usage(true) + 96 * 1024 * 1024));

    try {
        $file = persistSharedContent($this->task, 'heavy.html', $html);
    } finally {
        ini_set('memory_limit', $limit);
    }

    expect($file->content_hash)->toBe(md5($html))
        ->and(Storage::disk('artifacts')->get($file->versionPath(1)))->toBe($html);
})->with([
    'as sent' => ['<html><body><p>', ''],
    'only once the pass has written it out' => ['<html><body><form><math><mtext></form><form><mglyph><style></math><p>', '</style></mglyph></form></mtext></math></form></body></html>'],
]);

it('keeps a file over the byte cap as written without reading it whole', function () {
    $reads = recordArtifactReads();
    $large = fn (string $word): string => "<html><body><p>{$word}</p><!--" . str_repeat(' ', SharedFileIds::MAX_BYTES) . '--></body></html>';

    persistSharedContent($this->task, 'large.html', $large('One'));
    $file = persistSharedContent($this->task, 'large.html', $large('Two'));

    expect($reads->getArrayCopy())->not->toContain($file->disk_path)
        ->and($file->currentVersion())->toBe(2)
        ->and(md5_file(Storage::disk('artifacts')->path($file->versionPath(1))))->toBe(md5($large('One')))
        ->and(md5_file(Storage::disk('artifacts')->path($file->versionPath(2))))->toBe(md5($large('Two')));
});
