<?php

use App\Jobs\RenderThemeSampleJob;
use App\Models\User;
use App\Models\VideoTheme as VideoThemeRow;
use App\Services\VideoThemeResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    Storage::fake('artifacts');
    $this->actingAs(User::factory()->create());
});

it('renders the defaults, the font list for the picker and no sample', function (): void {
    $this->get(route('settings.video'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Video')
            ->where('theme.colors.accent', '#c4744a')
            ->where('theme.fonts.display', 'Bricolage Grotesque')
            ->where('theme.fontFamilies', VideoThemeResolver::FONT_FAMILIES)
            ->where('sample', null)
            ->where('renderPending', false)
            ->etc());
});

it('saves the colours and a font for each role, and links those fonts', function (): void {
    $fonts = ['display' => 'Fraunces', 'body' => 'Space Grotesk', 'mono' => 'JetBrains Mono'];

    $this->put(route('settings.video.update'), validVideoThemePayload(['colors' => ['accent' => '#112233'], 'fonts' => $fonts]))
        ->assertRedirect(route('settings.video'));

    expect(VideoThemeRow::current()->theme['colors']['accent'])->toBe('#112233')
        ->and(VideoThemeRow::current()->theme['fonts'])->toBe($fonts);

    $this->get(route('settings.video'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('theme.googleFontsHref', fn (string $href) => str_starts_with($href, 'https://fonts.googleapis.com/css2?')
                && str_contains($href, 'family=Fraunces')
                && str_contains($href, 'family=Space+Grotesk')
                && str_contains($href, 'family=JetBrains+Mono'))
            ->etc());
});

it('rejects a colour, font or logo file that is not allowed', function (): void {
    $refused = [
        'colors.accent' => ['colors' => ['accent' => 'not-a-colour']],
        'fonts.display' => ['fonts' => ['display' => 'Comic Sans MS']],
        'fonts.body' => ['fonts' => ['body' => str_repeat('a', 65)]],
        'logo' => ['logo' => UploadedFile::fake()->create('logo.png', 600, 'image/png')],
    ];

    foreach ($refused as $field => $overrides) {
        $this->put(route('settings.video.update'), validVideoThemePayload($overrides))->assertSessionHasErrors([$field]);
    }

    $this->put(route('settings.video.update'), validVideoThemePayload(['logo' => UploadedFile::fake()->create('logo.gif', 10, 'image/gif')]))
        ->assertSessionHasErrors(['logo']);
    expect(VideoThemeRow::current()->logo_path)->toBeNull();
});

it('stores a png logo, replaces it and removes it from the artifacts disk', function (): void {
    $this->put(route('settings.video.update'), validVideoThemePayload(['logo' => UploadedFile::fake()->image('logo.png', 20, 6)]))
        ->assertRedirect(route('settings.video'));
    expect(VideoThemeRow::current()->logo_path)->toBe('theme/logo.png');
    Storage::disk('artifacts')->assertExists('theme/logo.png');

    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" /></svg>';
    $this->put(route('settings.video.update'), validVideoThemePayload(['logo' => UploadedFile::fake()->createWithContent('logo.svg', $svg)]));
    Storage::disk('artifacts')->assertMissing('theme/logo.png');

    $this->delete(route('settings.video.logo.destroy'))->assertRedirect(route('settings.video'));
    expect(VideoThemeRow::current()->logo_path)->toBeNull();
    Storage::disk('artifacts')->assertMissing('theme/logo.svg');
});

it('queues one sample render at a time and shows it as pending', function (): void {
    Queue::fake();

    $this->post(route('settings.video.sample'))->assertRedirect(route('settings.video'));
    $this->post(route('settings.video.sample'));

    Queue::assertPushed(RenderThemeSampleJob::class, 1);
    $this->get(route('settings.video'))->assertInertia(fn (Assert $page) => $page->where('renderPending', true)->etc());

    Cache::forget(RenderThemeSampleJob::IN_FLIGHT_KEY);
    $this->post(route('settings.video.sample'));

    Queue::assertPushed(RenderThemeSampleJob::class, 2);
});

it('resets to the defaults', function (): void {
    VideoThemeRow::factory()->create(['id' => 1, 'theme' => ['colors' => ['accent' => '#112233']]]);

    $this->post(route('settings.video.reset'))->assertRedirect(route('settings.video'));

    expect(VideoThemeRow::current()->theme)->toBe(config('yak.video.theme'));
});

it('accepts a clean svg logo', function (): void {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" /></svg>';
    $payload = validVideoThemePayload(['logo' => UploadedFile::fake()->createWithContent('logo.svg', $svg)]);

    $this->put(route('settings.video.update'), $payload)->assertRedirect(route('settings.video'));

    expect(VideoThemeRow::current()->logo_path)->toBe('theme/logo.svg');
});

it('rejects an svg logo carrying a script payload', function (): void {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(document.domain)</script></svg>';
    $payload = validVideoThemePayload(['logo' => UploadedFile::fake()->createWithContent('logo.svg', $svg)]);

    $this->put(route('settings.video.update'), $payload)->assertSessionHasErrors(['logo']);

    expect(VideoThemeRow::current()->logo_path)->toBeNull();
});

it('rejects a malicious svg uploaded under a png filename', function (): void {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(document.domain)</script></svg>';
    $payload = validVideoThemePayload(['logo' => UploadedFile::fake()->createWithContent('logo.png', $svg)]);

    $this->put(route('settings.video.update'), $payload)->assertSessionHasErrors(['logo']);

    expect(VideoThemeRow::current()->logo_path)->toBeNull();
});

it('stores a benign svg uploaded under a png filename with an svg extension', function (): void {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" /></svg>';
    $payload = validVideoThemePayload(['logo' => UploadedFile::fake()->createWithContent('logo.png', $svg)]);

    $this->put(route('settings.video.update'), $payload)->assertRedirect(route('settings.video'));

    expect(VideoThemeRow::current()->logo_path)->toBe('theme/logo.svg');
});

it('reports whether voiceover is configured', function (): void {
    config()->set('yak.video.elevenlabs.api_key', null);
    $this->get(route('settings.video'))
        ->assertInertia(fn (Assert $page) => $page->where('theme.voiceoverEnabled', false)->etc());

    config()->set('yak.video.elevenlabs.api_key', 'sk-test');
    $this->get(route('settings.video'))
        ->assertInertia(fn (Assert $page) => $page->where('theme.voiceoverEnabled', true)->etc());
});

it('exposes a sample url once a sample exists', function (): void {
    Storage::disk('artifacts')->put('theme/sample.mp4', 'mp4-bytes');

    $this->get(route('settings.video'))
        ->assertInertia(fn (Assert $page) => $page->where('sample', route('video-theme.sample'))->etc());
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function validVideoThemePayload(array $overrides = []): array
{
    $colors = array_merge([
        'background' => '#f5f0e8',
        'surface' => '#3d4f5f',
        'ink' => '#1f2428',
        'muted' => '#4e5049',
        'accent' => '#c4744a',
        'done' => '#7a8c5e',
        'captionBg' => 'rgba(31,36,40,0.92)',
    ], $overrides['colors'] ?? []);

    $fonts = array_merge([
        'display' => 'Bricolage Grotesque',
        'body' => 'Instrument Sans',
        'mono' => 'JetBrains Mono',
    ], $overrides['fonts'] ?? []);

    $payload = ['colors' => $colors, 'fonts' => $fonts];

    if (array_key_exists('logo', $overrides)) {
        $payload['logo'] = $overrides['logo'];
    }

    return $payload;
}
