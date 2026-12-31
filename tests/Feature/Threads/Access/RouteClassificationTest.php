<?php

use Tests\Support\VisibilityRoutes;

it('classifies every application route once and no route that is gone', function (): void {
    $routes = array_keys(VisibilityRoutes::applicationRoutes());
    $classified = [
        ...VisibilityRoutes::probeNames(),
        ...VisibilityRoutes::global(),
        ...VisibilityRoutes::lists(),
        ...VisibilityRoutes::hosts(),
        ...VisibilityRoutes::appThreads(),
        ...VisibilityRoutes::groupNames('classified'),
    ];

    $unclassified = array_values(array_diff($routes, $classified));

    expect($unclassified)->toBe([], 'classify these: core routes in tests/Support/VisibilityRoutes.php, feature routes in tests/Support/AppRouteGroups/<feature>.php: ' . implode(', ', $unclassified))
        ->and(array_values(array_diff($classified, $routes)))->toBe([], 'these classified routes no longer exist')
        ->and(array_values(array_diff_assoc($classified, array_unique($classified))))->toBe([], 'these routes are classified twice');
});
