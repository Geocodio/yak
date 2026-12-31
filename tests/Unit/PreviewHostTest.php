<?php

use App\Support\PreviewHost;

it('builds app hostnames from a base', function () {
    expect(PreviewHost::appHostname('t-abc1234567.yak.example.com', 'api'))->toBe('t-abc1234567--api.yak.example.com')
        ->and(PreviewHost::appHostname('t-abc1234567.yak.example.com', null))->toBe('t-abc1234567.yak.example.com');
});

it('fits an app hostname while its first label has at most 63 characters', function () {
    expect(PreviewHost::appHostnameFits(str_repeat('a', 58) . '.yak.example.com', 'api'))->toBeTrue()
        ->and(PreviewHost::appHostnameFits(str_repeat('a', 59) . '.yak.example.com', 'api'))->toBeFalse();
});
