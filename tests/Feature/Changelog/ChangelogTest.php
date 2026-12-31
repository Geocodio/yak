<?php

use App\Support\Changelog\Changelog;
use App\Support\Changelog\ChangelogEntryParser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function (): void {
    config([
        'yak.changelog.path' => base_path('tests/Fixtures/changelog/valid'),
        'yak.changelog.images_path' => base_path('tests/Fixtures/changelog/images'),
    ]);
});

/** @param array<string, string> $files file name => content */
function makeChangelogFolder(array $files): string
{
    $directory = sys_get_temp_dir() . '/changelog-' . uniqid('', true);
    File::ensureDirectoryExists($directory);
    foreach ($files as $name => $content) {
        File::put("{$directory}/{$name}", $content);
    }
    config(['yak.changelog.path' => $directory]);
    test()->beforeApplicationDestroyed(fn () => File::deleteDirectory($directory));

    return $directory;
}

it('reads the entries newest first with their html, image and link, also from a cache that serializes', function (): void {
    config(['cache.default' => 'file']);
    Cache::store('file')->flush();
    $this->beforeApplicationDestroyed(fn () => Cache::store('file')->flush());

    Changelog::entries();
    $entries = Changelog::entries();
    $bySlug = $entries->keyBy('slug');

    expect($entries->pluck('slug')->all())->toBe(['beta', 'gamma', 'alpha'])
        ->and($bySlug['alpha']->bulletsHtml)->toBe(['Now <strong>bold</strong> works.', 'A second point.'])
        ->and($bySlug['alpha']->imageUrl())->toBe(asset('images/changelog/alpha.webp'))
        ->and([$bySlug['alpha']->link, $bySlug['alpha']->linkLabel])->toBe(['/observations', 'Observations'])
        ->and([$bySlug['beta']->link, $bySlug['beta']->linkLabel, $bySlug['beta']->imageUrl()])->toBe([null, null, null])
        ->and(Changelog::latestFeature()->slug)->toBe('gamma')
        ->and(ChangelogEntryParser::validate(base_path('tests/Fixtures/changelog/valid/alpha.md')))->toBe([]);
});

it('skips and reports every entry that is invalid', function (): void {
    Exceptions::fake();
    config(['yak.changelog.path' => base_path('tests/Fixtures/changelog/mixed')]);

    expect(Changelog::entries()->pluck('slug')->all())->toBe(['ok']);
    Exceptions::assertReportedCount(3);
    Exceptions::assertReported(InvalidArgumentException::class);
});

it('names the rule that each invalid entry breaks', function (): void {
    $link = 'The link must be a path that starts with / and opens a page of the app.';
    $pair = 'The link and the link_label go together: set both or neither.';
    $date = 'The released date must be a Y-m-d date.';
    $problems = [
        'Bad_Name' => 'The file name must use only lowercase letters, digits and hyphens.',
        'bad-date' => $date,
        'digits-date' => $date,
        'rolled-over-date' => $date,
        'feature-no-icon' => 'A feature needs an icon from the allowed list.',
        'feature-title-too-long' => 'The title is longer than 60 characters.',
        'fix-title-too-long' => 'The title is longer than 140 characters.',
        'fix-with-bullets' => 'A fix has no bullets.',
        'four-bullets' => 'A feature needs 1 to 3 bullets.',
        'image-with-slash' => 'The image must be a file name without a folder.',
        'missing-image' => 'The image does not exist in the changelog images folder.',
        'kind-other' => 'The kind must be feature or fix.',
        'missing-title' => 'The title is missing.',
        'label-without-link' => $pair,
        'link-without-label' => $pair,
        'link-external' => $link,
        'link-post-only' => $link,
        'link-protocol-relative' => $link,
        'link-unknown-path' => $link,
        'link-label-too-long' => 'The link_label must be plain text of at most 30 characters.',
    ];
    $invalid = base_path('tests/Fixtures/changelog/invalid');

    foreach ($problems as $file => $problem) {
        expect(ChangelogEntryParser::validate("{$invalid}/{$file}.md"))->toBe([$problem], $file);
    }
    foreach (['impossible-date', 'not-yaml'] as $file) {
        expect(ChangelogEntryParser::validate("{$invalid}/{$file}.md")[0])->toStartWith('The front matter is not valid YAML:');
    }

    $directory = makeChangelogFolder(['listed.md' => "---\ntitle: Example\nkind: fix\nreleased: [a, b]\n---\n"]);
    expect(ChangelogEntryParser::validate("{$directory}/listed.md"))->toContain($date);
});

