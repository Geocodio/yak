<?php

use Symfony\Component\Finder\Finder;

it('names no font in a server page that is not one of Yak', function () {
    $wrong = [];

    foreach (Finder::create()->files()->in(dirname(__DIR__, 2) . '/resources/views') as $view) {
        if (preg_match('/Instrument|Outfit|Iowan|Charter|Georgia|JetBrains|\bInter,/', $view->getContents(), $found) === 1) {
            $wrong[] = $view->getRelativePathname() . ': ' . $found[0];
        }
    }

    expect($wrong)->toBe([]);
});
