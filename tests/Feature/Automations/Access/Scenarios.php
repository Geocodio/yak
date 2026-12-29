<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Runs each scenario on the data that the test set up, and takes back what the scenario changed. One app start then
 * serves many scenarios.
 *
 * @param  array<string, Closure>  $scenarios
 * @param  list<Model>  $shared  models of the setup, which are read again after each scenario
 */
function accessAreaScenarios(array $scenarios, array $shared = [], ?Closure $reset = null): void
{
    foreach ($scenarios as $name => $scenario) {
        DB::beginTransaction();
        Queue::fake();

        try {
            $reset === null || $reset();
            $scenario();
        } catch (Throwable $exception) {
            fwrite(STDERR, "\nFailed scenario: {$name}\n");

            throw $exception;
        } finally {
            DB::rollBack();
            freezeTestClock();
            Cache::flush();
            app()->forgetScopedInstances();
            app('auth')->forgetGuards();
            test()->flushSession();

            foreach ($shared as $model) {
                $model->setRelations([])->refresh();
            }
        }
    }
}

/**
 * One scenario for each row, for a check that differs only in its values.
 *
 * @param  array<array-key, mixed>  $rows
 * @return array<string, Closure>
 */
function accessAreaRows(string $name, array $rows, Closure $check): array
{
    $scenarios = [];

    foreach ($rows as $case => $row) {
        $arguments = is_array($row) ? array_values($row) : [$row];
        $scenarios["{$name}: {$case}"] = fn () => $check(...$arguments);
    }

    return $scenarios;
}
