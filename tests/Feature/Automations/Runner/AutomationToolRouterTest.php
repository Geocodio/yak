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

it('sends each automation tool to its own handler and every other tool to the router it wraps', function () {
    $tools = [
        'propose_automation' => ProposeAutomationHandler::class,
        'finish_run' => FinishRunHandler::class,
        'start_thread' => StartThreadHandler::class,
        'schedule_follow_up' => ScheduleFollowUpHandler::class,
        'record_reading' => RecordReadingHandler::class,
        'suggest_change' => SuggestChangeHandler::class,
        'automation_inventory' => AutomationInventoryHandler::class,
    ];
    $thread = new Thread;

    foreach ($tools as $tool => $handler) {
        $this->mock($handler)->shouldReceive('handle')->once()->with($thread, ['marker' => $tool])->andReturn(new YakToolResult(false, $tool));
    }

    $inner = Mockery::mock(YakToolRouter::class);
    $inner->shouldReceive('handle')->once()->andReturn(new YakToolResult(false, 'inner'));
    $router = app()->make(AutomationToolRouter::class, ['inner' => $inner]);

    foreach ([...array_keys($tools), 'some_other_tool'] as $tool) {
        $content = $router->handle($thread, new YakToolCall('c1', $tool, ['marker' => $tool]))->content;

        expect($content)->toBe($tool === 'some_other_tool' ? 'inner' : $tool);
    }
});
