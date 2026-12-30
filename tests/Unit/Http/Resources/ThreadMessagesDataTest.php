<?php

use App\Http\Resources\ThreadMessagesData;

it('takes the initials from the first and the last word of a name', function (?string $name, string $initials): void {
    expect(ThreadMessagesData::initials($name))->toBe($initials);
})->with([
    'two words' => ['ada lovelace', 'AL'],
    'three words' => ['Ada King Lovelace', 'AL'],
    'one word' => [' grace ', 'G'],
    'accented letter' => ['Émile Zola', 'ÉZ'],
    'blank' => ['  ', '?'],
    'none' => [null, '?'],
]);

it('names the author by the first known name, else Yak, and marks no channel without a task', function (array $names, string $name, string $initials): void {
    expect(ThreadMessagesData::author(null, ...$names))->toBe([
        'authorName' => $name, 'authorInitials' => $initials, 'via' => null, 'isReply' => false,
    ]);
})->with([
    'second name' => [[null, 'Grace Hopper', 'Ada Lovelace'], 'Grace Hopper', 'GH'],
    'none known' => [[null, ''], 'Yak', 'Y'],
]);
