<?php

use App\Support\SecretRedactor;

it('redacts an sk-ant setup token', function () {
    expect(SecretRedactor::redact('sk-ant-oat01-abcdefghijklmnop'))->toBe('[redacted]');
});

it('redacts an sk-ant api key inside a sentence', function () {
    expect(SecretRedactor::redact('key sk-ant-api03-abcdefghijkl was used'))->toBe('key [redacted] was used');
});

it('redacts a yakph placeholder', function () {
    expect(SecretRedactor::redact('p=yakph-' . str_repeat('A', 43)))->toBe('p=[redacted]');
});

it('redacts a Bearer header value', function () {
    expect(SecretRedactor::redact('Authorization: Bearer abcdefghijklmnopqrstuvwxyz.123=='))->toBe('Authorization: [redacted]');
});

it('leaves ordinary text and short sk- strings untouched', function () {
    expect(SecretRedactor::redact('hello sk-short and Bearer abc'))->toBe('hello sk-short and Bearer abc');
});

it('redacts several secrets in one string', function () {
    $out = SecretRedactor::redact('a sk-ant-oat01-abcdefghijklmnop b yakph-' . str_repeat('B', 30));
    expect($out)->toBe('a [redacted] b [redacted]');
});

it('redactArray walks nested arrays and leaves non-strings', function () {
    $out = SecretRedactor::redactArray(['a' => ['b' => 'sk-ant-api03-abcdefghijkl'], 'n' => 5, 'f' => true, 'z' => null]);
    expect($out)->toBe(['a' => ['b' => '[redacted]'], 'n' => 5, 'f' => true, 'z' => null]);
});

it('redactExact replaces every exact secret and then the patterns', function () {
    expect(SecretRedactor::redactExact('token=hunter2secret and hunter2secret sk-ant-abcdefgh12345', ['hunter2secret']))
        ->toBe('token=[redacted] and [redacted] [redacted]');
});

it('redactExact ignores empty and short values and casts non-strings', function () {
    expect(SecretRedactor::redactExact('abc 12345 xyz', ['', 'abc', 12345]))->toBe('abc [redacted] xyz');
});

it('redactExact replaces longer values before shorter ones they contain', function () {
    expect(SecretRedactor::redactExact('value abcd1234', ['abcd', 'abcd1234']))->toBe('value [redacted]');
});

it('redactSecret removes a secret in every form a server repeats it in', function () {
    $secret = 'ab/cd+é"\\9z';
    $text = implode(' | ', [
        $secret, rawurlencode($secret), urlencode($secret), strtolower(rawurlencode($secret)),
        json_encode($secret), json_encode($secret, JSON_UNESCAPED_SLASHES), json_encode($secret, JSON_UNESCAPED_UNICODE),
    ]);

    $redacted = SecretRedactor::redactSecret("start {$text} end", $secret);

    foreach (SecretRedactor::forms($secret) as $form) {
        expect($redacted)->not->toContain($form);
    }
    expect($redacted)->toStartWith('start [redacted]')->toEndWith('"[redacted]" end');
});

it('redactSecret leaves a secret of fewer than 4 characters alone', function () {
    expect(SecretRedactor::redactSecret('abc a/b', 'a/b'))->toBe('abc a/b')
        ->and(SecretRedactor::forms('a/b'))->toBe([]);
});

it('forms cover the HTML escaped form and JSON hex escapes in either case', function () {
    $forms = SecretRedactor::forms("a<b>&'\"c");

    expect($forms)->toContain('a&lt;b&gt;&amp;&#039;&quot;c')
        ->toContain('a\\u003cb\\u003e\\u0026\\u0027\\u0022c')
        ->toContain('a\\u003Cb\\u003E\\u0026\\u0027\\u0022c');
});
