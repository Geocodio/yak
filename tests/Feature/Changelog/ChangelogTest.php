<?php

use App\DataTransferObjects\ChangelogEntry;
use App\Support\Changelog\Changelog;
use App\Support\Changelog\ChangelogEntryParser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;

beforeEach(function (): void {
    config([
        'yak.changelog.path' => base_path('tests/Fixtures/changelog/valid'),
        'yak.changelog.images_path' => base_path('tests/Fixtures/changelog/images'),
    ]);
});

it('reads entries newest first', function (): void {
    expect(Changelog::entries()->pluck('slug')->all())->toBe(['beta', 'gamma', 'alpha']);
});

it('renders bullets to html', function (): void {
    $alpha = Changelog::entries()->firstWhere('slug', 'alpha');

    expect($alpha->bulletsHtml)->toHaveCount(2)
        ->and($alpha->bulletsHtml[0])->toContain('<strong>bold</strong>')
        ->and($alpha->bulletsHtml[0])->not->toContain('<p>')
        ->and($alpha->bulletsHtml[0])->not->toContain('<ul>');
});

it('builds the image url', function (): void {
    expect(Changelog::entries()->firstWhere('slug', 'alpha')->imageUrl())->toBe(asset('images/changelog/alpha.webp'));
});

it('finds the latest feature', function (): void {
    expect(Changelog::latestFeature()->slug)->toBe('gamma');
});

it('reads the link of an entry and leaves it empty when there is none', function (): void {
    $entries = Changelog::entries()->keyBy('slug');

    expect($entries['alpha']->link)->toBe('/observations')
        ->and($entries['alpha']->linkLabel)->toBe('Observations')
        ->and($entries['beta']->link)->toBeNull()
        ->and($entries['beta']->linkLabel)->toBeNull()
        ->and(ChangelogEntryParser::validate(base_path('tests/Fixtures/changelog/valid/alpha.md')))->toBe([]);
});

it('skips and reports an invalid entry', function (): void {
    Exceptions::fake();
    config(['yak.changelog.path' => base_path('tests/Fixtures/changelog/mixed')]);

    expect(Changelog::entries()->pluck('slug')->all())->toBe(['ok']);
    Exceptions::assertReportedCount(3);
    Exceptions::assertReported(InvalidArgumentException::class);
});

it('validates the rules', function (string $file): void {
    expect(ChangelogEntryParser::validate(base_path("tests/Fixtures/changelog/invalid/{$file}")))->not->toBeEmpty();
})->with(array_map('basename', glob(__DIR__ . '/../../Fixtures/changelog/invalid/*.md')));

it('takes the release date from front matter, then released.json, then the file time', function (): void {
    $directory = sys_get_temp_dir() . '/changelog-dates-' . uniqid();
    mkdir($directory);
    $entry = "---\ntitle: Example\nkind: fix\n---\n";
    file_put_contents("{$directory}/a.md", "---\ntitle: Example\nkind: fix\nreleased: 2026-12-09\n---\n");
    file_put_contents("{$directory}/b.md", $entry);
    file_put_contents("{$directory}/c.md", $entry);
    file_put_contents("{$directory}/released.json", '{"b": "2026-12-11T10:00:00+00:00"}');
    touch("{$directory}/c.md", CarbonImmutable::parse('2026-12-05 08:00:00 UTC')->getTimestamp());
    config(['yak.changelog.path' => $directory]);

    $dates = Changelog::entries()->mapWithKeys(fn ($entry): array => [$entry->slug => $entry->releasedAt]);

    expect($dates['a']->toDateString())->toBe('2026-12-09')
        ->and($dates['b']->utc()->format('Y-m-d H:i'))->toBe('2026-12-11 10:00')
        ->and($dates['c']->getTimestamp())->toBe(CarbonImmutable::parse('2026-12-05 08:00:00 UTC')->getTimestamp());

    array_map('unlink', glob("{$directory}/*"));
    rmdir($directory);
});

it('validates the real changelog', function (): void {
    config(['yak.changelog.path' => base_path('changelog'), 'yak.changelog.images_path' => public_path('images/changelog')]);

    $problems = collect(Changelog::files(base_path('changelog')))
        ->mapWithKeys(fn (string $file): array => [basename($file) => ChangelogEntryParser::validate($file)])
        ->filter();

    expect($problems->all())->toBe([]);
});

