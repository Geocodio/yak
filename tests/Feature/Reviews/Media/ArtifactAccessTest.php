<?php

use App\Models\Artifact;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

beforeEach(function (): void {
    Storage::fake('artifacts');
    // Refusals render the debug page otherwise, which costs far more than the request.
    config()->set('app.debug', false);
    $this->task = YakTask::factory()->create();
});

function reviewsG4Artifact(string $filename, string $contents = '0123456789abcdef', ?YakTask $task = null): Artifact
{
    $artifact = Artifact::factory()->create([
        'yak_task_id' => ($task ?? test()->task)->id,
        'filename' => $filename,
        'disk_path' => $filename,
    ]);
    Storage::disk('artifacts')->put($filename, $contents);

    return $artifact;
}

function reviewsG4ShowUrl(string $filename, string $route = 'artifacts.show', ?YakTask $task = null): string
{
    return route($route, ['task' => ($task ?? test()->task)->public_id, 'filename' => $filename]);
}

it('opens a file without a session only through its own unexpired signature', function (): void {
    $url = reviewsG4Artifact('walk.mp4')->signedUrl();
    reviewsG4Artifact('other.mp4');

    $this->get($url)->assertOk();
    $this->get(reviewsG4ShowUrl('walk.mp4'))->assertForbidden();
    $this->get(str_replace('walk.mp4', 'other.mp4', $url))->assertForbidden();

    $expired = URL::temporarySignedRoute('artifacts.show', now()->subDay(), ['task' => $this->task->public_id, 'filename' => 'walk.mp4']);
    $response = $this->withHeader('Range', 'bytes=0-1')->get($expired)->assertForbidden();
    expect($response->headers->has('Content-Range'))->toBeFalse();
    $this->flushHeaders();

    // The link lasts seven days, rounded up to the hour.
    $this->travel(7)->days();
    $this->get($url)->assertOk();
    $this->travel(2)->hours();
    $this->get($url)->assertForbidden();
});

it('does not tell a guest whether a file exists', function (): void {
    reviewsG4Artifact('walk.mp4');

    $this->get(reviewsG4ShowUrl('walk.mp4'))->assertForbidden();
    $this->get(reviewsG4ShowUrl('absent.mp4'))->assertForbidden();
});

it('shows the viewer to a signed-in person only, and frames the file', function (): void {
    $artifact = reviewsG4Artifact('report.html');

    $this->get(reviewsG4ShowUrl('report.html', 'artifacts.viewer'))->assertRedirect(route('login'));
    $this->get($artifact->signedUrl())->assertOk();
    $this->get(str_replace('/report.html', '/viewer/report.html', $artifact->signedUrl()))->assertRedirect(route('login'));

    $this->actingAs(User::factory()->create());

    $this->get(reviewsG4ShowUrl('report.html', 'artifacts.viewer'))
        ->assertOk()
        ->assertSee('data-testid="artifact-iframe"', false)
        ->assertSee(reviewsG4ShowUrl('report.html'), false);
    $this->get(reviewsG4ShowUrl('report.html'))->assertOk();
});

it('finds a file only under its own task and only while it is on the disk', function (string $route): void {
    $this->actingAs(User::factory()->create());
    reviewsG4Artifact('shot.png');
    $other = YakTask::factory()->create();

    $this->get(reviewsG4ShowUrl('shot.png', $route, $other))->assertNotFound();
    $this->get(reviewsG4ShowUrl('absent.png', $route))->assertNotFound();

    Storage::disk('artifacts')->delete('shot.png');
    $this->get(reviewsG4ShowUrl('shot.png'))->assertNotFound();
})->with(['artifacts.show', 'artifacts.viewer']);

it('answers a byte range of a signed video', function (string $range, int $status, ?string $contentRange, ?string $body): void {
    $url = reviewsG4Artifact('walk.mp4')->signedUrl();

    $response = $this->withHeaders(['Range' => $range])->get($url)->assertStatus($status);

    expect($response->headers->get('Content-Range'))->toBe($contentRange);

    ob_start();
    $response->baseResponse->sendContent();
    $sent = ob_get_clean();

    $body === null ? expect($sent)->not->toBe('0123456789abcdef') : expect($sent)->toBe($body);
})->with([
    'first two bytes' => ['bytes=0-1', 206, 'bytes 0-1/16', '01'],
    'the last byte' => ['bytes=15-', 206, 'bytes 15-15/16', 'f'],
    'starting at the size' => ['bytes=16-', 416, 'bytes */16', null],
    'starting past the end' => ['bytes=100-200', 416, 'bytes */16', null],
    'one byte past the end' => ['bytes=20-20', 416, 'bytes */16', null],
    'reversed' => ['bytes=20-5', 200, null, '0123456789abcdef'],
    'no range' => ['', 200, null, '0123456789abcdef'],
]);

it('leaves a range it would not honour alone', function (): void {
    $url = reviewsG4Artifact('walk.mp4')->signedUrl();

    $this->withHeaders(['Range' => 'bytes=100-', 'If-Range' => '"stale-etag"'])->get($url)->assertOk();
    $this->flushHeaders()->call('HEAD', $url, server: ['HTTP_RANGE' => 'bytes=100-'])->assertOk();
});

it('serves media inline as itself and html inside a script-only sandbox', function (string $filename, string $type, ?string $policy): void {
    $this->actingAs(User::factory()->create());
    reviewsG4Artifact($filename);

    $response = $this->get(reviewsG4ShowUrl($filename))->assertOk();

    expect($response->headers->get('Content-Type'))->toBe($type)
        ->and($response->headers->get('Content-Disposition'))->toStartWith('inline')
        ->and($response->headers->get('Content-Security-Policy'))->toBe($policy)
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Cache-Control'))->toStartWith('no-cache')
        ->and($response->headers->get('Accept-Ranges'))->toBe('bytes');
})->with([
    ['shot.png', 'image/png', null],
    ['SHOT.JPG', 'image/jpeg', null],
    ['walk.mp4', 'video/mp4', null],
    ['walk.webm', 'video/webm', null],
    ['report.html', 'text/html; charset=utf-8', 'sandbox allow-scripts'],
]);

it('never serves a runnable or unknown type inline', function (string $filename, string $type = 'application/octet-stream'): void {
    $this->actingAs(User::factory()->create());
    reviewsG4Artifact($filename, '<svg xmlns="http://www.w3.org/2000/svg"/>');

    $response = $this->get(reviewsG4ShowUrl($filename))->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith($type)
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment')
        ->and($response->headers->get('Content-Security-Policy'))->toBe('sandbox')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
})->with([
    ['image.svg'], ['page.xhtml'], ['data.xml'], ['app.js'], ['thing.unknown'], ['table.csv', 'text/csv'],
]);
