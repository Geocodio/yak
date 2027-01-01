<?php

use App\Http\Resources\TaskRowData;
use App\Models\TaskAttachment;
use App\Support\AttachmentNumbering;

it('keeps free labels and moves colliding ones, rewriting the text in one pass', function () {
    $claimed = AttachmentNumbering::claim(
        ['Image #1', 'File #2', 'Image #4', 'Image #4', null],
        'A [Image #1], B [File #2], C [Image #4], D [Image #9]',
        3,
    );

    expect($claimed['references'])->toBe(['Image #5', 'File #6', 'Image #4', 'Image #7', null])
        ->and($claimed['text'])->toBe('A [Image #5], B [File #6], C [Image #4], D [Image #9]');
});

it('keeps a label repeated in one message pointing at its first file', function () {
    $claimed = AttachmentNumbering::claim(['Image #1', 'Image #1'], 'See [Image #1]', 2);

    expect($claimed['references'])->toBe(['Image #2', 'Image #3'])
        ->and($claimed['text'])->toBe('See [Image #2]');
});

it('picks the preview from the type, falling back to the extension for text', function (string $name, string $mime, ?string $kind) {
    expect((new TaskAttachment(['original_name' => $name, 'mime_type' => $mime]))->previewKind())->toBe($kind);
})->with([
    ['shot.webp', 'image/webp', 'image'],
    ['demo.mp4', 'video/mp4', 'video'],
    ['note.m4a', 'audio/mp4', 'audio'],
    ['spec.pdf', 'application/pdf', 'pdf'],
    ['data.json', 'application/json', 'text'],
    ['trace.log', 'application/octet-stream', 'text'],
    ['bundle.zip', 'application/zip', null],
    ['design.psd', 'image/vnd.adobe.photoshop', null],
]);

it('shows a description preview as plain text of at most 140 characters', function () {
    expect(TaskRowData::plainPreview("API keys skip instance assignment\n\n## Bottom line\n\n**Goal:** keep `owner` keys & team keys together"))
        ->toBe('API keys skip instance assignment Bottom line Goal: keep owner keys & team keys together')
        ->and(mb_strlen(TaskRowData::plainPreview(str_repeat('word ', 100))))->toBeLessThanOrEqual(143)->toBeGreaterThan(130);
});
