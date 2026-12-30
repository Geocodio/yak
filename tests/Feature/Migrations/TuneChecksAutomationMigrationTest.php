<?php

use App\Enums\BuiltInAutomation;
use App\Services\Automations\BuiltInAutomations;
use Illuminate\Support\Facades\DB;

it('gives the old defaults of the tuning automation their new words and keeps words a team changed', function (): void {
    app(BuiltInAutomations::class)->ensureRows();
    $row = fn () => DB::table('automations')->where('built_in', BuiltInAutomation::TunePrReviews->value);
    $migration = require database_path('migrations/2027_02_01_000001_rename_the_tune_checks_automation.php');

    $row()->update(['name' => 'Tune PR reviews', 'prompt' => "Read the last four weeks of ratings, won't-fix answers, withdrawn findings and the issues that a review missed. Suggest changes to the review prompts, the deep review settings and the path filters, with the evidence for each."]);
    $migration->up();

    expect($row()->value('name'))->toBe(BuiltInAutomation::TunePrReviews->label())
        ->and($row()->value('prompt'))->toBe(BuiltInAutomation::TunePrReviews->defaultPrompt());

    $row()->update(['name' => 'Our tuning', 'prompt' => 'Our words.']);
    $migration->up();

    expect($row()->value('name'))->toBe('Our tuning')->and($row()->value('prompt'))->toBe('Our words.');
});
