<?php

use App\Support\Docs;

it('resolves an anchor to a URL on the docs site and falls back to its front page', function () {
    $paths = [
        'home' => '',
        'does.not.exist' => '',
        'channels.slack' => 'channels/#slack-optional',
        'architecture.core-loop' => 'architecture/#the-life-of-a-turn',
        'repositories.pr-review' => 'repositories/#pr-review-toggle',
        'repositories.config' => 'repo-config/',
        'teleport' => 'teleport/',
        'teleport.install' => 'teleport/#install',
        'teleport.sign-in' => 'teleport/#sign-in',
        'teleport.first-teleport' => 'teleport/#first-teleport',
    ];
    config()->set('docs.base_url', 'https://docs.example.com/docs/');

    foreach ($paths as $anchor => $path) {
        expect(Docs::url($anchor))->toBe("https://docs.example.com/docs/{$path}", $anchor);
    }
    expect(Docs::url())->toBe('https://docs.example.com/docs/');
});
