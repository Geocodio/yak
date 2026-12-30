<?php

use App\Models\Artifact;
use App\Models\YakTask;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('artifacts');
});

function makeServedArtifact(string $role, string $filename, array $task = []): Artifact
{
    $task = YakTask::factory()->create($task);
    Storage::disk('artifacts')->put("{$task->id}/{$filename}", 'file-bytes');

    return Artifact::create([
        'yak_task_id' => $task->id,
        'type' => 'screenshot',
        'role' => $role,
        'filename' => $filename,
        'disk_path' => "{$task->id}/{$filename}",
        'size_bytes' => 10,
    ]);
}

it('serves a public image by its token, cached for a year', function (string $role, string $filename, string $type): void {
    $response = $this->get(makeServedArtifact($role, $filename)->publicUrl())
        ->assertOk()
        ->assertHeader('Content-Type', $type)
        ->assertHeader('Cache-Control', 'max-age=31536000, public')
        ->assertHeader('Content-Disposition', "inline; filename={$filename}");

    expect($response->baseResponse->getFile()->getContent())->toBe('file-bytes');
})->with([
    ['preview', 'walkthrough-preview.gif', 'image/gif'],
    ['thumbnail', 'walkthrough-thumbnail.jpg', 'image/jpeg'],
    ['pr-image', 'image.png', 'image/png'],
]);

it('serves a screenshot only while it has a token and its pull request is open', function (): void {
    $artifact = makeServedArtifact('screenshot', 'image.png', ['pr_url' => 'https://github.com/acme/web/pull/1']);
    expect($artifact->public_token)->toBeNull();

    $artifact->issuePublicToken();
    $url = $artifact->publicUrl();

    $this->get($url)->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Cache-Control', 'no-store, private');

    foreach (['pr_merged_at', 'pr_closed_at'] as $ended) {
        $artifact->task->update(['pr_merged_at' => null, 'pr_closed_at' => null]);
        $artifact->task->update([$ended => now()]);
        $this->get($url)->assertNotFound();
    }

    $artifact->task->update(['pr_closed_at' => null]);
    $this->get($url)->assertOk();

    $artifact->revokePublicToken();
    $this->get($url)->assertNotFound();
});

it('answers 404 for a role that is not served, an unknown token and a missing file', function (): void {
    $cut = makeServedArtifact('cut', 'reviewer-cut.mp4');
    $cut->update(['public_token' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']);
    $this->get($cut->publicUrl())->assertNotFound();

    $this->get(route('artifacts.public', ['token' => str_repeat('a', 26)]))->assertNotFound();

    $preview = makeServedArtifact('preview', 'walkthrough-preview.gif');
    Storage::disk('artifacts')->delete($preview->disk_path);
    $this->get($preview->publicUrl())->assertNotFound();
});

it('never renders a runnable file inline', function (): void {
    $this->get(makeServedArtifact('pr-image', 'drawing.svg')->publicUrl())
        ->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename=drawing.svg')
        ->assertHeader('Content-Security-Policy', 'sandbox')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});
