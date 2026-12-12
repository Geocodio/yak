<?php

use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

it('lets a teammate ask for access and the owner give it', function () {
    Mail::fake();
    $owner = User::factory()->create(['name' => 'Dana Reyes']);
    $person = User::factory()->create(['name' => 'Sam Okafor']);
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
        ->assertSee('Sam Okafor asks for access to this thread')
        ->press('Give access')
        ->assertVisible('[data-testid="access-given"]')
        ->assertSeeIn('[data-testid="visibility-badge"]', 'Shared')
        ->assertNoJavaScriptErrors();

    // The waiting page polls and opens the thread by itself.
    $this->actingAs($person);
    $waiting->wait(11)
        ->assertSee('Rework the checkout flow')
        ->assertMissing('[data-testid="thread-unavailable"]')
        ->assertNoJavaScriptErrors();
});

it('says when a thread does not exist', function () {
    $this->actingAs(User::factory()->create());

    visit('/threads/zzzzzzzz')->assertSee('Yak cannot find this thread')->assertNoJavaScriptErrors();
});
