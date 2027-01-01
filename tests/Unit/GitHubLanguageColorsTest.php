<?php

use App\Support\GitHubLanguageColors;

it('gives the hex of a language in any case, and neutral gray for none it knows', function (?string $language, string $hex) {
    expect(GitHubLanguageColors::hexFor($language))->toBe($hex);
})->with([
    ['PHP', '#4F5D95'],
    ['Ruby', '#701516'],
    ['TypeScript', '#3178c6'],
    ['javascript', '#f1e05a'],
    ['JAVASCRIPT', '#f1e05a'],
    ['SomeObscureLang', '#9ca3af'],
    [null, '#9ca3af'],
    ['', '#9ca3af'],
]);
