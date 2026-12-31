<?php

use App\Models\User;
use Illuminate\Support\Facades\File;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    config([
        'yak.changelog.path' => base_path('tests/Fixtures/changelog/valid'),
        'yak.changelog.images_path' => base_path('tests/Fixtures/changelog/images'),
    ]);
    $this->travelTo('2026-12-12 15:00');
});

function longTimeUser(array $attributes = []): User
{
    return User::factory()->create(['created_at' => '2026-11-01 00:00:00', ...$attributes]);
}

it('names the newest unseen feature, ignores fixes, and stays away from a partial reload', function (): void {
    $this->actingAs(longTimeUser(['changelog_seen_at' => '2026-12-01 00:00:00']));

    $version = $this->get(route('observations'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('changelogPopout.title', 'Example feature gamma')
            ->where('changelogPopout.lineHtml', 'One point.')
            ->where('changelogPopout.imageUrl', null)
            ->where('changelogPopout.link', ['href' => '/automations', 'label' => 'Automations'])
            ->where('changelogPopout.moreCount', 1)
            ->where('changelogPopout.releasedAt', '2026-12-12T00:00:00+00:00'))
        ->viewData('page')['version'];

    $this->get(route('observations'), ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Inertia-Partial-Component' => 'Observations/Index', 'X-Inertia-Partial-Data' => 'nav'])
        ->assertOk()
        ->assertJsonMissingPath('props.changelogPopout')
        ->assertJsonMissingPath('props.changelogUnread');
});

it('is absent when nothing is unseen', function (?string $seenAt, ?string $dismissedAt, string $createdAt): void {
    $this->actingAs(User::factory()->create(['changelog_seen_at' => $seenAt, 'changelog_popout_dismissed_at' => $dismissedAt, 'created_at' => $createdAt]))
        ->get(route('observations'))
        ->assertInertia(fn (Assert $page) => $page->missing('changelogPopout'));
})->with([
    'seen after the newest feature' => ['2026-12-12 10:00:00', null, '2026-11-01 00:00:00'],
    'dismissed at the newest feature' => [null, '2026-12-12 00:00:00', '2026-11-01 00:00:00'],
    'a brand new account' => [null, null, '2026-12-12 14:00:00'],
]);

it('stores the newest unseen feature on dismiss, keeps the dot, and drops the popout', function (): void {
    $user = longTimeUser(['changelog_seen_at' => '2026-12-01 00:00:00']);

    $this->actingAs($user)->post(route('changelog.dismiss'))->assertRedirect();

    expect($user->refresh()->changelog_popout_dismissed_at->toDateTimeString())->toBe('2026-12-12 00:00:00')
        ->and($user->changelog_seen_at->toDateString())->toBe('2026-12-01');

    Inertia::flushShared();
    $this->get(route('observations'))
        ->assertInertia(fn (Assert $page) => $page->where('changelogUnread', true)->missing('changelogPopout'));
});

it('leaves the dismissal alone when nothing is unseen', function (): void {
    $user = longTimeUser(['changelog_seen_at' => '2026-12-12 10:00:00']);

    $this->actingAs($user)->post(route('changelog.dismiss'))->assertRedirect();

    expect($user->refresh()->changelog_popout_dismissed_at)->toBeNull();
});

it('shows only the features that came after a dismissal, with the screenshot of the newest', function (): void {
    $directory = sys_get_temp_dir() . '/changelog-popout-' . uniqid('', true);
    File::ensureDirectoryExists($directory);
    $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($directory));
    foreach (['shot' => '2026-12-12', 'old' => '2026-12-09'] as $slug => $date) {
        File::put("{$directory}/{$slug}.md", "---\ntitle: With a {$slug}\nkind: feature\nicon: sparkles\nimage: alpha.webp\nreleased: {$date}\n---\n- Look.\n");
    }
    config(['yak.changelog.path' => $directory]);

    $this->actingAs(longTimeUser(['changelog_popout_dismissed_at' => '2026-12-09 00:00:00']))
        ->get(route('observations'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('changelogPopout.title', 'With a shot')
            ->where('changelogPopout.imageUrl', asset('images/changelog/alpha.webp'))
            ->where('changelogPopout.moreCount', 0));
});
