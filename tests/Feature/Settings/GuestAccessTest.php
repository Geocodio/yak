<?php

it('sends a guest to sign in from every settings, channel and system address', function (): void {
    $requests = [
        ['get', route('profile.edit')], ['patch', route('profile.update')], ['patch', route('profile.direct-messages.update')], ['delete', route('account.destroy')],
        ['get', route('settings.github.connect')], ['delete', route('settings.github.disconnect')],
        ['get', route('settings.linear')], ['patch', route('settings.linear.update')], ['delete', route('settings.linear.disconnect')], ['get', '/auth/linear'],
        ['get', route('settings.agents-md')], ['put', route('settings.agents-md.update', 'personal')], ['put', route('settings.writing-style.update')],
        ['get', route('settings.look')], ['patch', route('settings.look.update')], ['delete', route('settings.look.reset')], ['patch', route('settings.lists.update', 'deployments')],
        ['get', route('settings.video')], ['put', route('settings.video.update')], ['post', route('settings.video.reset')], ['delete', route('settings.video.logo.destroy')], ['post', route('settings.video.sample')],
        ['get', route('settings.limits')], ['put', route('settings.limits.update')], ['post', route('settings.limits.reset')],
        ['get', route('settings.pr-review')], ['put', route('settings.pr-review.update')], ['post', route('settings.pr-review.reset')],
        ['get', route('settings.ssh-keys')], ['post', route('settings.ssh-keys.store')], ['post', route('settings.ssh-keys.refresh')], ['delete', route('settings.ssh-keys.destroy', 1)],
        ['get', route('mcp')], ['delete', route('mcp.destroy', 'linear')], ['get', route('channels')], ['get', route('servers.index')], ['get', '/system/p/queues'],
    ];

    foreach ($requests as [$method, $url]) {
        expect($this->{$method}($url)->headers->get('Location'))->toBe(route('login'), "{$method} {$url}");
    }
});
