<?php

use App\Models\YakTask;
use App\Support\TaskContext;

afterEach(fn () => TaskContext::clear());

function contextTask(int $id): YakTask
{
    return (new YakTask)->forceFill(['id' => $id]);
}

it('holds the current task id until it is cleared', function () {
    TaskContext::set(contextTask(7));
    expect(TaskContext::currentTaskId())->toBe(7);

    TaskContext::clear();
    expect(TaskContext::currentTaskId())->toBeNull();

    TaskContext::set(contextTask(7));
    TaskContext::set(null);
    expect(TaskContext::currentTaskId())->toBeNull();
});

it('gives the previous context back after a callback, also one that throws', function () {
    TaskContext::set(contextTask(7));

    expect(TaskContext::run(contextTask(8), fn () => TaskContext::currentTaskId()))->toBe(8)
        ->and(TaskContext::currentTaskId())->toBe(7);

    expect(fn () => TaskContext::run(contextTask(9), fn () => throw new RuntimeException('boom')))->toThrow(RuntimeException::class)
        ->and(TaskContext::currentTaskId())->toBe(7);
});
