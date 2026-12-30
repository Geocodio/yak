<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\TurnMessageKind;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\ThreadOnlyTool;
use App\Mcp\Tools\YakTool;
use App\Mcp\YakToolCatalog;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\YakToolRouter;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

require_once __DIR__ . '/../../Support/ConnectionHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';

#[Name('whoami_test')]
#[Description('Names the person behind the call.')]
class WhoAmITestTool extends YakTool
{
    protected function run(Request $request, ToolCaller $caller): Response
    {
        return Response::text('Hello ' . $caller->requirePerson()->name);
    }
}

#[Name('thread_only_test')]
class ThreadOnlyTestTool extends ThreadOnlyTool {}

beforeEach(fn () => YakToolCatalog::fake([WhoAmITestTool::class, ThreadOnlyTestTool::class]));

afterEach(fn () => YakToolCatalog::fake(null));

function mcpCall(Thread $thread, string $tool): YakToolResult
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', $tool, []));
}

it('runs a catalog tool in the name of the person of the running turn, bound fresh for each call', function () {
    actAs(User::factory()->create(['name' => 'Priya Shah']));
    $thread = Thread::factory()->create();

    $first = mcpCall($thread, 'whoami_test');

    expect($first->isError)->toBeFalse()->and($first->content)->toBe('Hello Priya Shah')
        ->and(app()->bound(ToolCaller::class))->toBeFalse();

    actAs(User::factory()->create(['name' => 'Sam Lee']));

    expect(mcpCall($thread, 'whoami_test')->content)->toBe('Hello Sam Lee')
        ->and(app()->bound(ToolCaller::class))->toBeFalse();

    actAs(null);
    $nobody = mcpCall($thread, 'whoami_test');

    expect($nobody->isError)->toBeTrue()->and($nobody->content)->toContain('No person');
});

it('lists the catalog for a thread and passes a tool without code to the inner router', function () {
    $thread = Thread::factory()->create();

    foreach (['x', 'thread_only_test'] as $tool) {
        expect(mcpCall($thread, $tool)->content)->toBe("The {$tool} tool is not available yet.");
    }

    $listing = YakToolCatalog::forThread($thread);

    expect($listing)->toHaveCount(2)
        ->and($listing[0])->toMatchArray(['name' => 'whoami_test', 'description' => 'Names the person behind the call.', 'alwaysLoad' => false]);
});

it('gives an automation turn no person, even when its prompt names the creator', function () {
    $creator = User::factory()->create();
    [$thread, $run] = runningTurnFor(['source' => 'automation']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'author_user_id' => $creator->id, 'source' => 'automation', 'text' => 'Run the weekly report.']);

    $result = mcpCall($thread, 'whoami_test');

    expect($result->isError)->toBeTrue()->and($result->content)->toContain('No person is behind this turn');
});
