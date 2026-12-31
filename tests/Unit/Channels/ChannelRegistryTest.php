<?php

use App\Channels\Channel;
use App\Channels\ChannelRegistry;

it('keeps one channel for each name and lists the enabled ones', function (): void {
    $channel = function (string $name, bool $isEnabled): Channel {
        $channel = Mockery::mock(Channel::class);
        $channel->allows(['name' => $name, 'enabled' => $isEnabled]);

        return $channel;
    };
    $registry = new ChannelRegistry;
    $replaced = $channel('slack', false);
    $slack = $channel('slack', true);
    $linear = $channel('linear', false);

    $registry->register($replaced);
    $registry->register($slack);
    $registry->register($linear);

    expect($registry->for('slack'))->toBe($slack)
        ->and($registry->for('unknown'))->toBeNull()
        ->and($registry->all())->toBe(['slack' => $slack, 'linear' => $linear])
        ->and($registry->enabled())->toBe(['slack' => $slack]);
});
