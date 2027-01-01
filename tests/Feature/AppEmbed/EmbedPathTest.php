<?php

use App\Support\AppEmbedRoutes;

it('accepts only a path whose embed page route exists', function () {
    $paths = [
        '/app/embed/threads/d0e515ef' => true,
        '/app/embed/deployments' => true,
        '/app/embed/deployments/abcd1234' => true,
        '/app/embed/pr-reviews' => true,
        '/app/embed/pr-reviews/example/web.app/17' => true,
        '/app/embed/pr-reviews/my-repo/17' => true,
        '/app/embed/deployments/42' => false,
        '/app/embed/deployments/abcd123' => false,
        '/app/embed/deployments/' => false,
        '/app/embed/deployments?status=all' => false,
        '/app/embed/pr-reviews#x' => false,
        '/app/embed/pr-reviews/a/b/c/17' => false,
        '/app/embed/pr-reviews/my-repo//17' => false,
        '/app/embed/pr-reviews/a/../17' => false,
        '/app/embed/pr-reviews/my-repo/17/' => false,
        '/app/embed/pr-reviews/a%2Fb/17' => false,
        '/app/embed/pr-reviews/example/web.app' => false,
        '/app/embed/pr-reviews/example/web.app/17/log' => false,
        '/app/embed/pr-reviews/for/example/web.app/17' => false,
        '/app/embed/pr-reviews/../../123' => false,
        '/app/embed/pr-reviews/./x/1' => false,
        '/app/embed/threads/..' => false,
        '/app/embed/threads/d0e515ef/..' => false,
        "/app/embed/threads/d0e515ef\n" => false,
        '/threads/d0e515ef' => false,
        '//evil.test/app/embed/threads/d0e515ef' => false,
    ];

    foreach ($paths as $path => $isEmbedPath) {
        expect(AppEmbedRoutes::isEmbedPath($path))->toBe($isEmbedPath, json_encode($path));
    }
});
