<?php

use App\Http\Requests\Api\App\BroadcastAuthRequest;
use App\Http\Requests\Api\App\Push\StorePushTokenRequest;
use App\Http\Requests\Api\App\Push\UpdateLiveActivitiesRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;

/**
 * The fields the rules of a request refuse, without the app.
 *
 * @param  class-string<FormRequest>  $request
 * @param  array<string, mixed>  $body
 * @return list<string>
 */
function refusedFields(string $request, array $body): array
{
    $validator = (new Factory(new Translator(new ArrayLoader, 'en')))->make($body, (new $request)->rules());

    return $validator->errors()->keys();
}

it('refuses a push token or environment that does not fit', function (array $body, array $refused) {
    expect(refusedFields(StorePushTokenRequest::class, $body))->toBe($refused);
})->with([
    'shortest' => [['token' => str_repeat('a', 64), 'environment' => 'production'], []],
    'longest, upper case' => [['token' => str_repeat('A', 200), 'environment' => 'sandbox'], []],
    '63 characters' => [['token' => str_repeat('a', 63), 'environment' => 'production'], ['token']],
    '201 characters' => [['token' => str_repeat('a', 201), 'environment' => 'production'], ['token']],
    'not hex' => [['token' => str_repeat('zz', 32), 'environment' => 'production'], ['token']],
    'no environment' => [['token' => str_repeat('ab', 32)], ['environment']],
    'unknown environment' => [['token' => str_repeat('ab', 32), 'environment' => 'staging'], ['environment']],
]);

it('refuses a list of Live Activity threads that does not fit', function (array $body, bool $isAccepted) {
    expect(refusedFields(UpdateLiveActivitiesRequest::class, $body) === [])->toBe($isAccepted);
})->with([
    'empty' => [['threads' => []], true],
    'ten ids' => [['threads' => array_map(fn (int $number): string => "abcdef{$number}", range(10, 19))], true],
    'eleven ids' => [['threads' => array_map(fn (int $number): string => "abcdef{$number}", range(10, 20))], false],
    'an id with i' => [['threads' => ['abcdefgi']], false],
    'nine characters' => [['threads' => ['abcdefghj']], false],
    'a duplicate' => [['threads' => ['abcdefgh', 'abcdefgh']], false],
    'missing' => [[], false],
    'not a list' => [['threads' => 'abcdefgh'], false],
]);

it('signs only well formed sockets and channels', function (array $body, array $refused) {
    expect(refusedFields(BroadcastAuthRequest::class, $body + ['socket_id' => '1234.5678', 'channel_name' => 'private-thread.abcd1234']))->toBe($refused);
})->with([
    'a thread channel' => [[], []],
    'a desktop channel' => [['channel_name' => 'private-desktop.7'], []],
    'bad socket' => [['socket_id' => 'abc'], ['socket_id']],
    'other channel' => [['channel_name' => 'private-App.User.1'], ['channel_name']],
    'letters in a desktop id' => [['channel_name' => 'private-desktop.abc'], ['channel_name']],
    'leading zero' => [['channel_name' => 'private-desktop.007'], ['channel_name']],
    'long channel' => [['channel_name' => 'private-thread.' . str_repeat('a', 186)], ['channel_name']],
]);
