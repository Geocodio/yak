<?php

use App\YakPromptBuilder;

it('teaches the current capture flow, names no old command and keeps the rebuild rule', function () {
    $prompt = YakPromptBuilder::recordWalkthroughPrompt();

    expect($prompt)->toContain('script.json', 'yak-browser script', '--review', 'yak-browser shoot', 'yak-browser assets check', 'Visual capture:', 'rebuild the frontend assets', 'package.json');

    foreach (['record start', 'yak-browser plan', 'yak-browser chapter', 'yak-browser narrate', 'yak-browser callout', 'yak-browser emphasize', 'yak-browser fastforward', 'storyboard.json'] as $old) {
        expect($prompt)->not->toContain($old);
    }
});
