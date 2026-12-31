<?php

use App\Models\User;
use App\Models\VideoTheme;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('artifacts');
});

it('serves the logo without a session, as an inert file', function (string $extension, string $type): void {
    Storage::disk('artifacts')->put("theme/logo.{$extension}", 'logo-bytes');
    VideoTheme::factory()->create(['id' => 1, 'logo_path' => "theme/logo.{$extension}"]);

    $response = $this->get(route('video-theme.logo'))
        ->assertOk()
        ->assertHeader('Content-Type', $type)
        ->assertHeader('Cache-Control', 'max-age=300, public')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox")
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Disposition', "inline; filename=\"logo.{$extension}\"");

    expect($response->streamedContent())->toBe('logo-bytes');
})->with([
    ['png', 'image/png'],
    ['svg', 'image/svg+xml'],
]);

it('answers 404 without a logo', function (): void {
    $this->get(route('video-theme.logo'))->assertNotFound();

    $theme = VideoTheme::factory()->create(['id' => 1, 'logo_path' => null]);
    $this->get(route('video-theme.logo'))->assertNotFound();

    $theme->update(['logo_path' => 'theme/gone.png']);
    $this->get(route('video-theme.logo'))->assertNotFound();
});

it('serves the sample video to signed-in people only', function (): void {
    $this->get(route('video-theme.sample'))->assertRedirect(route('login'));

    $this->actingAs(User::factory()->create());
    $this->get(route('video-theme.sample'))->assertNotFound();

    Storage::disk('artifacts')->put('theme/sample.mp4', 'mp4-bytes');
    $response = $this->get(route('video-theme.sample'))->assertOk()->assertHeader('Content-Type', 'video/mp4');

    expect($response->streamedContent())->toBe('mp4-bytes');
});
