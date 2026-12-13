<?php

use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;

it('reads the request of an email thread as a note and a forwarded message', function () {
    $thread = Thread::factory()->create();
    YakTask::factory()->create([
        'thread_id' => $thread->id,
        'repo' => $thread->repo,
        'source' => 'email',
        'description' => "Please look at this.\n\n---\n\n---------- Forwarded message ---------\nFrom: Jane Cooper <jane@example.test>\nDate: Sun, Nov 9, 2026 at 8:31 PM\nSubject: Budget\n\n• one\n• two\n\nSecond paragraph",
    ]);
    $this->actingAs(User::factory()->create());

    visit("/threads/{$thread->public_id}")
        ->assertSeeIn('[data-testid="email-request"]', 'Please look at this.')
        ->assertSeeIn('[data-testid="email-forwarded"]', 'Forwarded message')
        ->assertSeeIn('[data-testid="email-forwarded"]', 'Jane Cooper')
        ->assertSeeIn('[data-testid="email-forwarded"]', 'Second paragraph')
        ->assertNoJavaScriptErrors();
});
