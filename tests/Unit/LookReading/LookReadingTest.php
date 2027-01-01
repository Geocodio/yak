<?php

use App\DataTransferObjects\Look;

it('reads each field on its own and falls back for the ones it does not know', function (mixed $stored, array $expected): void {
    expect(Look::read($stored)->toArray())->toBe($expected);
})->with([
    'nothing stored' => [null, ['theme' => 'yak', 'font' => 'plex', 'mode' => 'system']],
    'not a document' => ['forest', ['theme' => 'yak', 'font' => 'plex', 'mode' => 'system']],
    'one unknown value' => [['version' => 1, 'theme' => 'own:7', 'font' => 'inter', 'mode' => 'dark'], ['theme' => 'yak', 'font' => 'inter', 'mode' => 'dark']],
    'values of the wrong type' => [['version' => 'one', 'theme' => ['forest'], 'font' => 4, 'mode' => 'light'], ['theme' => 'yak', 'font' => 'plex', 'mode' => 'light']],
    'a higher version' => [['version' => 2, 'theme' => 'forest', 'font' => 'inter', 'mode' => 'dark'], ['theme' => 'yak', 'font' => 'plex', 'mode' => 'system']],
]);
