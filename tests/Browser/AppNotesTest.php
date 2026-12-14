<?php

use App\Models\ThreadNote;

require_once __DIR__ . '/../Support/AppNotesFixtures.php';

it('pins a note on the running app', function () {
    [$thread, $priya] = appNotesPreviewWorld();

    test()->actingAs($priya);
    $page = visit(route('threads.show', $thread))->inLightMode()->resize(1300, 900)
        ->click('[data-testid="thread-dock-toggle-preview"]')
        ->assertPresent('[data-testid="output-stage"]')
        ->assertMissing('[data-testid="preview-frame"]')
        ->click('[data-testid="note-mode-toggle"]');
    $page->withinFrame('[data-testid="output-frame"]', fn ($frame) => $frame->click('#marta'));
    $page->assertSeeIn('[data-testid="note-editor"]', 'New note · “Call with Marta Visser”')
        ->type('[data-testid="note-editor-body"]', 'Add the call date here.')
        ->click('[data-testid="note-editor-save"]')
        ->assertPresent('[data-testid="note-pin"][data-note-number="1"]')
        ->assertSeeIn('[data-testid="notes-tray"]', '1 note for Yak')
        ->assertSeeIn('[data-testid="notes-tray"]', 'on the running app')
        ->assertNoJavaScriptErrors();

    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();
    expect($note->surface->value)->toBe('app')
        ->and($note->anchor['path'])->toBe('/')
        ->and($note->anchor['text'])->toBe('Call with Marta Visser')
        ->and($note->anchor['frameWidth'])->toBeGreaterThan(300)
        ->and($note->anchor['rect']['width'])->toBeGreaterThan(0);
});
