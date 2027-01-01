<?php

use App\Support\LandRidges;

it('draws the same land as the app', function () {
    // Worked out with ridgeTop() and frontTop() of resources/js/land/landShape.ts, with no step raised.
    $paths = LandRidges::paths();

    expect($paths)->toHaveCount(5)
        ->and($paths[0])->toStartWith('M-800 0.4L')->toContain('L0 -11.6L')->toEndWith('Z')
        ->and($paths[3])->toStartWith('M-800 59.3L')->toContain('L0 62.7L')
        ->and($paths[4])->toStartWith('M-800 54.3L')->toContain('L0 0L');
});

it('gives each step the mountain it has in the app', function () {
    expect(LandRidges::peak(0))->toContain('L-330 -142.7L')
        ->and(LandRidges::peak(1))->toContain('L-110 -141.9L')
        ->and(LandRidges::peak(2))->toContain('L130 -85.5L')
        ->and(LandRidges::peak(3))->toContain('L345 -181.3L');
});
