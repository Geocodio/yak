<?php

use App\Services\WalkthroughPrSection;

it('formats timestamps as m:ss', function (): void {
    expect(WalkthroughPrSection::timestamp(4.0))->toBe('0:04')
        ->and(WalkthroughPrSection::timestamp(31.4))->toBe('0:31')
        ->and(WalkthroughPrSection::timestamp(84.0))->toBe('1:24')
        ->and(WalkthroughPrSection::timestamp(600.0))->toBe('10:00');
});

it('renders the pending line inside markers with no heading', function (): void {
    expect(WalkthroughPrSection::pending())
        ->toBe(WalkthroughPrSection::MARKER_START . "\n_The walkthrough is rendering and will appear here._\n" . WalkthroughPrSection::MARKER_END);
});

it('renders the thumbnail linked to the player', function (): void {
    expect(WalkthroughPrSection::ready('https://yak.test/jpg', 'https://yak.test/threads/abc?walkthrough=0', 88.0))
        ->toBe(WalkthroughPrSection::MARKER_START . "\n[![Walkthrough, 1:28](https://yak.test/jpg)](https://yak.test/threads/abc?walkthrough=0)\n" . WalkthroughPrSection::MARKER_END);
});

it('falls back to a plain link without a thumbnail', function (): void {
    expect(WalkthroughPrSection::ready(null, 'https://yak.test/threads/abc?walkthrough=0', 88.0))
        ->toContain('[Watch the walkthrough (1:28)](https://yak.test/threads/abc?walkthrough=0)')
        ->not->toContain('![');
});

it('renders the unavailable block empty so the markers stay', function (): void {
    expect(WalkthroughPrSection::unavailable())->toBe(WalkthroughPrSection::MARKER_START . "\n\n" . WalkthroughPrSection::MARKER_END);
});

it('replaces the marked block wholesale', function (): void {
    $body = "Intro\n\n" . WalkthroughPrSection::pending() . "\n\n### Files changed\n\n- a.php";

    $updated = WalkthroughPrSection::replaceIn($body, WalkthroughPrSection::unavailable());

    expect($updated)
        ->toContain('### Files changed')
        ->not->toContain('is rendering')
        ->and(substr_count($updated, WalkthroughPrSection::MARKER_START))->toBe(1);
});

it('keeps literal $-digit sequences in the replacement verbatim', function (): void {
    $body = "Intro\n\n" . WalkthroughPrSection::pending() . "\n\n### Files changed\n\n- a.php";

    $section = WalkthroughPrSection::ready(null, 'https://yak.test/threads/5?amount=$2', 84.0);

    expect(WalkthroughPrSection::replaceIn($body, $section))->toContain('https://yak.test/threads/5?amount=$2');
});

it('replaces a legacy unmarked section', function (): void {
    $body = "Intro\n\n### Video walkthrough\n\n- [walkthrough.mp4](https://old)\n\n### Files changed\n\n- a.php";

    $updated = WalkthroughPrSection::replaceIn($body, WalkthroughPrSection::pending());

    expect($updated)
        ->toContain('### Files changed')
        ->not->toContain('https://old')
        ->and(substr_count($updated, '### Video walkthrough'))->toBe(0);
});

it('prepends when there is no section at all', function (): void {
    $updated = WalkthroughPrSection::replaceIn('Just a body', WalkthroughPrSection::pending());

    expect($updated)->toStartWith(WalkthroughPrSection::MARKER_START)->toContain('Just a body');
});

it('fills an empty walkthrough block of a new-shape body in place', function (): void {
    $body = "<!-- yak:header -->\nStarted.\n<!-- /yak:header -->\n\n<!-- yak:description -->\nSummary.\n<!-- /yak:description -->\n\n<!-- yak:walkthrough -->\n\n<!-- /yak:walkthrough -->\n\n<!-- yak:risk -->\n\n<!-- /yak:risk -->";
    $section = WalkthroughPrSection::ready('https://yak.test/poster.png', 'https://yak.test/walkthroughs/1', 84.0);

    expect(WalkthroughPrSection::replaceIn($body, $section))
        ->toBe(str_replace("<!-- yak:walkthrough -->\n\n<!-- /yak:walkthrough -->", $section, $body));
});

it('places the walkthrough after the description in a new-shape body without its markers', function (): void {
    $body = "<!-- yak:header -->\nStarted.\n<!-- /yak:header -->\n\n<!-- yak:description -->\nSummary.\n<!-- /yak:description -->\n\n<!-- yak:risk -->\n\n<!-- /yak:risk -->";
    $section = WalkthroughPrSection::pending();

    expect(WalkthroughPrSection::replaceIn($body, $section))
        ->toStartWith('<!-- yak:header -->')
        ->toBe("<!-- yak:header -->\nStarted.\n<!-- /yak:header -->\n\n<!-- yak:description -->\nSummary.\n<!-- /yak:description -->\n\n{$section}\n\n<!-- yak:risk -->\n\n<!-- /yak:risk -->");
});

it('leaves out the length when it is unknown', function (): void {
    expect(WalkthroughPrSection::ready('https://yak.test/jpg', 'https://yak.test/player', 0.0))->toContain('[![Walkthrough](https://yak.test/jpg)](https://yak.test/player)')
        ->and(WalkthroughPrSection::ready(null, 'https://yak.test/player', 0.0))->toContain('[Watch the walkthrough](https://yak.test/player)');
});
