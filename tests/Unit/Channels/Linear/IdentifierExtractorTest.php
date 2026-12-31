<?php

use App\Channels\Linear\IdentifierExtractor;

it('reads the first ticket id of a text', function (?string $text, ?string $id): void {
    expect(IdentifierExtractor::firstFrom($text))->toBe($id);
})->with([
    'in a sentence' => ['Fixes GEO-1234.', 'GEO-1234'],
    'in a linear.app URL' => ['See https://linear.app/acme/issue/GEO-42/foo', 'GEO-42'],
    'no id' => ['No ticket here', null],
    'lowercase' => ['geo-1234', null],
    'no dash' => ['GEO1234', null],
    'empty' => ['', null],
    'no text' => [null, null],
]);
