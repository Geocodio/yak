<?php

use App\Support\AppEmbedRoutes;

it('only calls allow-listed routes on load and while answering a card', function () {
    [$thread, $headers] = embedQuestionThread();
    $recorded = recordEmbedRequests();

    $page = visitEmbedThread($thread, $headers)
        ->assertPresent('[data-testid="questions-form"]')
        ->click('[data-testid="question-scope"] >> text=Small')
        ->click('[data-testid="questions-submit"]');
    waitUntilPresent($page, '[data-testid="questions-form"]', false);
    $page->assertNoJavaScriptErrors();

    $handOff = ['login', 'app.web-session.store', 'app.embed.session'];
    $embedRequests = collect($recorded())->reject(fn (array $request) => in_array($request['route'], $handOff, true));

    expect($embedRequests->pluck('route')->all())->toContain('app.embed.threads.show', 'threads.clarification-answers.store');

    $embedRequests->each(function (array $request) {
        expect(in_array($request['route'], AppEmbedRoutes::ALLOWED, true) || $request['route'] === AppEmbedRoutes::BROADCAST_AUTH_URI)
            ->toBeTrue("{$request['route']} is not on the embed allow-list")
            ->and($request['status'])->not->toBe(404, "{$request['route']} answered 404");
    });
});
