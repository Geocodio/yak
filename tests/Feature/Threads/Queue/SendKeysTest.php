<?php

use App\Services\Threads\SendKeys;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('runs the action once per key and gives a repeat the stored answer, also a week later', function () {
    $runs = 0;
    $action = function () use (&$runs): array {
        return ['run' => ++$runs];
    };
    $keys = app(SendKeys::class);

    expect($keys->once('queue-rewrite-a', $action))->toBe(['run' => 1]);

    $this->travel(7)->days();

    expect($keys->once('queue-rewrite-a', $action))->toBe(['run' => 1])
        ->and($keys->once('queue-rewrite-b', $action))->toBe(['run' => 2]);
});

it('stores nothing for an action that failed, so a repeat runs it again', function () {
    $keys = app(SendKeys::class);

    expect(fn () => $keys->once('queue-rewrite-a', fn (): array => throw new RuntimeException('failed')))->toThrow(RuntimeException::class)
        ->and($keys->once('queue-rewrite-a', fn (): array => ['ok' => true]))->toBe(['ok' => true]);
});

it('holds off a repeat that arrives while the first request still runs, also a slow one', function (?array $whileBusy) {
    $repeat = null;
    $runs = 0;

    app(SendKeys::class)->once('queue-rewrite-a', function () use (&$repeat, &$runs, $whileBusy): array {
        $runs++;
        $this->travel(170)->seconds();

        try {
            $repeat = app(SendKeys::class)->once('queue-rewrite-a', function () use (&$runs): array {
                return ['run' => ++$runs];
            }, fn (): ?array => $whileBusy);
        } catch (HttpException $busy) {
            $repeat = [$busy->getStatusCode(), $busy->getMessage()];
        }

        return ['ok' => true];
    });

    expect($runs)->toBe(1)
        ->and($repeat)->toBe($whileBusy ?? [503, 'Yak is still handling this request. Try again in a moment.'])
        ->and(Cache::lock('queue-rewrite-a:lock', 1)->get())->toBeTrue();
})->with([
    'the outcome is not known yet' => [null],
    'the outcome can be told' => [['status' => 'accepted']],
]);
