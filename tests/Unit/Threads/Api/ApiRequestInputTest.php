<?php

use App\DataTransferObjects\ApiRequestInput;
use App\Exceptions\ApiRequestRefused;

function apiInput(array $overrides = []): ApiRequestInput
{
    return ApiRequestInput::fromArray([...['method' => 'GET', 'path' => '/v2/x'], ...$overrides]);
}

function row(string $name, string $value = '', bool $isOn = true): array
{
    return ['name' => $name, 'value' => $value, 'isOn' => $isOn];
}

it('refuses a path that is not a plain path', function (mixed $path, string $sentence) {
    expect(fn () => apiInput(['path' => $path]))->toThrow(ApiRequestRefused::class, $sentence);
})->with([
    'empty' => ['', 'must start with one /'],
    'no slash' => ['v2/x', 'must start with one /'],
    'host' => ['//host/x', 'must start with one /'],
    'scheme' => ['http://host/x', 'must start with one /'],
    'backslash' => ['/\\host', 'backslash'],
    'fragment' => ['/a#b', '#'],
    'line break' => ["/a\r\nHost: x", 'control characters'],
    'null byte' => ["/a\0b", 'control characters'],
    'tab' => ["/a\tb", 'control characters'],
    'delete' => ["/a\x7fb", 'control characters'],
    'trailing newline' => ["/a\n", 'control characters'],
    'array' => [[['/a']], 'The path must be text'],
    'null' => [null, 'The path must be text'],
    'invalid UTF-8' => ["/a\xff", 'not valid UTF-8'],
    'too long' => ['/' . str_repeat('a', 2048), '2,048'],
    'huge' => ['/' . str_repeat('a', 70000), '64 KB'],
    'placeholder' => ['/v2/{id}', 'Fill in id.'],
]);

it('keeps every path on the loopback host', function (string $path) {
    $url = apiInput(['path' => $path])->url(8080);

    expect(parse_url($url))->toMatchArray(['host' => '127.0.0.1', 'port' => 8080])
        ->and(parse_url($url))->not->toHaveKey('user');
})->with(['/@evil.test/x', '/:80@evil', '/..//', '/%2f%2fhost', '/a b', '/a@b?x=@y']);

it('leaves dot segments as typed', function () {
    expect(apiInput(['path' => '/a/../b/./c'])->path)->toBe('/a/../b/./c');
});

it('encodes what a path cannot hold and keeps percent signs', function () {
    expect(apiInput(['path' => '/v2/Main St/é/%20/a{b'])->path)->toBe('/v2/Main%20St/%C3%A9/%20/a%7Bb');
});

it('moves query parameters into the list in order, before the separate ones', function () {
    $input = apiInput(['path' => '/v2/x?limit=5&limit=6&a.b=1&c d=%2B+x&&e', 'parameters' => [row('z', '9')]]);

    expect($input->path)->toBe('/v2/x')
        ->and($input->parameters)->toBe([
            row('limit', '5'), row('limit', '6'), row('a.b', '1'), row('c d', '+ x'), row('e', ''), row('z', '9'),
        ]);
});

it('fills a placeholder from a parameter and keeps it out of the query', function () {
    $input = apiInput(['path' => '/v2/{id}/x', 'parameters' => [row('id', 'a/b'), row('q', '1')]]);

    expect($input->path)->toBe('/v2/{id}/x')
        ->and($input->url(1))->toBe('http://127.0.0.1:1/v2/a%2Fb/x?q=1');
});

it('names the first empty placeholder', function (array $parameters) {
    expect(fn () => apiInput(['path' => '/{a}/{id}', 'parameters' => [row('a', '1'), ...$parameters]]))
        ->toThrow(ApiRequestRefused::class, 'Fill in id.');
})->with(['no row' => [[]], 'off row' => [[row('id', '1', false)]], 'empty row' => [[row('id', '')]]]);

it('encodes a lone brace', function () {
    expect(apiInput(['path' => '/a{/b}/{}'])->path)->toBe('/a%7B/b%7D/%7B%7D');
});

