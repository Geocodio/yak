<?php

use App\Models\Artifact;
use App\Models\YakTask;

function artifactWithRole(string $role, array $attributes = []): Artifact
{
    return Artifact::create([
        'yak_task_id' => YakTask::factory()->create()->id,
        'type' => 'screenshot',
        'role' => $role,
        'filename' => 'x.png',
        'disk_path' => '1/x.png',
        'size_bytes' => 1,
        ...$attributes,
    ]);
}

it('gives a public token to preview, thumbnail and pull request image artifacts', function (string $role) {
    $artifact = artifactWithRole($role, ['type' => 'video_thumbnail']);

    expect($artifact->public_token)->toBeString()->toHaveLength(26)
        ->and($artifact->publicUrl())->toBe(route('artifacts.public', ['token' => $artifact->public_token]));
})->with(['preview', 'thumbnail', 'pr-image']);

it('gives no public token to another role', function (string $role) {
    $artifact = artifactWithRole($role);

    expect($artifact->public_token)->toBeNull()
        ->and($artifact->publicUrl())->toBeNull();
})->with(['screenshot', 'cut']);

it('stores a caption', function () {
    $artifact = artifactWithRole('screenshot', ['caption' => 'New ZIP-level section with the no-ZCTA warning']);

    expect($artifact->fresh()->caption)->toBe('New ZIP-level section with the no-ZCTA warning');
});
