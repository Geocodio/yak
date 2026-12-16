<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\TurnMessageKind;
use App\Mcp\ToolCaller;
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
class ThreadOnlyTestTool extends YakTool
{
    public function threadOnly(): bool
    {
        return true;
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        return Response::text('ran in the catalog');
    }
}

beforeEach(fn () => YakToolCatalog::fake([WhoAmITestTool::class, ThreadOnlyTestTool::class]));

afterEach(fn () => YakToolCatalog::fake(null));

function mcpCall(Thread $thread, string $tool): YakToolResult
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', $tool, []));
}

it('runs a catalog tool with the person of the running turn', function () {
    actAs(User::factory()->create(['name' => 'Priya Shah']));

    $result = mcpCall(Thread::factory()->create(), 'whoami_test');

    expect($result->isError)->toBeFalse()->and($result->content)->toBe('Hello Priya Shah');
});

it('passes a tool it does not know to the inner router', function () {
    $result = mcpCall(Thread::factory()->create(), 'x');

    expect($result->content)->toBe('The x tool is not available yet.');
});

it('passes a thread-only tool to the inner router', function () {
    $result = mcpCall(Thread::factory()->create(), 'thread_only_test');

    expect($result->content)->toBe('The thread_only_test tool is not available yet.');
});

it('binds a fresh caller for every call', function () {
    actAs(User::factory()->create(['name' => 'Priya Shah']));
    $first = mcpCall(Thread::factory()->create(), 'whoami_test');
    expect(app()->bound(ToolCaller::class))->toBeFalse();

    actAs(User::factory()->create(['name' => 'Sam Lee']));
    $second = mcpCall(Thread::factory()->create(), 'whoami_test');

    expect($first->content)->toBe('Hello Priya Shah')
        ->and($second->content)->toBe('Hello Sam Lee')
        ->and(app()->bound(ToolCaller::class))->toBeFalse();
});

it('refuses a steer tool when the turn works for nobody', function () {
    actAs(null);

    $result = mcpCall(Thread::factory()->create(), 'whoami_test');

    expect($result->isError)->toBeTrue()->and($result->content)->toContain('No person');
});

it('lists the tools a thread gets, without the hidden ones', function () {
    $listing = YakToolCatalog::forThread(Thread::factory()->create());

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
