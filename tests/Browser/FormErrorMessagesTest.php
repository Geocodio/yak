<?php

use App\Models\User;

it('does not repeat the errors of a form as a message when deferred data loads after it', function () {
    $this->actingAs(User::factory()->admin()->create());

    $page = visit(route('settings.limits'))->wait(1)
        ->fill('[data-testid="limit-awake_cap"] input', '0')
        ->click('[data-testid="limits-save"]')
        ->wait(2.5)
        ->assertNoJavaScriptErrors();

    expect($page->script('document.body.innerText.match(/must be at least/g)?.length'))->toBe(1);
});
