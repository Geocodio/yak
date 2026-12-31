<?php

use App\Channels\Linear\PromptContextRenderer;

it('renders each block of the prompt context as markdown', function () {
    $markdown = (new PromptContextRenderer)->render(<<<'XML'
    <issue identifier="ENG-123">
    <title>Fix accessibility on checkout page</title>
    <description>Make it screen-reader friendly</description>
    <team name="Engineering"/>
    <label>bug</label>
    <label>a11y</label>
    <project name="Checkout flow">Faster checkout process</project>
    <parent-issue identifier="ENG-1"><title>Parent title</title></parent-issue>
    </issue>
    <primary-directive-thread comment-id="c1">
    <comment author="John Doe" created-at="2026-01-08 16:33:12">
    Please implement this
    </comment>
    </primary-directive-thread>
    <other-thread comment-id="c2">
    <comment author="Jane" created-at="2026-01-08 10:00:00">Side note</comment>
    </other-thread>
    <guidance>
    <guidance-rule origin="team" team-name="Engineering">Follow coding standards</guidance-rule>
    </guidance>
    XML);

    expect($markdown)
        ->toContain('# ENG-123: Fix accessibility on checkout page')
        ->toContain('## Description' . "\n\n" . 'Make it screen-reader friendly')
        ->toContain('**Team:** Engineering')
        ->toContain('**Project:** Checkout flow')
        ->toContain('**Labels:** bug, a11y')
        ->toContain('**Parent issue:** ENG-1 ' . "\u{2014}" . ' Parent title')
        ->toContain("## Primary directive\n\n**John Doe** _(2026-01-08 16:33:12)_:\n\nPlease implement this")
        ->toContain("## Other thread\n\n**Jane** _(2026-01-08 10:00:00)_:\n\nSide note")
        ->toContain("## Guidance\n\n- _team (Engineering)_: Follow coding standards");
});

it('renders nothing for an empty or broken prompt context', function (string $xml) {
    expect((new PromptContextRenderer)->render($xml))->toBe('');
})->with(['', '<unclosed']);
