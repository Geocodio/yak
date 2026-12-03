<?php

use App\Models\Artifact;
use App\Models\YakTask;
use Illuminate\Support\Facades\Storage;

function makePublicArtifact(string $role, string $filename = 'walkthrough-preview.gif'): Artifact
{
    $task = YakTask::factory()->create();
    Storage::disk('artifacts')->put("{$task->id}/{$filename}", 'GIF89a-bytes');

    return Artifact::create([
        'yak_task_id' => $task->id,
        'type' => 'screenshot',
        'role' => $role,
        'filename' => $filename,
        'disk_path' => "{$task->id}/{$filename}",
        'size_bytes' => 12,
    ]);
}

it('serves a preview gif by token with a long cache header', function (): void {
    Storage::fake('artifacts');
    $artifact = makePublicArtifact('preview');

    $this->get($artifact->publicUrl())
        ->assertOk()
        ->assertHeader('Content-Type', 'image/gif')
        ->assertHeader('Cache-Control', 'max-age=31536000, public');
});

it('serves a thumbnail by token', function (): void {
    Storage::fake('artifacts');
    $artifact = makePublicArtifact('thumbnail', 'walkthrough-thumbnail.jpg');

    $this->get($artifact->publicUrl())->assertOk()->assertHeader('Content-Type', 'image/jpeg');
});

it('serves description images by token', function (): void {
    Storage::fake('artifacts');
    $artifact = makePublicArtifact('pr-image', 'image.png');

    $this->get($artifact->publicUrl())->assertOk()->assertHeader('Content-Type', 'image/png');
});

it('gives a new screenshot no token', function (): void {
    Storage::fake('artifacts');

    expect(makePublicArtifact('screenshot', 'image.png')->public_token)->toBeNull();
});

it('serves a screenshot that has a token and 404s one without', function (): void {
    Storage::fake('artifacts');
    $artifact = makePublicArtifact('screenshot', 'image.png');
    $artifact->task->update(['pr_url' => 'https://github.com/acme/web/pull/1']);

    $this->get(route('artifacts.public', ['token' => str_repeat('a', 26)]))->assertNotFound();

    $artifact->issuePublicToken();
    $this->get($artifact->publicUrl())->assertOk()->assertHeader('Content-Type', 'image/png');

    $url = $artifact->publicUrl();
    $artifact->revokePublicToken();
    $this->get($url)->assertNotFound();
});

it('still 404s a cut with a forced token', function (): void {
    Storage::fake('artifacts');
    $artifact = makePublicArtifact('cut', 'reviewer-cut.mp4');
    $artifact->update(['public_token' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']);

    $this->get(route('artifacts.public', ['token' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']))->assertNotFound();
});

it('404s a token whose row is not a public role', function (): void {
    Storage::fake('artifacts');
    $artifact = makePublicArtifact('preview');
    $artifact->update(['role' => 'cut']);

    $this->get(route('artifacts.public', ['token' => $artifact->public_token]))->assertNotFound();
});

it('404s an unknown token', function (): void {
    $this->get(route('artifacts.public', ['token' => str_repeat('a', 26)]))->assertNotFound();
});

it('404s when the file is gone', function (): void {
    Storage::fake('artifacts');
    $artifact = makePublicArtifact('preview');
    Storage::disk('artifacts')->delete($artifact->disk_path);

    $this->get($artifact->publicUrl())->assertNotFound();
});
