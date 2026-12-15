<?php

use App\Models\User;
use Tests\Support\SavedPage;

/*
 * The Changelog page that the page tests open. UPDATE_PAGE_FIXTURES=1 saves it again.
 */
beforeEach(function (): void {
    SavedPage::start();
    $this->travelTo('2026-12-12 15:00');
    config([
        'yak.changelog.path' => base_path('tests/Fixtures/changelog/valid'),
        'yak.changelog.images_path' => base_path('tests/Fixtures/changelog/images'),
    ]);
});

it('saves the page for a person who visited before', function (): void {
    $this->actingAs(User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com', 'changelog_seen_at' => '2026-12-11 09:00:00']));

    SavedPage::matches('changelog', $this->get(route('changelog')));
});

it('saves the page for a first visit', function (): void {
    $this->actingAs(User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']));

    SavedPage::matches('changelog-first-visit', $this->get(route('changelog')));
});
