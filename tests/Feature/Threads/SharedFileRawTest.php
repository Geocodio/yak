<?php

use App\Enums\ThreadVisibility;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ArtifactPersister;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

beforeEach(function () {
    Storage::fake('artifacts');
    $this->owner = User::factory()->create();
    $this->stranger = User::factory()->create();
    $thread = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->owner->id]);
    $this->task = YakTask::factory()->create(['thread_id' => $thread->id]);
});

/**
 * A stored shared file with the kept copies of its versions, the last one current.
 *
 * @param  list<?string>  $versions  null is a version whose bytes Yak did not keep
 */
function rawStoredSharedFile(YakTask $task, string $name, array $versions): Artifact
{
    $disk = Storage::disk('artifacts');
    $file = Artifact::factory()->shared($name)->create(['yak_task_id' => $task->id, 'disk_path' => "{$task->id}/shared/{$name}"]);
    $disk->put($file->disk_path, (string) end($versions));
    $kept = array_key_first(array_filter($versions, fn (?string $content): bool => $content !== null));
    $file->update(['kept_from_version' => $kept === null ? null : $kept + 1]);

    foreach ($versions as $index => $content) {
        if ($index > 0) {
            $file->versions()->create(['version' => $index + 1, 'content_hash' => md5((string) $content)]);
        }

        if ($content !== null) {
            $disk->put($file->versionPath($index + 1), $content);
        }
    }

    return $file;
}

function servedBytes(TestResponse $response): string
{
    $base = $response->assertOk()->baseResponse;

    return $base instanceof StreamedResponse
        ? $response->streamedContent()
        : (string) file_get_contents($base->getFile()->getPathname());
}

const SHARED_RAW_VARIANTS = ['', 'notes=1', 'version=1', 'notes=1&version=1', 'still=1', 'download=1', 'download=1&notes=1'];

it('ends the animations of a page for its small picture and leaves the file itself as it is', function () {
    $file = rawStoredSharedFile($this->task, 'board.html', ['<p>Board</p>']);
    $url = "/files/{$file->public_id}/raw?version=1";

    expect(servedBytes($this->actingAs($this->owner)->get("{$url}&still=1")))->toStartWith('<p>Board</p>')->toContain('animation-iteration-count:1!important')
        ->and(servedBytes($this->actingAs($this->owner)->get($url)))->toBe('<p>Board</p>');
});

