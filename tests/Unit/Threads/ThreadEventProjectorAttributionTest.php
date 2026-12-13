<?php

use App\Services\Threads\ThreadEventProjector;

$lines = "Fixed the export.\n\nVisual capture: done (real flow)\n\n🤖 Generated with [Claude Code](https://claude.com/claude-code)\n\nCo-Authored-By: Claude <noreply@example.com>\nClaude-Session: https://claude.ai/code/session_01AbC\nhttps://claude.ai/code/session_01AbC";

it('strips internal lines from an assistant reply on read, also from old stored text', function () use ($lines) {
    $stored = ['role' => 'assistant', 'blocks' => [['type' => 'text', 'text' => $lines, 'html' => '<p>' . $lines . '</p>']]];

    $read = app(ThreadEventProjector::class)->withHtml($stored);

    expect($read['blocks'][0]['text'])->toBe('Fixed the export.')
        ->and($read['blocks'][0]['html'])->not->toContain('Visual capture')->not->toContain('Generated with')->not->toContain('Co-Authored-By')->not->toContain('session_');
});

it('strips internal lines from a streamed reply and from a result', function () use ($lines) {
    $projector = app(ThreadEventProjector::class);
    $projected = $projector->project(['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => $lines]]]]);
    $result = $projector->withHtml(['role' => 'result', 'text' => $lines]);

    expect(json_encode($projected))->not->toContain('Generated with')->not->toContain('Visual capture')
        ->and($result['text'])->toBe('Fixed the export.');
});

it('keeps a sentence that only mentions the words', function () {
    $text = 'I turned the Visual capture: step off, and Generated with tools is not a line.';
    $read = app(ThreadEventProjector::class)->withHtml(['role' => 'result', 'text' => $text]);

    expect($read['text'])->toBe($text);
});
