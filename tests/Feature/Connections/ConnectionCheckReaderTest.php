<?php

use App\Services\Connections\ConnectionCheckReader;

it('reads a number at a dotted path', function (string $text, string $path, ?float $expected) {
    expect(app(ConnectionCheckReader::class)->number($text, $path))->toBe($expected);
})->with([
    'nested' => ['{"rows":[{"total":42.5}]}', 'rows.0.total', 42.5],
    'string number' => ['{"revenue":"1,234.5"}', 'revenue', 1234.5],
    'whole text' => [' 17 ', '', 17.0],
    'missing path' => ['{"rows":[]}', 'rows.0.total', null],
    'not a number' => ['{"status":"ok"}', 'status', null],
    'not json' => ['Revenue is high', 'revenue', null],
    'list at path' => ['{"rows":[1,2]}', 'rows', null],
]);
