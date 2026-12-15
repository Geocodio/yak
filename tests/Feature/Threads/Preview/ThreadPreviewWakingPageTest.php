<?php

use App\DataTransferObjects\PreviewWakeOutcome;
use App\Support\TerrainRings;

function wakingHtml(PreviewWakeOutcome $outcome): string
{
    return view('threads.preview.waking', ['outcome' => $outcome])->render();
}

it('has a body with no thread title, repo or branch', function () {
    $html = wakingHtml(PreviewWakeOutcome::waking(['Waking the sandbox']));

    expect($html)->toContain('Waking the sandbox')
        ->not->toContain('data-thread-title');
    expect(preg_match('/\bt-[a-z0-9]{10}\./', $html))->toBe(0);
});

it('polls the host-local status path', function () {
    $html = wakingHtml(PreviewWakeOutcome::waking());

    expect($html)->toContain('/_yak/preview-status')
        ->toContain('250')
        ->toContain('location.reload()');
});

it('shows a free sandbox message while waiting for a slot', function () {
    expect(wakingHtml(PreviewWakeOutcome::waitingForSlot()))->toContain('Waiting for a free sandbox');
});

it('redacts secrets from the failed variant', function () {
    $html = wakingHtml(PreviewWakeOutcome::failing('boot failed with sk-ant-abcdefgh12345678 and Bearer abcdefghijklmnopqrstuvwxyz0123'));

    expect($html)->toContain('data-testid="preview-error"')
        ->toContain('[redacted]')
        ->not->toContain('sk-ant-abcdefgh')
        ->not->toContain('abcdefghijklmnopqrstuvwxyz0123')
        ->not->toContain('__Host-yak_preview');
});

it('draws the terrain of the app on the server, one risen ring per step and the last step as the current one', function () {
    $html = wakingHtml(PreviewWakeOutcome::waking(['Waking the sandbox', 'Starting the dev server']));

    expect($html)->toContain('data-testid="preview-terrain"')
        ->toContain('.terrain-breathe')
        ->toContain('@keyframes terrain-rise')
        ->toContain('prefers-reduced-motion')
        ->toContain('d="' . TerrainRings::ringPath(52, 1.25, 0.8) . '"')
        ->toMatch('/<li\s+class="is-current">\s*Starting the dev server<\/li>/')
        ->toContain('location.reload()');
    expect(substr_count($html, 'class="terrain-step"'))->toBe(2);
    expect(substr_count($html, '<path d="M'))->toBe(26);
});

it('gives the rings the same paths as the app', function () {
    // The first points of the innermost ring of resources/js/lib/contour.ts ringPath(52, 1.25, 0.8, 70).
    expect(TerrainRings::ringPath(52, 1.25, 0.8))->toStartWith('M142.3 70.0L143.1 72.1L143.7 74.2');
});