it('serves the collected page with the notes script first in head and its scripts and styles as written', function () {
    Storage::disk('artifacts')->put("{$this->task->id}/.yak-artifacts/shared/board.html", (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html')));
    ArtifactPersister::persist($this->task);
    $file = $this->task->artifacts()->shared()->sole();
    $script = (string) file_get_contents(public_path('yak-notes.js'));

    foreach (['', 'notes=1', 'notes=1&version=1'] as $query) {
        $body = servedBytes($this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?{$query}"));

        expect($body)->toContain('for (var i = 1; i < 4 && i >= 0; i++) {')
            ->toContain("html += '<li class=\"followup\">Follow-up ' + i + '</li>';")
            ->toContain('.columns > .column { padding: 4px; }')
            ->toMatch('/Call back<br data-yak-id="[^"]+">this week/')
            ->not->toContain('</br>')
            ->not->toContain('</img>');

        if ($query !== '') {
            expect($body)->toContain('<head><script>' . $script . '</script>')
                ->and(strpos($body, '<script>'))->toBeLessThan(strpos($body, '<title>'));
        }
    }
});

it('keeps the sandbox policy, nosniff and the file name on every variant', function () {
    $file = rawStoredSharedFile($this->task, 'board.html', ['<html><head></head><body>Hi</body></html>']);

    foreach (SHARED_RAW_VARIANTS as $query) {
        $headers = $this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?{$query}")->assertOk()->headers;

        expect($headers->get('Content-Security-Policy'))->toBe('sandbox allow-scripts')
            ->and($headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and($headers->get('Content-Disposition'))->toStartWith(str_contains($query, 'download') ? 'attachment' : 'inline')->toContain('filename=board.html')
            ->and($headers->get('Cache-Control'))->toContain('no-cache')
            ->and($headers->get('Content-Type'))->toContain('text/html');
    }
});

it('serves the kept version that is asked for, and 404 for any other value', function () {
    $file = rawStoredSharedFile($this->task, 'board.html', ['<p>first</p>', '<p>second</p>']);
    $get = fn (string $query) => $this->actingAs($this->owner)->get("/files/{$file->public_id}/raw{$query}");

    expect(servedBytes($get('?version=1')))->toBe('<p>first</p>')
        ->and(servedBytes($get('?version=2')))->toBe('<p>second</p>')
        ->and(servedBytes($get('')))->toBe('<p>second</p>');

    foreach (['7', '3', '0', 'abc', '-1', '1.0'] as $version) {
        $get("?version={$version}")->assertNotFound();
    }
});

it('serves only the current version of a file saved before Yak kept versions, without writing a copy', function () {
    $file = rawStoredSharedFile($this->task, 'board.html', [null]);
    Storage::disk('artifacts')->put($file->disk_path, '<h3>Meridian</h3>');
    $get = fn (string $query) => $this->actingAs($this->owner)->get("/files/{$file->public_id}/raw{$query}");

    expect(servedBytes($get('')))->toBe('<h3>Meridian</h3>')
        ->and(servedBytes($get('?version=1&notes=1')))->toContain('<h3>Meridian</h3>')
        ->and(Storage::disk('artifacts')->get($file->disk_path))->toBe('<h3>Meridian</h3>')
        ->and(Storage::disk('artifacts')->exists($file->versionPath(1)))->toBeFalse();

    $changed = rawStoredSharedFile($this->task, 'later.html', [null, '<p>second</p>']);

    $this->actingAs($this->owner)->get("/files/{$changed->public_id}/raw?version=1")->assertNotFound();
    $this->actingAs($this->owner)->get("/files/{$changed->public_id}/raw?version=2")->assertOk();
});

it('adds no notes script to a file that is not a page', function (string $name, string $type) {
    $file = rawStoredSharedFile($this->task, $name, ["a,b\n1,2\n"]);

    $response = $this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?notes=1&version=1");

    expect(servedBytes($response))->toBe("a,b\n1,2\n")
        ->and($response->headers->get('Content-Type'))->toContain($type);
})->with([['chart.png', 'image/png'], ['deals.csv', 'text/csv']]);

it('lets download win over notes and version', function () {
    $file = rawStoredSharedFile($this->task, 'board.html', ['<p>first</p>', '<p>second</p>']);

    $response = $this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?download=1&notes=1&version=9");

    expect(servedBytes($response))->toBe('<p>second</p>')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment');
});

it('places the notes script in a file without a head', function (string $html, string $before) {
    $file = rawStoredSharedFile($this->task, 'bare.html', [$html]);
    $script = '<script>' . file_get_contents(public_path('yak-notes.js')) . '</script>';

    $body = servedBytes($this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?notes=1"));

    expect($body)->toBe($before . $script . substr($html, strlen($before)));
})->with([
    'after the html tag' => ['<html lang="en"><body><p>Hi</p></body></html>', '<html lang="en">'],
    'at the start when the head comes after the first 64 KiB' => [str_repeat(' ', 65536) . '<head></head>', ''],
    'after a byte order mark, a comment and the doctype' => ["\xEF\xBB\xBF<!-- a <head> in a comment -->\n<!DOCTYPE html><p>Hi</p>", "\xEF\xBB\xBF<!-- a <head> in a comment -->\n<!DOCTYPE html>"],
]);

it('answers a person without thread access like a missing file until the file is shared with the team', function () {
    $file = rawStoredSharedFile($this->task, 'board.html', ['<p>Hi</p>']);
    $missing = $this->actingAs($this->stranger)->get('/files/' . str_repeat('0', 26) . '/raw')->assertNotFound()->getContent();

    foreach (SHARED_RAW_VARIANTS as $query) {
        $hidden = $this->actingAs($this->stranger)->get("/files/{$file->public_id}/raw?{$query}")->assertNotFound();
        expect($hidden->getContent())->toBe($missing);
    }

    $file->update(['shared_with_team' => true]);

    foreach (SHARED_RAW_VARIANTS as $query) {
        $this->actingAs($this->stranger)->get("/files/{$file->public_id}/raw?{$query}")->assertOk();
    }
});

it('serves an earlier version of a file shared with the team only to people who can see the thread', function () {
    $file = rawStoredSharedFile($this->task, 'board.html', ['<p>Meridian Clinics</p>', '<p>Redacted Co</p>']);
    $file->update(['shared_with_team' => true]);
    $get = fn (User $person, string $query) => $this->actingAs($person)->get("/files/{$file->public_id}/raw{$query}");
    $missing = $this->actingAs($this->stranger)->get('/files/' . str_repeat('0', 26) . '/raw')->getContent();

    expect(servedBytes($get($this->stranger, '')))->toBe('<p>Redacted Co</p>')
        ->and(servedBytes($get($this->stranger, '?version=2')))->toBe('<p>Redacted Co</p>')
        ->and($get($this->stranger, '?version=1')->assertNotFound()->getContent())->toBe($missing);
    $get($this->stranger, '?version=1&notes=1')->assertNotFound();
    expect(servedBytes($get($this->owner, '?version=1')))->toBe('<p>Meridian Clinics</p>');
});
