<?php

use App\Support\TerrainRings;

it('gives the rings the same paths as the app', function () {
    // The first points of the innermost ring of resources/js/lib/contour.ts ringPath(52, 1.25, 0.8, 70).
    expect(TerrainRings::ringPath(52, 1.25, 0.8))->toStartWith('M142.3 70.0L143.1 72.1L143.7 74.2');
});
