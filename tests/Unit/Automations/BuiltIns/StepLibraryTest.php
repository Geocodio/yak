<?php

use App\Services\Automations\Steps\AutomationSteps;
use App\Services\Automations\Steps\StepPayload;
use App\Services\Automations\Steps\WorkItem;

it('lists every step of the library by name and knows no other', function (): void {
    expect(AutomationSteps::names())->toBe(['ci_timing', 'flaky_tests', 'sentry_issues', 'review_feedback', 'ci_failures', 'preview_failed', 'connection_check', 'script'])
        ->and(AutomationSteps::exists('script'))->toBeTrue()
        ->and(AutomationSteps::exists('nope'))->toBeFalse();
});

it('fences the items as JSON for the agent, with a longer fence than any inside', function (): void {
    $text = StepPayload::text([new WorkItem('k1', 'A "quoted" title', 'https://example.test/a/1', ['n' => 1])]);

    expect($text)->toStartWith("```\n[")->toEndWith("]\n```")
        ->toContain('"key": "k1"')->toContain('"title": "A \"quoted\" title"')->toContain('"url": "https://example.test/a/1"')->toContain('"n": 1');

    expect(StepPayload::text([new WorkItem('k2', 'Has ``` inside', null)]))->toStartWith('````')->toEndWith('````');
});
