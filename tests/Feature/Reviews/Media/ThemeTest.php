<?php

use App\Models\Repository;
use App\Models\User;
use App\Models\VideoTheme;
use App\Services\VideoThemeResolver;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('artifacts');
});

it('defaults the theme to the spec palette and keeps a public site url on a repository', function (): void {
    expect(config('yak.video.theme.colors.accent'))->toBe('#c4744a')
        ->and(config('yak.video.theme.colors.background'))->toBe('#f5f0e8')
        ->and(config('yak.video.theme.fonts.display'))->toBe('Bricolage Grotesque')
        ->and(config('yak.video.theme.logo'))->toBeNull()
        ->and(config('yak.video.duration_bounds'))->toBe([10, 120])
        ->and(app(VideoThemeResolver::class)->resolve())->toBe(config('yak.video.theme'))
        ->and(Repository::factory()->create(['public_site_url' => 'https://www.example.com'])->fresh()->public_site_url)->toBe('https://www.example.com');
});

// The composition owns the canonical defaults; this checks that the PHP copy has not drifted from them.
it('matches the composition theme defaults', function (): void {
    $result = Process::path(base_path('video'))->timeout(120)->run(['npx', 'tsx', 'scripts/timeline.ts', '--theme-defaults']);

    expect($result->successful())->toBeTrue();

    $defaults = json_decode($result->output(), true);

    expect($defaults['theme'])->toBe(config('yak.video.theme'))
        ->and($defaults['fonts'])->toBe(VideoThemeResolver::FONT_FAMILIES);
})->skip(fn (): bool => ! is_dir(base_path('video/node_modules')), 'video/node_modules not installed');

it('layers the saved row over the base over the defaults, key by key', function (): void {
    VideoTheme::factory()->create(['id' => 1, 'theme' => ['colors' => ['accent' => '#112233'], 'fonts' => ['display' => 'Sora']]]);

    $resolved = app(VideoThemeResolver::class)->resolve([
        'colors' => ['accent' => '#999999', 'done' => '#000000'],
        'fonts' => ['display' => 'Lora', 'body' => 'Inter'],
    ]);

    expect($resolved['colors']['accent'])->toBe('#112233')
        ->and($resolved['colors']['done'])->toBe('#000000')
        ->and($resolved['colors']['background'])->toBe('#f5f0e8')
        ->and($resolved['fonts']['display'])->toBe('Sora')
        ->and($resolved['fonts']['body'])->toBe('Inter')
        ->and($resolved['fonts']['mono'])->toBe('JetBrains Mono')
        ->and($resolved['logo'])->toBeNull();
});

it('degrades to the defaults when the saved row is malformed', function (array $theme): void {
    VideoTheme::factory()->create(['id' => 1, 'theme' => $theme]);

    expect(app(VideoThemeResolver::class)->resolve())->toBe(config('yak.video.theme'));
})->with([
    'sections that are not maps' => [['colors' => 'not-an-array', 'fonts' => null]],
    'an empty theme' => [[]],
]);

it('saves a theme with its logo and links the logo by the time of the change', function (): void {
    $user = User::factory()->create();

    expect(VideoTheme::current()->theme)->toBe(config('yak.video.theme'));

    $this->travel(1)->minutes();
    $row = app(VideoThemeResolver::class)->save(['colors' => ['accent' => '#112233']], $user->id, 'theme/logo.svg');

    expect($row->theme)->toBe(['colors' => ['accent' => '#112233']])
        ->and($row->updated_by)->toBe($user->id)
        ->and($row->logo_path)->toBe('theme/logo.svg')
        ->and($row->updatedBy->is($user))->toBeTrue()
        ->and(app(VideoThemeResolver::class)->resolve()['logo'])->toBe(route('video-theme.logo') . '?v=' . now()->getTimestamp());
});

it('resets to the defaults and deletes the logo file', function (): void {
    Storage::disk('artifacts')->put('theme/logo.png', 'png-bytes');
    VideoTheme::factory()->create(['id' => 1, 'theme' => ['colors' => ['accent' => '#112233']], 'logo_path' => 'theme/logo.png']);
    $user = User::factory()->create();

    $row = app(VideoThemeResolver::class)->reset($user->id);

    expect($row->theme)->toBe(config('yak.video.theme'))
        ->and($row->logo_path)->toBeNull()
        ->and($row->updated_by)->toBe($user->id);
    Storage::disk('artifacts')->assertMissing('theme/logo.png');
});
