<?php

use App\Models\Artifact;

it('maps a legacy type and file name onto a role', function (string $type, string $filename, ?string $role) {
    expect(Artifact::roleFor($type, $filename))->toBe($role);
})->with([
    ['video_cut', 'reviewer-cut.mp4', 'cut'],
    ['video_cut', 'director-cut.mp4', null],
    ['video_thumbnail', 'reviewer-cut-thumbnail.jpg', 'thumbnail'],
    ['video_thumbnail', 'director-cut-thumbnail.jpg', null],
    ['video', 'walkthrough.webm', 'raw'],
    ['video', 'director-cut.webm', null],
    ['screenshot', 'description.png', 'screenshot'],
    ['screenshot', 'director-cutover.png', 'screenshot'],
    ['file', 'storyboard.json', 'manifest'],
    ['file', 'manifest.json', 'manifest'],
    ['file', 'script.json', 'script'],
    ['file', 'chapters.json', 'chapters'],
    ['file', 'notes.txt', null],
    ['research', 'research.html', null],
]);