it('takes the release date from front matter, then released.json, then the first commit, then the file time', function (): void {
    $undated = "---\ntitle: Example\nkind: fix\n---\n";
    $directory = makeChangelogFolder([
        'written.md' => "---\ntitle: Example\nkind: fix\nreleased: 2026-12-15\n---\n",
        'quoted.md' => "---\ntitle: Example\nkind: fix\nreleased: \"2026-12-14\"\n---\n",
        'json.md' => $undated,
        'git.md' => $undated,
        'untracked.md' => $undated,
        'released.json' => '{"json": "2026-12-11T09:30:00-05:00", "written": "2026-01-01T00:00:00+00:00"}',
    ]);
    touch("{$directory}/untracked.md", CarbonImmutable::parse('2026-12-05 08:00:00 UTC')->getTimestamp());
    Process::fake(fn ($process) => Process::result(str_ends_with(implode(' ', $process->command), '/git.md') ? "2026-12-07T10:00:00+00:00\n2026-12-08T10:00:00+00:00\n" : ''));

    $dates = Changelog::entries()->mapWithKeys(fn ($entry): array => [$entry->slug => $entry->releasedAt->utc()->format('Y-m-d H:i')])->all();

    expect($dates)->toBe(['written' => '2026-12-15 00:00', 'quoted' => '2026-12-14 00:00', 'json' => '2026-12-11 14:30', 'git' => '2026-12-07 10:00', 'untracked' => '2026-12-05 08:00']);
    Process::assertRan(fn ($process): bool => in_array('--first-parent', $process->command, true));
});

it('skips an entry that throws anything while loading', function (): void {
    Exceptions::fake();
    Process::fake(fn () => throw new RuntimeException('git is unavailable'));
    makeChangelogFolder([
        'ok.md' => "---\ntitle: Fine\nkind: fix\nreleased: 2026-12-01\n---\n",
        'undated.md' => "---\ntitle: Undated\nkind: fix\n---\n",
    ]);

    expect(Changelog::entries()->pluck('slug')->all())->toBe(['ok']);
    Exceptions::assertReported(RuntimeException::class);
});

it('keeps the newest release time cached until a file changes', function (): void {
    config(['yak.version.commit' => null]);
    $entry = fn (string $date): string => "---\ntitle: Example\nkind: fix\nreleased: {$date}\n---\n";
    $directory = makeChangelogFolder(['one.md' => $entry('2026-12-01')]);
    touch("{$directory}/one.md", 1_000);

    expect(Changelog::latestReleasedAt()->toDateString())->toBe('2026-12-01');

    File::put("{$directory}/one.md", $entry('2026-12-02'));
    touch("{$directory}/one.md", 1_000);
    clearstatcache();
    expect(Changelog::latestReleasedAt()->toDateString())->toBe('2026-12-01');

    touch("{$directory}/one.md", 2_000);
    clearstatcache();
    expect(Changelog::latestReleasedAt()->toDateString())->toBe('2026-12-02');

    config(['yak.changelog.path' => base_path('tests/Fixtures/changelog/empty')]);
    expect(Changelog::latestReleasedAt())->toBeNull();
});

it('passes the check command on the real changelog and fails it on a broken entry', function (): void {
    config(['yak.changelog.path' => base_path('tests/Fixtures/changelog/mixed')]);
    $this->artisan('changelog:check')->expectsOutputToContain('broken.md')->assertExitCode(1);

    config(['yak.changelog.path' => base_path('changelog'), 'yak.changelog.images_path' => public_path('images/changelog')]);
    $this->artisan('changelog:check')->assertExitCode(0);
});
