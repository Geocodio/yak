<?php

use App\DataTransferObjects\YakToolCall;
use App\Models\Thread;
use App\Services\Threads\YakToolRouter;

it('update_steps replaces the list', function () {
    $thread = Thread::factory()->create(['steps' => [['title' => 'Old', 'state' => 'done']]]);

    $result = app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', 'update_steps', ['steps' => [
        ['title' => 'Read the code', 'state' => 'done'],
        ['title' => 'Write the export', 'state' => 'active'],
        ['title' => 'Test it', 'state' => 'pending'],
    ]]));

    expect($result->isError)->toBeFalse()
        ->and($thread->fresh()->steps)->toBe([
            ['title' => 'Read the code', 'state' => 'done'],
            ['title' => 'Write the export', 'state' => 'active'],
            ['title' => 'Test it', 'state' => 'pending'],
        ])
        ->and($thread->fresh()->page_revision)->toBe(1);
});

it('update_steps cuts the list at 30 and refuses a list that is not steps', function () {
    $thread = Thread::factory()->create();
    $many = array_map(fn (int $number): array => ['title' => "Step {$number}", 'state' => 'pending'], range(1, 40));

    app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', 'update_steps', ['steps' => $many]));
    expect($thread->fresh()->steps)->toHaveCount(30);

    $bad = app(YakToolRouter::class)->handle($thread, new YakToolCall('c2', 'update_steps', ['steps' => 'nope']));
    expect($bad->isError)->toBeTrue()->and($thread->fresh()->steps)->toHaveCount(30);
});
