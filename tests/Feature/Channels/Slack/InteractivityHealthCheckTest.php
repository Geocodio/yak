<?php

use App\Channels\Slack\InteractivityHealthCheck;
use App\Channels\Slack\InteractivityTracker;
use App\Services\HealthCheck\HealthSection;
use App\Services\HealthCheck\HealthStatus;

beforeEach(function () {
    InteractivityTracker::reset();
});

it('is a channel section check with slack-interactivity identity', function () {
    $check = new InteractivityHealthCheck;

    expect($check->id())->toBe('slack-interactivity');
    expect($check->name())->toBe('Slack Interactivity');
    expect($check->section())->toBe(HealthSection::Channels);
});

it('passes when no clarification buttons have been sent yet', function () {
    $result = (new InteractivityHealthCheck)->run();

    expect($result->status)->toBe(HealthStatus::Ok);
    expect($result->detail)->toContain('untested');
});

it('passes when only a few clarifications went unclicked', function () {
    foreach (range(1, 9) as $ignored) {
        InteractivityTracker::recordSent();
    }

    $result = (new InteractivityHealthCheck)->run();

    expect($result->status)->toBe(HealthStatus::Ok);
    expect($result->detail)->toContain('thread replies');
});

it('errors when many clarifications were sent but no clicks were received', function () {
    foreach (range(1, 10) as $ignored) {
        InteractivityTracker::recordSent();
    }

    $result = (new InteractivityHealthCheck)->run();

    expect($result->status)->toBe(HealthStatus::Error);
    expect($result->detail)->toContain('10 button-bearing clarification');
    expect($result->detail)->toContain('Interactivity');
    expect($result->detail)->toContain('/webhooks/slack/interactive');
    expect($result->action)->not->toBeNull();
    expect($result->action->url)->toBe('https://api.slack.com/apps');
});

it('returns Ok once an interactive payload has been received', function () {
    InteractivityTracker::recordSent();
    InteractivityTracker::recordSent();
    InteractivityTracker::recordReceived();

    $result = (new InteractivityHealthCheck)->run();

    expect($result->status)->toBe(HealthStatus::Ok);
    expect($result->detail)->toContain('1 of 2');
});
