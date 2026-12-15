<?php

use App\Models\User;
use App\Support\Changelog\Changelog;
use Carbon\CarbonImmutable;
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

it('groups entries by day with features before fixes', function (): void {
    $this->actingAs(User::factory()->create())
        ->get(route('changelog'))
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
            ->where('days.1.detail', '10 Dec'));
});

it('shows the 60 newest days and links to earlier ones', function (): void {
    $directory = sys_get_temp_dir() . '/changelog-' . uniqid();
    File::ensureDirectoryExists($directory);

    foreach (range(0, 60) as $offset) {
        $date = now()->subDays($offset)->toDateString();
        File::put("{$directory}/day-{$offset}.md", "---\ntitle: Day {$offset}\nkind: fix\nreleased: {$date}\n---\n");
    }
    config(['yak.changelog.path' => $directory]);

    try {
        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('changelog'))
            ->assertInertia(fn (Assert $page) => $page->has('days', 60)->where('earlierUrl', route('changelog', ['before' => now()->subDays(59)->toDateString()])));

        $this->actingAs($user)->get($response->viewData('page')['props']['earlierUrl'])
            ->assertInertia(fn (Assert $page) => $page->has('days', 1)->where('days.0.fixes.0.slug', 'day-60')->where('earlierUrl', null));

    } finally {
        File::deleteDirectory($directory);
    }
});

it('passes the previous visit and records this one', function (): void {
    $user = User::factory()->create(['changelog_seen_at' => '2026-12-11 09:00:00']);

    $this->actingAs($user)->get(route('changelog'))
        ->assertInertia(fn (Assert $page) => $page->where('lastSeenAt', fn (string $value) => str_starts_with($value, '2026-12-11T09:00:00')));

    expect($user->refresh()->changelog_seen_at->toDateTimeString())->toBe(Changelog::entries()->first()->releasedAt->setTimezone(config('app.timezone'))->toDateTimeString());
});

it('stores a release time with a utc offset as the same instant, leaving nothing unread', function (): void {
    $directory = sys_get_temp_dir() . '/changelog-offset-' . uniqid();
    mkdir($directory);
    file_put_contents("{$directory}/offset.md", "---\ntitle: Offset\nkind: fix\n---\n");
    file_put_contents("{$directory}/released.json", '{"offset": "2026-12-12T09:30:00-05:00"}');
    config(['yak.changelog.path' => $directory]);
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('changelog'))->assertOk();

    expect($user->refresh()->changelog_seen_at->getTimestamp())->toBe(CarbonImmutable::parse('2026-12-12T09:30:00-05:00')->getTimestamp());
    // The factory is a singleton, so the first request's shared props would carry over into this one.
    Inertia::flushShared();
    $this->actingAs($user)->get(route('observations'))->assertInertia(fn (Assert $page) => $page->missing('changelogUnread'));

    array_map('unlink', glob("{$directory}/*"));
    rmdir($directory);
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

it('skips the unread check on a partial reload', function (): void {
    $this->actingAs(User::factory()->create(['changelog_seen_at' => '2026-12-01 00:00:00']));
    $version = $this->get(route('observations'))->viewData('page')['version'];

    $this->get(route('observations'), ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Inertia-Partial-Component' => 'Observations/Index', 'X-Inertia-Partial-Data' => 'nav'])
        ->assertOk()
        ->assertJsonMissingPath('props.changelogUnread');
});

it('has no last visit for a first visit', function (): void {
    $this->actingAs(User::factory()->create())->get(route('changelog'))
        ->assertInertia(fn (Assert $page) => $page->where('lastSeenAt', null));
});

it('shares changelogUnread only when something is new', function (?string $seenAt, bool $isUnread, string $today = '2026-12-12 15:00'): void {
    $this->travelTo($today);

    $this->actingAs(User::factory()->create(['changelog_seen_at' => $seenAt]))
        ->get(route('observations'))
        ->assertInertia(fn (Assert $page) => $isUnread ? $page->where('changelogUnread', true) : $page->missing('changelogUnread'));
})->with([
    'seen after the newest entry' => ['2026-12-12 10:00:00', false],
    'seen before the newest entry' => ['2026-12-11 10:00:00', true],
    'never seen, newest entry within 7 days' => [null, true],
    'never seen, newest entry 8 days old' => [null, false, '2026-12-20 12:00'],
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

it('ignores a before value that is not a date', function (): void {
    $this->actingAs(User::factory()->create())->get(route('changelog', ['before' => 'abc']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('days.0.date', '2026-12-12'));
});