it('fails the check command on a broken entry', function (): void {
    config(['yak.changelog.path' => base_path('tests/Fixtures/changelog/mixed')]);

    $this->artisan('changelog:check')->expectsOutputToContain('broken.md')->assertExitCode(1);
});

it('passes the check command on the real changelog', function (): void {
    config(['yak.changelog.path' => base_path('changelog'), 'yak.changelog.images_path' => public_path('images/changelog')]);

    $this->artisan('changelog:check')->assertExitCode(0);
});

it('survives a cache store that serializes', function (): void {
    config(['cache.default' => 'file']);
    Cache::store('file')->flush();

    try {
        $first = Changelog::entries();
        $second = Changelog::entries();

        expect($first->pluck('slug')->all())->toBe(['beta', 'gamma', 'alpha'])
            ->and($second->pluck('slug')->all())->toBe(['beta', 'gamma', 'alpha'])
            ->and($second->first())->toBeInstanceOf(ChangelogEntry::class)
            ->and($second->firstWhere('slug', 'alpha')->imageUrl())->toBe(asset('images/changelog/alpha.webp'));
    } finally {
        Cache::store('file')->flush();
    }
});

it('reports a non-date released value as a problem, not a warning', function (): void {
    $directory = sys_get_temp_dir() . '/changelog-list-' . uniqid();
    mkdir($directory);
    file_put_contents("{$directory}/listed.md", "---\ntitle: Example\nkind: fix\nreleased: [a, b]\n---\n");

    expect(ChangelogEntryParser::validate("{$directory}/listed.md"))->toContain('The released date must be a Y-m-d date.');

    unlink("{$directory}/listed.md");
    rmdir($directory);
});

it('skips an entry that throws anything while loading', function (): void {
    Exceptions::fake();
    Process::fake(fn () => throw new RuntimeException('git is unavailable'));
    $directory = sys_get_temp_dir() . '/changelog-throw-' . uniqid();
    mkdir($directory);
    file_put_contents("{$directory}/ok.md", "---\ntitle: Fine\nkind: fix\nreleased: 2026-12-01\n---\n");
    file_put_contents("{$directory}/undated.md", "---\ntitle: Undated\nkind: fix\n---\n");
    config(['yak.changelog.path' => $directory]);

    expect(Changelog::entries()->pluck('slug')->all())->toBe(['ok']);
    Exceptions::assertReported(RuntimeException::class);

    array_map('unlink', glob("{$directory}/*"));
    rmdir($directory);
});

it('reads the newest release time from a small cached string', function (): void {
    config(['cache.default' => 'file']);
    Cache::store('file')->flush();

    try {
        $newest = Changelog::entries()->first()->releasedAt;
        Cache::store('file')->flush();

        expect(Changelog::latestReleasedAt()->equalTo($newest))->toBeTrue();

        // Served from the cached string: the entries are not read again.
        config(['yak.changelog.path' => base_path('tests/Fixtures/changelog/valid')]);
        Process::fake();
        expect(Changelog::latestReleasedAt()->equalTo($newest))->toBeTrue();

        config(['yak.changelog.path' => base_path('tests/Fixtures/changelog/empty')]);
        expect(Changelog::latestReleasedAt())->toBeNull();
    } finally {
        Cache::store('file')->flush();
    }
});

it('dates an entry only by a real calendar date written in the front matter', function (): void {
    $directory = sys_get_temp_dir() . '/changelog-date-' . uniqid();
    mkdir($directory);
    file_put_contents("{$directory}/ok.md", "---\ntitle: Example\nkind: fix\nreleased: 2026-12-15\n---\n");
    file_put_contents("{$directory}/quoted.md", "---\ntitle: Example\nkind: fix\nreleased: \"2026-12-14\"\n---\n");
    config(['yak.changelog.path' => $directory]);

    expect(Changelog::entries()->mapWithKeys(fn ($entry): array => [$entry->slug => $entry->releasedAt->toDateString()])->all())
        ->toBe(['ok' => '2026-12-15', 'quoted' => '2026-12-14']);

    array_map('unlink', glob("{$directory}/*"));
    rmdir($directory);
});
