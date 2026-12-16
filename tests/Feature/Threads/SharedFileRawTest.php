<?php

use App\Enums\ThreadSandboxState;
use App\Enums\ThreadVisibility;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\SharedFiles\SharedFileIds;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadArtifacts;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

beforeEach(function () {
    Storage::fake('artifacts');
    Queue::fake();
    $this->withoutVite();
    $this->sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $this->sandboxes);
    $this->owner = User::factory()->create();
    $this->stranger = User::factory()->create();
    $this->thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->owner->id]);
    $this->task = YakTask::factory()->create(['thread_id' => $this->thread->id]);
    $this->dealBoard = (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html'));
});

/** Collects a shared file the way a running turn does: the sandbox answers one pull. */
function collectSharedFile(FakeSandboxManager $sandboxes, Thread $thread, string $name, string $content): Artifact
{
    $sandboxes->queueExecResult(Process::result(strlen($content) . "\n/tmp/yak-pull.test"));
    $sandboxes->queueExecResult(Process::result(base64_encode($content)));
    app(ThreadArtifacts::class)->collectShared($thread, [$name]);

    return Artifact::query()->shared()->where('filename', $name)->latest('id')->firstOrFail();
}

function rawBody(TestResponse $response): string
{
    $base = $response->baseResponse;

    return $base instanceof StreamedResponse
        ? $response->streamedContent()
        : (string) file_get_contents($base->getFile()->getPathname());
}

it('serves the current version with the script first in head and the sandbox policy', function () {
    $file = collectSharedFile($this->sandboxes, $this->thread, 'board.html', $this->dealBoard);
    $script = (string) file_get_contents(public_path('yak-notes.js'));

    $response = $this->actingAs($this->owner)->get(route('shared-files.raw', ['publicId' => $file->public_id, 'notes' => 1]))->assertOk();
    $body = rawBody($response);

    expect($response->headers->get('Content-Security-Policy'))->toBe('sandbox allow-scripts')
        ->and($body)->toContain('<head>' . '<script>' . $script . '</script>')
        ->and(strpos($body, '<script>'))->toBeLessThan(strpos($body, '<title>'))
        ->and($body)->toContain('data-yak-id');
});

it('keeps the sandbox policy, nosniff and the file name on every variant', function (string $query) {
    $file = collectSharedFile($this->sandboxes, $this->thread, 'board.html', $this->dealBoard);

    $response = $this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?{$query}")->assertOk();

    expect($response->headers->get('Content-Security-Policy'))->toBe('sandbox allow-scripts')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Disposition'))->toContain('filename=board.html')
        ->and($response->headers->get('Content-Disposition'))->toStartWith($query !== '' && str_contains($query, 'download') ? 'attachment' : 'inline')
        ->and($response->headers->get('Cache-Control'))->toContain('no-cache')
        ->and($response->headers->get('Content-Type'))->toContain('text/html');
})->with(['plain' => [''], 'notes' => ['notes=1'], 'version' => ['version=1'], 'notes and version' => ['notes=1&version=1'], 'download' => ['download=1'], 'download and notes' => ['download=1&notes=1']]);

