<?php

use Illuminate\Cache\RateLimiter;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Once;

/**
 * Runs many cases in one test, so the app starts once. Each case begins like a new test: an empty database, no fakes or
 * mocks of an earlier case, the same config and the clock at its start. A failure names its case.
 *
 * @param  array<string, array{0: Closure, 1?: array<int|string, list<mixed>>}>  $cases  name => [check, rows of arguments]
 */
function builtInsAreaCases(object $test, array $cases, ?Closure $setUp = null): void
{
    $container = fn (): array => [$this->bindings, $this->instances];
    [$bindings, $instances] = $container->call(app());
    $config = config()->all();
    $isFirst = true;

    foreach ($cases as $name => $case) {
        foreach ($case[1] ?? [[]] as $row => $arguments) {
            if (! $isFirst) {
                DB::rollBack();
                DB::beginTransaction();
                Once::flush();

                (function () use ($bindings, $instances): void {
                    $this->bindings = $bindings;
                    $this->instances = $instances;
                })->call(Container::getInstance());

                // A new cache: the old one still holds the locks of unique jobs, which flush() keeps.
                foreach (['cache', 'cache.store', RateLimiter::class] as $abstract) {
                    app()->forgetInstance($abstract);
                }
                Facade::clearResolvedInstances();

                (function (): void {
                    $this->stubCallbacks = collect();
                    $this->recorded = [];
                })->call(Http::getFacadeRoot());

                config()->set($config);
                auth()->forgetGuards();
                session()->flush();
                $test->flushHeaders();
                freezeTestClock();
            }

            $isFirst = false;

            try {
                if ($setUp !== null) {
                    $setUp();
                }

                $case[0](...$arguments);
            } catch (Throwable $exception) {
                throw new RuntimeException("Case \"{$name}\", row \"{$row}\": {$exception->getMessage()}", previous: $exception);
            }
        }
    }
}
