<?php

use App\DataTransferObjects\DeepReviewPlan;
use App\Services\ReviewFindings\ReferencedLines;

it('hashes the referenced lines, ignoring line endings and trailing whitespace', function () {
    $file = "one\ntwo  \nthree\r\nfour\n";

    expect(ReferencedLines::hash($file, 2, 3))->toBe(ReferencedLines::hash("one\r\ntwo\nthree\nfour", 2, 3))
        ->and(ReferencedLines::hash($file, 2, 3))->not->toBe(ReferencedLines::hash($file, 2, 2))
        ->and(ReferencedLines::hash($file, 4))->toBe(ReferencedLines::hash("x\nx\nx\nfour", 4));
});

it('keeps a plan through its stored form and loads an old one', function () {
    $plan = new DeepReviewPlan(true, [['code' => 'large_change', 'text' => 'the change is large']], true,
        [['name' => 'logic', 'model' => 'fable', 'runs' => 1, 'file_orders' => [['a.php']]]],
        [['name' => 'data', 'model' => 'opus']], 'Money logic.', '', 12);

    expect(DeepReviewPlan::fromArray($plan->toArray()))->toEqual($plan)
        ->and(DeepReviewPlan::fromArray(DeepReviewPlan::none('no_trigger', 5)->toArray()))->toEqual(DeepReviewPlan::none('no_trigger', 5))
        ->and(DeepReviewPlan::none()->shouldRun)->toBeFalse();

    $old = DeepReviewPlan::fromArray(['should_run' => true, 'reasons' => [['code' => 'large_change', 'text' => 'the change is large (500 lines)']]]);

    expect($old)->fastPassReason->toBe('')->skipReason->toBe('')->changedLines->toBe(0)->isCritical->toBeFalse()->specialists->toBe([])
        ->and(DeepReviewPlan::fromArray([])->shouldRun)->toBeFalse();
});

it('tells no specialist that another one covers what it leaves out, and writes no em dash', function () {
    $views = dirname(__DIR__, 3) . '/resources/views/prompts';
    $specialists = glob("{$views}/review-deep/*/*.blade.php");
    $all = [...$specialists, "{$views}/tasks/review-deep.blade.php"];

    expect($all)->toHaveCount(10);

    foreach ($all as $file) {
        expect(str_contains(file_get_contents($file), '—'))->toBeFalse($file);
    }
    foreach ($specialists as $file) {
        expect(preg_match('/another specialist|other specialists/i', file_get_contents($file)))->toBe(0, $file);
    }
});
