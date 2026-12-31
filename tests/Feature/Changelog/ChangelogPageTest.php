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

it('groups entries by day with features before fixes and records the visit', function (): void {
    $user = User::factory()->create(['changelog_seen_at' => '2026-12-11 09:00:00']);

    $this->actingAs($user)
        ->get(route('changelog', ['before' => 'abc']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Changelog/Index')
            ->where('days.0.date', '2026-12-12')
            ->where('days.0.label', 'Today')
            ->where('days.0.detail', 'Saturday, 12 Dec')
            ->where('days.0.isToday', true)
            ->where('days.0.features.0.slug', 'gamma')
            ->where('days.0.features.0.link', ['href' => '/automations', 'label' => 'Automations'])
            ->where('days.0.fixes.0.slug', 'beta')
            ->where('days.0.fixes.0.link', null)
            ->where('days.1.date', '2026-12-10')
            ->where('days.1.label', 'Thursday')
            ->where('days.1.detail', '10 Dec')
            ->where('days.1.isToday', false)
            ->where('earlierUrl', null)
            ->where('lastSeenAt', '2026-12-11T09:00:00+00:00'));

    expect($user->refresh()->changelog_seen_at->toDateTimeString())->toBe('2026-12-12 00:00:00');
});

it('shows the 60 newest days and links to earlier ones', function (): void {
    $directory = sys_get_temp_dir() . '/changelog-days-' . uniqid('', true);
    File::ensureDirectoryExists($directory);
    $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($directory));
    foreach (range(0, 60) as $offset) {
        $date = now()->subDays($offset)->toDateString();
        File::put("{$directory}/day-{$offset}.md", "---\ntitle: Day {$offset}\nkind: fix\nreleased: {$date}\n---\n");
    }
    config(['yak.changelog.path' => $directory]);
    $earlierUrl = route('changelog', ['before' => now()->subDays(59)->toDateString()]);

    $this->actingAs(User::factory()->create())->get(route('changelog'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('days', 60)
            ->where('days.1.label', 'Yesterday')
            ->where('days.1.detail', 'Friday, 11 Dec')
            ->where('earlierUrl', $earlierUrl)
            ->where('lastSeenAt', null));

    $this->get($earlierUrl)
        ->assertInertia(fn (Assert $page) => $page->has('days', 1)->where('days.0.fixes.0.slug', 'day-60')->where('earlierUrl', null));
});

it('stores a release time with a utc offset as the same instant, leaving nothing unread', function (): void {
    $directory = sys_get_temp_dir() . '/changelog-offset-' . uniqid('', true);
    File::ensureDirectoryExists($directory);
    $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($directory));
    File::put("{$directory}/offset.md", "---\ntitle: Offset\nkind: fix\n---\n");
    File::put("{$directory}/released.json", '{"offset": "2026-12-12T09:30:00-05:00"}');
    config(['yak.changelog.path' => $directory]);
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('changelog'))->assertOk();

    expect($user->refresh()->changelog_seen_at->toIso8601String())->toBe('2026-12-12T14:30:00+00:00');
    // The factory is a singleton, so the first request's shared props would carry over into this one.
    Inertia::flushShared();
    $this->get(route('observations'))->assertInertia(fn (Assert $page) => $page->missing('changelogUnread'));
});

it('records now when there are no entries', function (): void {
    config(['yak.changelog.path' => base_path('tests/Fixtures/changelog/empty')]);
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('changelog'))->assertOk();

    expect($user->refresh()->changelog_seen_at->toDateTimeString())->toBe('2026-12-12 15:00:00');
});

it('does not record a visit that Inertia answers with a version conflict', function (): void {
    $user = User::factory()->create(['changelog_seen_at' => '2026-12-01 00:00:00']);

    $this->actingAs($user)
        ->get(route('changelog'), ['X-Inertia' => 'true', 'X-Inertia-Version' => 'an-older-build'])
        ->assertStatus(409);

    expect($user->refresh()->changelog_seen_at->toDateTimeString())->toBe('2026-12-01 00:00:00');
});

it('shares changelogUnread only when something is new', function (?string $seenAt, bool $isUnread, string $today = '2026-12-12 15:00'): void {
    $this->travelTo($today);

    $this->actingAs(User::factory()->create(['changelog_seen_at' => $seenAt]))
        ->get(route('observations'))
        ->assertInertia(fn (Assert $page) => $isUnread ? $page->where('changelogUnread', true) : $page->missing('changelogUnread'));
})->with([
    'seen at the newest entry' => ['2026-12-12 00:00:00', false],
    'seen before the newest entry' => ['2026-12-11 23:59:59', true],
    'never seen, newest entry exactly 7 days old' => [null, true, '2026-12-19 00:00'],
    'never seen, newest entry older than 7 days' => [null, false, '2026-12-19 00:00:01'],
]);

it('answers the latest feature', function (): void {
    $this->actingAs(User::factory()->create())->getJson(route('changelog.latest'))
        ->assertExactJson(['title' => 'Example feature gamma', 'url' => route('changelog')]);

    config(['yak.changelog.path' => base_path('tests/Fixtures/changelog/empty')]);

    $this->getJson(route('changelog.latest'))->assertExactJson([]);
});

it('needs a login', function (): void {
    $this->get('/changelog')->assertRedirect(route('login'));
});
