<?php

use App\Support\PreviewHost;

it('builds app hostnames from a base', function () {
    expect(PreviewHost::appHostname('t-abc1234567.yak.example.com', 'api'))->toBe('t-abc1234567--api.yak.example.com')
        ->and(PreviewHost::appHostname('t-abc1234567.yak.example.com', null))->toBe('t-abc1234567.yak.example.com');
});
