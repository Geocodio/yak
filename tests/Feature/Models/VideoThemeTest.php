<?php

use App\Models\User;
use App\Models\VideoTheme;

it('creates the single row with the configured theme and returns that row afterwards', function () {
    $theme = VideoTheme::current();

    expect($theme->id)->toBe(1)
        ->and($theme->theme)->toBe(config('yak.video.theme'))
        ->and($theme->logo_path)->toBeNull();

    $theme->update(['theme' => ['colors' => ['accent' => '#112233']]]);

    expect(VideoTheme::current()->id)->toBe(1)
        ->and(VideoTheme::current()->theme)->toBe(['colors' => ['accent' => '#112233']])
        ->and(VideoTheme::count())->toBe(1);
});

it('tracks who last updated it', function () {
    $user = User::factory()->create();

    expect(VideoTheme::factory()->create(['updated_by' => $user->id])->updatedBy->is($user))->toBeTrue();
});
