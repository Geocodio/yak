<?php

use App\Support\RepositoryMention;

it('reads the repository in front of a request, and knows whether the text opens with it', function (string $text, ?string $name, bool $isLeading, string $rest) {
    $mention = RepositoryMention::inText($text);

    expect($mention?->name)->toBe($name)
        ->and($mention?->isLeading ?? false)->toBe($isLeading)
        ->and(RepositoryMention::strip($text))->toBe($rest);
})->with([
    'a name' => ['in my-cli: fix it', 'my-cli', true, 'fix it'],
    'an owner and a dot' => ['In acme/geocod.io: fix it', 'acme/geocod.io', true, 'fix it'],
    'after research' => ['research: in my-cli: why?', 'my-cli', true, 'research: why?'],
    'inside a sentence' => ['the total is wrong in checkout: it shows 0', 'checkout', false, 'the total is wrong in checkout: it shows 0'],
    'a link' => ['in https://example.com the total is wrong', null, false, 'in https://example.com the total is wrong'],
    'none' => ['fix it', null, false, 'fix it'],
]);

it('reads the repository after repo:', function (string $text, ?string $name, bool $isLeading) {
    $mention = RepositoryMention::repoLine($text);

    expect($mention?->name)->toBe($name)->and($mention?->isLeading ?? false)->toBe($isLeading);
})->with([
    'a line of its own' => ["The login is broken.\n\nrepo: acme/api", 'acme/api', true],
    'a list item' => ['- Repo: my-cli', 'my-cli', true],
    'a dot in the name' => ['repo: acme/geocod.io', 'acme/geocod.io', true],
    'a line after a sentence with the word' => ["The bug is in our repo: see below.\nRepo: acme/api", 'acme/api', true],
    'the end of a sentence' => ['Broken. repo: acme/api.', 'acme/api', false],
    'a link' => ['Repo: https://github.com/acme/api', 'acme/api', true],
    'a link to a pull request' => ['repo: <https://github.com/acme/api/pull/7>', 'acme/api', true],
    'a clone address' => ['repo: https://github.com/acme/geocod.io.git', 'acme/geocod.io', true],
    'a Markdown link' => ['repo: [acme/api](https://github.com/acme/api)', 'acme/api', true],
    'code' => ['**Repo:** `acme/api`', 'acme/api', true],
    'another site' => ['repo: https://example.com/acme/api', null, false],
    'a word on the next line' => ["repo:\nThe login is broken", null, false],
]);
