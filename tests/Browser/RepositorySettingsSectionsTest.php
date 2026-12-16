<?php

use App\Jobs\RefreshRemoteReadJob;
use App\Models\Repository;
use App\Models\User;
use App\Services\Remote\RemoteRead;
use Illuminate\Support\Facades\Bus;

it('adds a repository from the list, sees its setup, and saves a change on General, and saves a change with the save bar', function () {
    // The .yak/ files are a background read; it runs, and the reload below stands in for the broadcast that tells the page.
    Bus::fake()->except(RefreshRemoteReadJob::class);
    fakeYakFiles([]);
    $this->actingAs(User::factory()->admin()->create());

    config(['yak.channels.github.installation_id' => 42]);
    RemoteRead::put('github-installation-repos:42', [['id' => 7, 'full_name' => 'acme/widget-shop', 'name' => 'Widget Shop', 'description' => null, 'default_branch' => 'main', 'clone_url' => 'https://github.com/acme/widget-shop.git', 'pushed_at' => now()->subDay()->toIso8601String(), 'private' => true, 'language' => 'PHP', 'archived' => false]]);

    visit('/repos/create')
        ->assertSee('Widget Shop')
        ->click('[data-testid="add-row-acme/widget-shop"] [role="checkbox"]')
        ->click('[data-testid="save-repository"]')
        ->assertSee('1 repository added')
        ->assertSee('Widget Shop');

    expect(Repository::where('slug', 'acme/widget-shop')->exists())->toBeTrue();

    $page = visit('/repos/acme/widget-shop/edit')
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
