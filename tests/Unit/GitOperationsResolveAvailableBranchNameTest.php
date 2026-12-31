<?php

use App\GitOperations;

it('takes the first name that is free on the remote and asks no more than needed', function (array $taken, string $expected, int $asked) {
    $calls = [];

    $name = GitOperations::resolveAvailableBranchName('yak/abc', function (string $candidate) use (&$calls, $taken) {
        $calls[] = $candidate;

        return in_array($candidate, $taken, true);
    });

    expect($name)->toBe($expected)
        ->and($calls)->toHaveCount($asked)
        ->and($calls[0])->toBe('yak/abc');
})->with([
    'the base name is free' => [[], 'yak/abc', 1],
    'the base name is taken' => [['yak/abc'], 'yak/abc-2', 2],
    'several suffixes are taken' => [['yak/abc', 'yak/abc-2', 'yak/abc-3'], 'yak/abc-4', 4],
    'a -1 name does not move the count' => [['yak/abc', 'yak/abc-1'], 'yak/abc-2', 2],
    'the first gap wins' => [['yak/abc', 'yak/abc-2', 'yak/abc-4'], 'yak/abc-3', 3],
]);

it('tries the given number of names and then throws', function () {
    $calls = [];

    expect(function () use (&$calls) {
        GitOperations::resolveAvailableBranchName('yak/stuck', function (string $candidate) use (&$calls) {
            $calls[] = $candidate;

            return true;
        }, maxAttempts: 3);
    })->toThrow(RuntimeException::class, "Unable to find an available branch name for 'yak/stuck'")
        ->and($calls)->toBe(['yak/stuck', 'yak/stuck-2', 'yak/stuck-3']);
});
