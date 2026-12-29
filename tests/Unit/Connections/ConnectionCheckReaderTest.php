<?php

use App\Services\Connections\ConnectionCheckReader;

it('reads a number at a dotted path', function (string $text, string $path, ?float $expected) {
    expect((new ConnectionCheckReader)->number($text, $path))->toBe($expected);
})->with([
    'nested' => ['{"rows":[{"total":42.5}]}', 'rows.0.total', 42.5],
    'path with spaces around it' => ['{"total":7}', ' total ', 7.0],
    'string number with separators' => ['{"revenue":"1,234 567.5"}', 'revenue', 1234567.5],
    'whole text' => [' 17 ', '', 17.0],
    'too large for a number' => ['1e999', '', null],
    'missing path' => ['{"rows":[]}', 'rows.0.total', null],
    'not a number' => ['{"status":"ok"}', 'status', null],
    'not json' => ['Revenue is high', 'revenue', null],
    'list at path' => ['{"rows":[1,2]}', 'rows', null],
]);
