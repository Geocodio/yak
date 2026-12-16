<?php

use App\Models\User;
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

it('names the newest unseen feature and counts the others, ignoring fixes', function (): void {
    $this->actingAs(longTimeUser(['changelog_seen_at' => '2026-12-01 00:00:00']))
        ->get(route('observations'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('changelogPopout.title', 'Example feature gamma')
            ->where('changelogPopout.lineHtml', fn (string $html) => str_contains($html, 'One point.'))
            ->where('changelogPopout.imageUrl', null)
            ->where('changelogPopout.link', ['href' => '/automations', 'label' => 'Automations'])
            ->where('changelogPopout.moreCount', 1)
            ->where('changelogPopout.releasedAt', fn (string $value) => str_starts_with($value, '2026-12-12')));
});

it('is absent when nothing is unseen', function (?string $seenAt, ?string $dismissedAt, string $createdAt): void {
    $this->actingAs(User::factory()->create(['changelog_seen_at' => $seenAt, 'changelog_popout_dismissed_at' => $dismissedAt, 'created_at' => $createdAt]))
        ->get(route('observations'))
        ->assertInertia(fn (Assert $page) => $page->missing('changelogPopout'));
})->with([
    'seen after the newest feature' => ['2026-12-12 10:00:00', null, '2026-11-01 00:00:00'],
    'dismissed after the newest feature' => [null, '2026-12-12 10:00:00', '2026-11-01 00:00:00'],
    'a brand new account' => [null, null, '2026-12-12 14:00:00'],
]);

it('is absent from a partial reload', function (): void {
    $this->actingAs(longTimeUser());
    $version = $this->get(route('observations'))->viewData('page')['version'];

    $this->get(route('observations'), ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Inertia-Partial-Component' => 'Observations/Index', 'X-Inertia-Partial-Data' => 'nav'])
        ->assertOk()
        ->assertJsonMissingPath('props.changelogPopout');
});

it('stores the newest unseen feature on dismiss, keeps the dot, and drops the popout', function (): void {
    $user = longTimeUser(['changelog_seen_at' => '2026-12-01 00:00:00']);

    $this->actingAs($user)->post(route('changelog.dismiss'))->assertRedirect();

    expect($user->refresh()->changelog_popout_dismissed_at->toDateString())->toBe('2026-12-12');
    expect($user->changelog_seen_at->toDateString())->toBe('2026-12-01');

    Inertia::flushShared();
    $this->actingAs($user)->get(route('observations'))
        ->assertInertia(fn (Assert $page) => $page->where('changelogUnread', true)->missing('changelogPopout'));
});

it('shows only the features that came after a dismissal', function (): void {
    $this->actingAs(longTimeUser(['changelog_popout_dismissed_at' => '2026-12-09 00:00:00']))
        ->get(route('observations'))
        ->assertInertia(fn (Assert $page) => $page->where('changelogPopout.title', 'Example feature gamma')->where('changelogPopout.moreCount', 1));
});

it('shows the screenshot URL when the newest unseen feature has one', function (): void {
    $directory = sys_get_temp_dir() . '/changelog-popout-' . uniqid();
    mkdir($directory);
    file_put_contents("{$directory}/shot.md", "---\ntitle: With a shot\nkind: feature\nicon: sparkles\nimage: alpha.webp\nreleased: 2026-12-12\n---\n- Look.\n");
    config(['yak.changelog.path' => $directory]);

    $this->actingAs(longTimeUser(['changelog_seen_at' => '2026-12-01 00:00:00']))
        ->get(route('observations'))
        ->assertInertia(fn (Assert $page) => $page->where('changelogPopout.imageUrl', asset('images/changelog/alpha.webp'))->where('changelogPopout.moreCount', 0));

    array_map('unlink', glob("{$directory}/*"));
    rmdir($directory);
});
