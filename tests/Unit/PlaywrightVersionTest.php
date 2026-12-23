<?php

/**
 * The page and browser tests of this repository run in a sandbox made from Yak's image, with the browsers that the
 * image installed. Another version looks for browsers that are not there.
 */
it('locks the Playwright version that the sandbox image installs', function (): void {
    $root = dirname(__DIR__, 2);
    $pinned = json_decode((string) file_get_contents("{$root}/package.json"), true)['dependencies']['playwright'];
    $locked = json_decode((string) file_get_contents("{$root}/package-lock.json"), true)['packages']['node_modules/playwright']['version'];
    preg_match('/playwright@([\d.]+)/', (string) file_get_contents("{$root}/ansible/roles/incus/tasks/main.yml"), $image);

    expect($pinned)->toBe($image[1])
        ->and($locked)->toBe($image[1]);
});
