<?php

use App\DataTransferObjects\PreviewWakeOutcome;
use App\Support\TerrainRings;

function wakingPage(PreviewWakeOutcome $outcome): string
{
    return view('threads.preview.waking', ['outcome' => $outcome])->render();
}

it('draws one ring per step, marks the last step as current and polls the status of its own host', function () {
    $html = wakingPage(PreviewWakeOutcome::waking(['Waking the sandbox', 'Starting the dev server']));

    expect($html)->toContain('data-testid="preview-terrain"')
        ->toContain('.terrain-breathe')
        ->toContain('@keyframes terrain-rise')
        ->toContain('prefers-reduced-motion')
        ->toContain('d="' . TerrainRings::ringPath(52, 1.25, 0.8) . '"')
        ->toMatch('/<li\s+class="is-current">\s*Starting the dev server<\/li>/')
        ->toContain('/_yak/preview-status')
        ->toContain('250')
        ->toContain('location.reload()')
        ->and(substr_count($html, 'class="terrain-step"'))->toBe(2)
        ->and(substr_count($html, '<path d="M'))->toBe(26);
});

it('removes secrets from the error of a failed preview', function () {
    $html = wakingPage(PreviewWakeOutcome::failing('boot failed with sk-ant-abcdefgh12345678 and Bearer abcdefghijklmnopqrstuvwxyz0123'));

    expect($html)->toContain('data-testid="preview-error"')
        ->toContain('[redacted]')
        ->not->toContain('sk-ant-abcdefgh')
        ->not->toContain('abcdefghijklmnopqrstuvwxyz0123');
});
