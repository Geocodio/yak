<?php

it('ships a web app manifest and the icons it names', function () {
    $public = dirname(__DIR__, 3) . '/public/';
    $manifest = json_decode((string) file_get_contents($public . 'site.webmanifest'), true, 512, JSON_THROW_ON_ERROR);

    expect($manifest)->toHaveKeys(['name', 'short_name', 'start_url', 'display', 'background_color', 'theme_color', 'icons'])
        ->and($manifest['display'])->toBe('standalone')
        ->and(array_column($manifest['icons'], 'purpose'))->toContain('maskable');

    $files = [...array_column($manifest['icons'], 'src'), 'favicon.svg', 'favicon.ico', 'apple-touch-icon.png'];
    foreach ($files as $file) {
        expect(file_exists($public . ltrim($file, '/')))->toBeTrue("{$file} is missing from public/");
    }
});
