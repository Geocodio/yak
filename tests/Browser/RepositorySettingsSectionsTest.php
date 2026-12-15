<?php

use App\Jobs\RefreshRemoteReadJob;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\Bus;

it('adds a repository, lands on General, and saves a change with the save bar', function () {
    // The .yak/ files are a background read; it runs, and the reload below stands in for the broadcast that tells the page.
    Bus::fake()->except(RefreshRemoteReadJob::class);
    fakeYakFiles([]);
    $this->actingAs(User::factory()->admin()->create());

    $page = visit('/repos/create')
        ->assertSee('After saving, Yak runs a setup task.')
        ->fill('[data-testid="repository-name"]', 'Widget Shop')
        ->fill('[data-testid="repository-git-url"]', 'https://github.com/acme/widget-shop.git')
        ->click('[data-testid="save-repository"]')
        ->assertSee('Identity')
        // Saving waits for the .yak/ files, which can lock a field.
        ->assertSee('Reading .yak/ from main')
        ->refresh()
        ->assertVisible('[data-testid="yak-config-strip"]')
        ->assertMissing('[data-testid="section-save-bar"]');

    // The toast of the new repository covers the save bar until it goes away by itself.
    waitUntilPresent($page, '[data-type="success"]', false);

    $page->fill('[data-testid="repository-name"]', 'Widget Store')
        ->assertVisible('[data-testid="section-save-bar"]')
        ->click('[data-testid="section-save"]')
        ->assertMissing('[data-testid="section-save-bar"]')
        ->assertNoJavascriptErrors();

    expect(Repository::where('name', 'Widget Store')->exists())->toBeTrue()
        ->and(Repository::where('name', 'Widget Shop')->exists())->toBeFalse();
});
