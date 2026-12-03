<?php

use App\Services\ReviewGraphics\ReviewBodyParts;
use App\Services\ReviewGraphics\ReviewItem;

it('joins the parts that are not empty with a blank line', function () {
    expect((new ReviewBodyParts('Before.', '**Verdict.**', '| table |', 'After.'))->text())->toBe("Before.\n\n**Verdict.**\n\n| table |\n\nAfter.")
        ->and((new ReviewBodyParts('', '**Verdict.**', '', 'After.'))->text())->toBe("**Verdict.**\n\nAfter.")
        ->and((new ReviewBodyParts('', '', '', 'After.'))->text())->toBe('After.');
});

it('composes the body with another verdict block, table and block after the table', function () {
    $parts = new ReviewBodyParts('Before.', '**Verdict.**', '| text table |', 'After.');

    expect($parts->with('<picture>card</picture>', '| pill table |', 'maps'))->toBe("Before.\n\n<picture>card</picture>\n\n| pill table |\n\nmaps\n\nAfter.")
        ->and($parts->with('**Verdict.**', ''))->toBe("Before.\n\n**Verdict.**\n\nAfter.");
});

it('round-trips through an array', function () {
    $parts = new ReviewBodyParts('Before.', '**Verdict.**', '| table |', 'After.');

    expect($parts->toArray())->toBe(['before' => 'Before.', 'verdict' => '**Verdict.**', 'table' => '| table |', 'after' => 'After.'])
        ->and(ReviewBodyParts::fromArray($parts->toArray()))->toEqual($parts)
        ->and(ReviewBodyParts::fromArray([])->text())->toBe('');
});

it('maps a severity to the kind of an item', function (string $severity, string $kind) {
    expect(ReviewItem::kindFor($severity))->toBe($kind);
})->with([
    'must fix' => ['must_fix', 'blocks'],
    'should fix' => ['should_fix', 'should_fix'],
    'consider' => ['consider', 'nit'],
]);
