<?php

use App\Enums\TaskMode;
use App\Models\Repository;
use App\VisualCaptureDecision;

it('captures nothing for research or without a dev_url', function (TaskMode $mode, array $attributes) {
    expect(VisualCaptureDecision::determine($mode, new Repository($attributes), 'Fix the animated button'))->toBe('none');
})->with([
    'research' => [TaskMode::Research, ['dev_url' => 'http://localhost:8000']],
    'no dev_url' => [TaskMode::Fix, []],
    'empty dev_url' => [TaskMode::Fix, ['dev_url' => '']],
    'null dev_url' => [TaskMode::Fix, ['dev_url' => null]],
]);

it('records video for a description about movement, and takes screenshots otherwise', function (TaskMode $mode, string $description, string $expected) {
    expect(VisualCaptureDecision::determine($mode, new Repository(['dev_url' => 'http://localhost:8000']), $description))->toBe($expected);
})->with([
    ...array_map(
        fn (string $keyword): array => [TaskMode::Fix, "Fix the {$keyword} behavior", 'screenshots_video'],
        ['animation' => 'animation', 'transition' => 'transition', 'video' => 'video', 'scroll' => 'scroll', 'drag' => 'drag', 'carousel' => 'carousel', 'slider' => 'slider', 'loading' => 'loading', 'spinner' => 'spinner'],
    ),
    'any case' => [TaskMode::Fix, 'Fix the Spinner', 'screenshots_video'],
    'a UI word' => [TaskMode::Fix, 'Fix the button', 'screenshots'],
    'no UI word' => [TaskMode::Fix, 'Fix the database query performance', 'screenshots'],
    'setup' => [TaskMode::Setup, 'Set up the project', 'screenshots'],
]);