it('serves a kept earlier version', function () {
    $file = collectSharedFile($this->sandboxes, $this->thread, 'board.html', $this->dealBoard);
    collectSharedFile($this->sandboxes, $this->thread, 'board.html', str_replace('Harbor Supply', 'Lakeside Supply', $this->dealBoard));

    $first = rawBody($this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?version=1&notes=1")->assertOk());
    $second = rawBody($this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?version=2")->assertOk());
    $current = rawBody($this->actingAs($this->owner)->get("/files/{$file->public_id}/raw")->assertOk());

    expect($first)->toContain('Harbor Supply')->not->toContain('Lakeside Supply')
        ->and($second)->toContain('Lakeside Supply')
        ->and($current)->toBe($second);
});

it('answers 404 for a version that was not kept or does not exist', function (string $version) {
    $file = collectSharedFile($this->sandboxes, $this->thread, 'board.html', $this->dealBoard);

    $this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?version={$version}")->assertNotFound();
})->with(['unknown' => ['7'], 'zero' => ['0'], 'text' => ['abc'], 'negative' => ['-1']]);

it('answers 404 for the version before the first one a file saved earlier kept', function () {
    $file = collectSharedFile($this->sandboxes, $this->thread, 'board.html', $this->dealBoard);
    Storage::disk('artifacts')->delete($file->versionPath(1));
    $file->update(['kept_from_version' => null]);
    collectSharedFile($this->sandboxes, $this->thread, 'board.html', str_replace('Harbor Supply', 'Lakeside Supply', $this->dealBoard));

    $this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?version=1")->assertNotFound();
    $this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?version=2")->assertOk();
});

it('serves an old file\'s current version as written, without ids, and leaves the stored file unchanged', function () {
    $file = collectSharedFile($this->sandboxes, $this->thread, 'board.html', $this->dealBoard);
    Storage::disk('artifacts')->delete($file->versionPath(1));
    $file->update(['kept_from_version' => null]);

    $plain = rawBody($this->actingAs($this->owner)->get("/files/{$file->public_id}/raw")->assertOk());
    $body = rawBody($this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?version=1&notes=1")->assertOk());

    expect($plain)->toBe($this->dealBoard)
        ->and($body)->toContain('<h3>Meridian Clinics</h3>')
        ->and(Storage::disk('artifacts')->get($file->disk_path))->toBe($this->dealBoard)
        ->and(Storage::disk('artifacts')->exists($file->versionPath(1)))->toBeFalse();
});

it('ignores notes for an image and serves it as before', function () {
    $file = collectSharedFile($this->sandboxes, $this->thread, 'chart.png', 'png-bytes');

    $response = $this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?notes=1")->assertOk();

    expect(rawBody($response))->toBe('png-bytes')->and($response->headers->get('Content-Type'))->toBe('image/png');
});

it('ignores notes for a CSV file', function () {
    $file = collectSharedFile($this->sandboxes, $this->thread, 'deals.csv', "a,b\n1,2\n");

    $response = $this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?notes=1&version=1")->assertOk();

    expect(rawBody($response))->toBe("a,b\n1,2\n");
});

it('lets download win over notes and version', function () {
    $file = collectSharedFile($this->sandboxes, $this->thread, 'board.html', $this->dealBoard);

    $response = $this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?download=1&notes=1&version=9")->assertOk();

    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment')
        ->and(rawBody($response))->toBe($this->dealBoard);
});

/** HTML past the size cap gets no ids, so it reaches the browser as written and the script goes where its tags are. */
function overTheCap(string $html): string
{
    return $html . '<!--' . str_repeat(' ', SharedFileIds::MAX_BYTES) . '-->';
}

it('adds the script to a file without a head', function () {
    $file = collectSharedFile($this->sandboxes, $this->thread, 'plain.html', overTheCap('<html lang="en"><body><p>Hi</p></body></html>'));
    $script = (string) file_get_contents(public_path('yak-notes.js'));

    $body = rawBody($this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?notes=1")->assertOk());

    expect($body)->toStartWith('<html lang="en"><script>' . $script . '</script>');
});

it('adds the script to a file that starts with a byte order mark and a comment', function () {
    $content = overTheCap("\xEF\xBB\xBF<!-- a <head> in a comment -->\n<!DOCTYPE html><p>Hi</p>");
    $file = collectSharedFile($this->sandboxes, $this->thread, 'bare.html', $content);
    $script = (string) file_get_contents(public_path('yak-notes.js'));

    $body = rawBody($this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?notes=1")->assertOk());

    expect($body)->toStartWith("\xEF\xBB\xBF<!-- a <head> in a comment -->\n<!DOCTYPE html><script>" . $script . '</script>')
        ->and(substr_count($body, '<script>'))->toBe(1)
        ->and($body)->toContain('<!-- a <head> in a comment -->');
});

it('answers a signed-in person without thread access with the missing-file 404 on every variant', function (string $query) {
    $file = collectSharedFile($this->sandboxes, $this->thread, 'board.html', $this->dealBoard);
    $missing = $this->actingAs($this->stranger)->get('/files/' . str_repeat('0', 26) . '/raw');

    $hidden = $this->actingAs($this->stranger)->get("/files/{$file->public_id}/raw?{$query}");

    expect($hidden->getStatusCode())->toBe(404)->and($hidden->getContent())->toBe($missing->getContent());

    $file->update(['shared_with_team' => true]);
    $this->actingAs($this->stranger)->get("/files/{$file->public_id}/raw?{$query}")->assertOk();
})->with(['plain' => [''], 'notes' => ['notes=1'], 'version' => ['version=1'], 'notes and version' => ['notes=1&version=1'], 'download' => ['download=1'], 'download and notes' => ['download=1&notes=1']]);

it('serves the file\'s scripts, styles and line breaks as the file wrote them', function (string $query) {
    $file = collectSharedFile($this->sandboxes, $this->thread, 'board.html', $this->dealBoard);

    $body = rawBody($this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?{$query}")->assertOk());

    expect($body)->toContain('for (var i = 1; i < 4 && i >= 0; i++) {')
        ->toContain("html += '<li class=\"followup\">Follow-up ' + i + '</li>';")
        ->toContain('.columns > .column { padding: 4px; }')
        ->toMatch('/Call back<br data-yak-id="[^"]+">this week/')
        ->not->toContain('</br>')
        ->not->toContain('</img>');
})->with(['plain' => [''], 'notes' => ['notes=1'], 'notes and version' => ['notes=1&version=1']]);

it('serves an earlier version of a file shared with the team only to people who can see the thread', function () {
    $file = collectSharedFile($this->sandboxes, $this->thread, 'board.html', $this->dealBoard);
    collectSharedFile($this->sandboxes, $this->thread, 'board.html', str_replace('Meridian Clinics', 'Redacted Co', $this->dealBoard));
    $file->refresh()->update(['shared_with_team' => true]);
    $missing = $this->actingAs($this->stranger)->get('/files/' . str_repeat('0', 26) . '/raw');

    $current = rawBody($this->actingAs($this->stranger)->get("/files/{$file->public_id}/raw")->assertOk());
    $currentByNumber = rawBody($this->actingAs($this->stranger)->get("/files/{$file->public_id}/raw?version=2")->assertOk());
    $earlier = $this->actingAs($this->stranger)->get("/files/{$file->public_id}/raw?version=1");
    $earlierWithNotes = $this->actingAs($this->stranger)->get("/files/{$file->public_id}/raw?version=1&notes=1");

    expect($current)->not->toContain('Meridian Clinics')
        ->and($currentByNumber)->not->toContain('Meridian Clinics')
        ->and($earlier->getStatusCode())->toBe(404)
        ->and($earlier->getContent())->toBe($missing->getContent())
        ->and($earlierWithNotes->getStatusCode())->toBe(404);

    expect(rawBody($this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?version=1")->assertOk()))->toContain('Meridian Clinics');
});
