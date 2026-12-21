<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Models\Thread;
use App\Services\Automations\AutomationToolRouter;
use App\Services\Automations\Tools\AutomationInventoryHandler;
use App\Services\Automations\Tools\FinishRunHandler;
use App\Services\Automations\Tools\ProposeAutomationHandler;
use App\Services\Automations\Tools\RecordReadingHandler;
use App\Services\Automations\Tools\ScheduleFollowUpHandler;
use App\Services\Automations\Tools\StartThreadHandler;
use App\Services\Automations\Tools\SuggestChangeHandler;
use App\Services\Threads\YakToolRouter;

it('sends each automation tool to its own handler and nothing else', function (string $tool, string $handlerClass) {
    $thread = Thread::factory()->create();
    $input = ['marker' => $tool];
    $sentinel = new YakToolResult(false, "handled by {$handlerClass}");
    $handlers = [ProposeAutomationHandler::class, FinishRunHandler::class, StartThreadHandler::class, ScheduleFollowUpHandler::class, RecordReadingHandler::class, SuggestChangeHandler::class, AutomationInventoryHandler::class];

    foreach ($handlers as $class) {
        $mock = Mockery::mock($class);

        if ($class === $handlerClass) {
            $mock->shouldReceive('handle')->once()->with($thread, $input)->andReturn($sentinel);
        } else {
            $mock->shouldNotReceive('handle');
        }

        app()->instance($class, $mock);
    }

    $inner = Mockery::mock(YakToolRouter::class);
    $inner->shouldNotReceive('handle');

    $result = app()->make(AutomationToolRouter::class, ['inner' => $inner])->handle($thread, new YakToolCall('c1', $tool, $input));

    expect($result)->toBe($sentinel);
})->with([
    'propose_automation' => ['propose_automation', ProposeAutomationHandler::class],
    'finish_run' => ['finish_run', FinishRunHandler::class],
    'start_thread' => ['start_thread', StartThreadHandler::class],
    'schedule_follow_up' => ['schedule_follow_up', ScheduleFollowUpHandler::class],
    'record_reading' => ['record_reading', RecordReadingHandler::class],
    'suggest_change' => ['suggest_change', SuggestChangeHandler::class],
    'automation_inventory' => ['automation_inventory', AutomationInventoryHandler::class],
]);

it('passes a tool that is not an automation tool to the router it wraps', function () {
    $thread = Thread::factory()->create();
    $call = new YakToolCall('c1', 'some_other_tool', []);
    $sentinel = new YakToolResult(false, 'inner');
    $inner = Mockery::mock(YakToolRouter::class);
    $inner->shouldReceive('handle')->once()->with($thread, $call)->andReturn($sentinel);

    expect(app()->make(AutomationToolRouter::class, ['inner' => $inner])->handle($thread, $call))->toBe($sentinel);
});
