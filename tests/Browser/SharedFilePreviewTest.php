<?php

use App\Models\ThreadNote;

require_once __DIR__ . '/../Support/SharedPreviewHelpers.php';

it('pins a note on an element of a shared file, sends it and shows its pin', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();

    $page = sharedPreviewPage($thread, $priya)
        ->click('[data-testid="thread-dock-toggle-preview"]')
        ->click('[data-testid="preview-target-picker"]')
        ->click("[data-testid=\"preview-target-file:{$file->public_id}\"]")
        ->assertPresent('[data-testid="shared-file-view"]')
        ->click('[data-testid="note-mode-toggle"]');
    $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->click(SHARED_PREVIEW_CARD));
    $page->assertPresent('[data-testid="note-editor"]')
        ->type('[data-testid="note-editor-body"]', 'Make this card wider.')
        ->click('[data-testid="note-editor-save"]')
        ->assertPresent('[data-testid="note-pin"][data-note-number="1"]')
        ->click('[data-testid="notes-tray-send"]')
        ->assertPresent('[data-testid="note-pin"][data-note-state="sent"]')
        ->assertNoJavaScriptErrors();

    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();
    expect($note->body)->toBe('Make this card wider.')
        ->and($note->anchor['text'])->toBe('Meridian Clinics')
        ->and($note->state->value)->toBe('sent');
});
