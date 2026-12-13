<?php

use App\Models\User;

it('saves a notification toggle across a reload and offers the install prompt', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $page = visit(route('settings.notifications'))
        ->assertSee('Yak can tap your phone or desktop when a thread needs you')
        ->assertSee('Push is not set up on this server')
        ->assertSee('Turn finished')
        ->assertVisible('[data-testid="event-toggles"]');

    $toggle = '[data-testid="event-toggle-turn_finished"]';
    $before = $page->attribute($toggle, 'aria-checked');
    $page->click($toggle)->wait(1);

    $page->refresh();
    expect($page->attribute($toggle, 'aria-checked'))->not->toBe($before);

    $page->assertMissing('[data-testid="install-button"]')
        ->script("window.dispatchEvent(new Event('beforeinstallprompt'))");
    $page->assertVisible('[data-testid="install-button"]')
        ->assertNoJavaScriptErrors();
});