it('refuses a header name or value that cannot be sent', function (string $name, string $value, string $sentence) {
    expect(fn () => apiInput(['headers' => [row($name, $value)]]))->toThrow(ApiRequestRefused::class, $sentence);
})->with([
    'Host' => ['Host', 'x', 'set by Yak'],
    'content-length' => ['content-length', '1', 'set by Yak'],
    'Transfer-Encoding' => ['Transfer-Encoding', 'x', 'set by Yak'],
    'CONNECTION' => ['CONNECTION', 'x', 'set by Yak'],
    'name line break' => ["X-A\r\nB", 'x', 'control characters'],
    'name trailing newline' => ["X-A\n", 'x', 'control characters'],
    'name space' => ['X A', 'x', 'name can only hold'],
    'name tab' => ["X\tA", 'x', 'control characters'],
    'name colon' => ['X:A', 'x', 'name can only hold'],
    'name non-ASCII' => ['X-é', 'x', 'name can only hold'],
    'value line break' => ['X-A', "a\r\nb", 'line breaks'],
    'value newline' => ['X-A', "a\nb", 'line breaks'],
    'value null' => ['X-A', "a\0b", 'null bytes'],
    'empty name' => ['', 'x', 'needs a name'],
]);

it('lets a refused header that is off be stored', function () {
    $input = apiInput(['headers' => [row('Host', 'x', false), row('', '', false)]]);

    expect($input->headers)->toHaveCount(2)
        ->and($input->headers[0]['isOn'])->toBeFalse();
});

it('refuses control characters in a header that is off', function (string $name, string $value) {
    expect(fn () => apiInput(['headers' => [row($name, $value, false)]]))->toThrow(ApiRequestRefused::class, 'control characters');
})->with([
    'name line break' => ["X\r\nY", ''],
    'value line break' => ['X', "a\r\nb"],
    'value null' => ['X', "a\0b"],
    'value delete' => ['X', "a\x7fb"],
]);

it('allows a tab in a header value', function () {
    expect(apiInput(['headers' => [row('X-A', "a\tb")]])->headers[0]['value'])->toBe("a\tb");
});

it('drops an empty query piece', function (string $query) {
    expect(apiInput(['path' => '/a?' . $query])->parameters)->toBe([row('k', '1')]);
})->with(['=5&k=1', '&=&k=1', 'k=1&=']);

it('numbers rows in the merged list', function () {
    expect(fn () => apiInput(['path' => '/a?x=1', 'parameters' => [row('')]]))->toThrow(ApiRequestRefused::class, 'Parameter 2 needs a name');
});

it('refuses a method outside the list and a missing one', function (mixed $method) {
    expect(fn () => ApiRequestInput::fromArray(['method' => $method, 'path' => '/a']))->toThrow(ApiRequestRefused::class, 'The method must be GET, POST, PUT, PATCH or DELETE.');
})->with(['TRACE', 'OPTIONS', '', null, [['GET']], 5]);

it('accepts a method in any case', function () {
    expect(apiInput(['method' => 'post'])->method)->toBe('POST');
});

it('refuses what is too big', function (array $data, string $sentence) {
    expect(fn () => apiInput($data))->toThrow(ApiRequestRefused::class, $sentence);
})->with([
    '51 parameters' => [['parameters' => array_map(fn ($i) => row("p{$i}"), range(1, 51))], '50 parameters'],
    '51 headers' => [['headers' => array_map(fn ($i) => row("X-{$i}"), range(1, 51))], '50 headers'],
    '50 plus one from the path' => [['path' => '/x?a=1', 'parameters' => array_map(fn ($i) => row("p{$i}"), range(1, 50))], '50 parameters'],
    '1 MB body plus a byte' => [['method' => 'POST', 'body' => str_repeat('a', 1048577)], '1 MB'],
    'long name' => [['parameters' => [row(str_repeat('a', 201))]], '200 characters'],
    'long value' => [['parameters' => [row('a', str_repeat('a', 8193))]], '8 KB'],
    'long off value' => [['headers' => [row('X-A', str_repeat('a', 8193), false)]], '8 KB'],
    'long key label' => [['keyLabel' => str_repeat('a', 101)], '100 characters'],
    'URL over 64 KB' => [['parameters' => array_map(fn ($i) => row("p{$i}", str_repeat('é', 4096)), range(1, 50))], '64 KB'],
]);

