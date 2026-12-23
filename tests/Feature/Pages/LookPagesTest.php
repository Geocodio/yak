<?php

use App\Models\User;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\SavedPage;

/*
 * The page that the look page tests (tests/Pages/look) open. UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    Queue::fake();
    Process::fake();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->actingAs($this->jane);
});

it('saves the look page of a person who has not picked anything', function (): void {
    SavedPage::matches('settings/look', $this->get(route('settings.look')));
});
