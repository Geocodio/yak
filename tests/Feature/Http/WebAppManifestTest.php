<?php

use App\Models\User;

it('links the home screen metadata from the app shell and the login page', function (string $route, bool $isSignedIn) {
    if ($isSignedIn) {
        $this->actingAs(User::factory()->create());
    }

    $response = $this->get(route($route))->assertOk();

    foreach ([
        '<link rel="manifest" href="/site.webmanifest">',
        '<link rel="apple-touch-icon" href="/apple-touch-icon.png">',
        '<meta name="apple-mobile-web-app-capable" content="yes">',
        'viewport-fit=cover',
        ...($isSignedIn ? [
            '<link rel="icon" href="/favicon.svg" type="image/svg+xml">',
            '<meta name="apple-mobile-web-app-title" content="Yak">',
            '<meta name="theme-color" media="(prefers-color-scheme: dark)"',
        ] : []),
    ] as $tag) {
        $response->assertSee($tag, false);
    }
})->with([
    'app shell' => ['threads.log', true],
    'login page' => ['login', false],
]);
