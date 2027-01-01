<?php

use App\Exceptions\StackRuleViolation;
use App\Services\Plans\ThreadPlans;

$part = fn (string $key, string ...$mergeAfter): array => ['key' => $key, 'merge_after' => array_values($mergeAfter)];

it('puts a part after every part it waits for and keeps the written order otherwise', function (array $parts, array $order) {
    expect(ThreadPlans::mergeOrder($parts))->toBe($order);
})->with([
    'no rules' => [[$part('b'), $part('a'), $part('c')], ['b', 'a', 'c']],
    'a chain written backwards' => [[$part('c', 'b'), $part('b', 'a'), $part('a')], ['a', 'b', 'c']],
    'two waits' => [[$part('a', 'b', 'c'), $part('b'), $part('c')], ['b', 'c', 'a']],
    'a part that is not listed does not count' => [[$part('a', 'gone'), $part('b')], ['a', 'b']],
    'no parts' => [[], []],
]);

it('refuses a circle and names the parts that are in it', function () use ($part) {
    expect(fn () => ThreadPlans::mergeOrder([$part('free'), $part('a', 'b'), $part('b', 'a')]))
        ->toThrow(StackRuleViolation::class, 'The parts wait for each other in a circle: a, b. Change merge_after so that the order has a first part.');
});
