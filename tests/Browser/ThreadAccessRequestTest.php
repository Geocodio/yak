<?php

use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

it('lets a teammate ask for access and the owner give it', function () {
    Mail::fake();
    $owner = User::factory()->create(['name' => 'Jane Cooper']);
    $person = User::factory()->create(['name' => 'Sam Lee']);
    $thread = Thread::factory()->private($owner)->create(['title' => 'Rework the checkout flow']);
    $url = route('threads.show', $thread, false);

    $this->actingAs($person);
    $waiting = visit($url)
        ->assertSee('This thread is private')
        ->assertDontSee('Rework the checkout flow')
        ->click('[data-testid="request-access"]')
        ->assertSee('Request sent')
        ->assertNoJavaScriptErrors();

    $this->actingAs($owner);
    visit($url)
        ->assertSee('Sam Lee asks for access to this thread')
        ->press('Give access')
        ->assertVisible('[data-testid="access-given"]')
        ->assertSeeIn('[data-testid="visibility-badge"]', 'Shared')
        ->assertNoJavaScriptErrors();

    // The waiting page polls every ten seconds and opens the thread by itself.
    $this->actingAs($person);
    waitUntilSeen($waiting, 'Rework the checkout flow');
    $waiting->assertMissing('[data-testid="thread-unavailable"]')->assertNoJavaScriptErrors();
});