it('accepts the limits exactly', function () {
    $input = apiInput([
        'method' => 'POST',
        'body' => str_repeat('a', 1048576),
        'parameters' => [row(str_repeat('a', 200), str_repeat('a', 8192))],
        'keyLabel' => str_repeat('a', 100),
    ]);

    expect($input->isChanging())->toBeTrue();
});

it('turns wrong types into sentences, never a TypeError', function (array $data) {
    expect(fn () => apiInput($data))->toThrow(ApiRequestRefused::class);
})->with([
    'parameters not a list' => [['parameters' => 'x']],
    'row not an array' => [['parameters' => ['x']]],
    'name missing' => [['parameters' => [['value' => 'x']]]],
    'name array' => [['parameters' => [['name' => ['a'], 'value' => 'x']]]],
    'value array' => [['parameters' => [['name' => 'a', 'value' => ['x']]]]],
    'isOn text' => [['parameters' => [['name' => 'a', 'value' => '', 'isOn' => 'maybe']]]],
    'headers not a list' => [['headers' => 5]],
    'body array' => [['body' => ['x']]],
    'key label array' => [['keyLabel' => ['x']]],
    'invalid UTF-8 value' => [['parameters' => [row('a', "\xff")]]],
    'invalid UTF-8 off name' => [['parameters' => [row("\xff", '', false)]]],
    'invalid UTF-8 body' => [['body' => "\xff"]],
    'invalid UTF-8 key label' => [['keyLabel' => "\xff"]],
    'invalid UTF-8 after decoding the query' => [['path' => '/a?x=%FF']],
]);

it('casts numbers and booleans and defaults a missing isOn to on', function () {
    $input = apiInput(['parameters' => [['name' => 'a', 'value' => 5], ['name' => 'b', 'value' => true], ['name' => 7, 'value' => 1.5], ['name' => 'n', 'value' => null]], 'body' => null]);

    expect($input->parameters)->toBe([row('a', '5'), row('b', 'true'), row('7', '1.5'), row('n', '')])
        ->and($input->body)->toBe('')
        ->and(apiInput()->parameters)->toBe([]);
});

it('builds the URL with encoded parameters in order and without the ones that are off', function () {
    $input = apiInput(['path' => '/v2/geocode', 'parameters' => [
        row('q', '1600 Main St'), row('fields[]', 'a'), row('fields[]', 'b'), row('skip', 'x', false), row('empty'),
    ]]);

    expect($input->url(8080))->toBe('http://127.0.0.1:8080/v2/geocode?q=1600%20Main%20St&fields%5B%5D=a&fields%5B%5D=b&empty=')
        ->and($input->url(1, ['name' => 'api_key', 'value' => 'a b']))->toEndWith('&empty=&api_key=a%20b')
        ->and(apiInput()->url(1, ['name' => 'k', 'value' => 'v']))->toBe('http://127.0.0.1:1/v2/x?k=v');
});

it('flags changing methods', function (string $method, bool $isChanging) {
    expect(apiInput(['method' => $method])->isChanging())->toBe($isChanging);
})->with([['GET', false], ['POST', true], ['PUT', true], ['PATCH', true], ['DELETE', true]]);

it('treats an empty key label as no key and survives a round trip', function () {
    $input = apiInput([
        'method' => 'PUT', 'path' => '/a b/{id}?x=1', 'keyLabel' => '',
        'parameters' => [row('id', '5'), row('o', 'v', false)], 'headers' => [row('X-A', 'b')], 'body' => '{"a":1}',
    ]);

    expect($input->keyLabel)->toBeNull()
        ->and(ApiRequestInput::fromArray($input->toArray()))->toEqual($input)
        ->and(ApiRequestInput::fromArray($input->toArray())->toArray())->toBe($input->toArray());
});
