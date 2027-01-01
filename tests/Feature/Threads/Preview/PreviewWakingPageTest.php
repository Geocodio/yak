<?php

use App\DataTransferObjects\PreviewWakeOutcome;
use App\Support\LandRidges;

function wakingPage(PreviewWakeOutcome $outcome): string
{
    return view('threads.preview.waking', ['outcome' => $outcome])->render();
}

it('raises a mountain for each finished step, marks the last step as current and polls the status of its own host', function () {
    $html = wakingPage(PreviewWakeOutcome::waking(['Waking the sandbox', 'Starting the dev server']));

    expect($html)->toContain('data-testid="preview-land"')
        ->toContain('prefers-reduced-motion')
        ->toContain('.land[data-time=evening]')
        ->toMatch('/\.land-steps \{[^}]*text-shadow/')
        ->toContain('d="' . LandRidges::paths()[0] . '"')
        ->toMatch('/<li\s+class="is-current">\s*Starting the dev server<\/li>/')
        ->toContain('/_yak/preview-status')
        ->toContain('250')
        ->toContain('location.reload()')
        ->and(substr_count($html, 'class="land-peak"'))->toBe(3)
        ->and(substr_count($html, 'class="land-peak is-raised"'))->toBe(1);
});

it('keeps its four mountains when a wake has more steps', function () {
    $html = wakingPage(PreviewWakeOutcome::waking(['One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven']));

    expect(substr_count($html, 'class="land-peak is-raised"'))->toBe(4)
        ->and(substr_count($html, 'class="land-peak"'))->toBe(0);
});

it('draws no land behind a preview that failed', function () {
    expect(wakingPage(PreviewWakeOutcome::failing('boot failed')))->not->toContain('preview-land');
});

it('removes secrets from the error of a failed preview', function () {
    $html = wakingPage(PreviewWakeOutcome::failing('boot failed with sk-ant-abcdefgh12345678 and Bearer abcdefghijklmnopqrstuvwxyz0123'));

    expect($html)->toContain('data-testid="preview-error"')
        ->toContain('[redacted]')
        ->not->toContain('sk-ant-abcdefgh')
        ->not->toContain('abcdefghijklmnopqrstuvwxyz0123');
});
