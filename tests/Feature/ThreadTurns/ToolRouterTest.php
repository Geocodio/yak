<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\ThreadSandboxState;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Stacks\StackToolRouter;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\McpToolRouter;
use App\Services\Threads\PublicRepos\PublicRepoToolRouter;
use App\Services\Threads\RefreshTriggers;
use App\Services\Threads\YakToolRouter;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

/**
 * Calls request_refresh in a thread whose sandbox answers with this refresh map, these changed files and these results.
 *
 * @param  list<ProcessResult>  $commandResults
 */
function threadTurnsRefresh(string $yaml, string $files, array $commandResults = []): YakToolResult
{
    $sandbox = app(SandboxManager::class);

    foreach ([Process::result($yaml), Process::result($files), ...$commandResults] as $result) {
        $sandbox->queueExecResult($result);
    }

    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/app']);

    return app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', 'request_refresh', ['reason' => 'lockfile changed']));
}

it('runs the matching refresh commands and returns their output and exit codes', function (): void {
    $result = threadTurnsRefresh("refresh:\n  composer.lock: composer install\n", "composer.lock\n", [Process::result('installed')]);

    expect($result->isError)->toBeFalse()
        ->and($result->content)->toContain('$ composer install')->toContain('exit 0')->toContain('installed');
});

it('stops the chain at a failing command and reports an error', function (): void {
    $result = threadTurnsRefresh("refresh:\n  composer.lock: composer install\n  package-lock.json: npm ci\n", "composer.lock\npackage-lock.json\n", [Process::result('boom', 'bad', 2)]);

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toContain('exit 2')->not->toContain('npm ci');
});

it('gives the build credentials to the command and never to the agent', function (): void {
    Repository::factory()->create(['slug' => 'acme/app', 'build_credentials' => ['NODE_AUTH_TOKEN' => 'tok_secret']]);

    $result = threadTurnsRefresh("refresh:\n  composer.lock: composer install\n", "composer.lock\n", [Process::result('token tok_secret, fetching https://user:pw@example.com/x')]);

    $environments = array_column(array_column(array_filter(app(SandboxManager::class)->calls, fn (array $call): bool => $call['operation'] === 'exec'), 'arguments'), 'env');
    expect($environments)->toContain(['NODE_AUTH_TOKEN' => 'tok_secret'])
        ->and($result->content)->not->toContain('tok_secret')
        ->and($result->content)->not->toContain('user:pw')
        ->toContain('[redacted]')->toContain('://[redacted]@example.com');
});

it('says so when there is nothing to refresh', function (): void {
    $result = threadTurnsRefresh("refresh:\n  composer.lock: composer install\n", "README.md\n");

    expect($result->isError)->toBeFalse()->and($result->content)->toContain('Nothing to refresh');
});

it('reports a failure to run without the exception text', function (): void {
    $refresh = Mockery::mock(RefreshTriggers::class);
    $refresh->shouldReceive('run')->andThrow(new RuntimeException('tok_secret exploded'));
    app()->instance(RefreshTriggers::class, $refresh);

    expect(threadTurnsRefresh('', ''))->toEqual(new YakToolResult(true, 'The refresh could not run.'));
});

it('keeps the public repo limits outermost and answers an unknown tool as not available', function (): void {
    $router = app(YakToolRouter::class);
    $mcp = (new ReflectionProperty(PublicRepoToolRouter::class, 'inner'))->getValue($router);

    expect($router)->toBeInstanceOf(PublicRepoToolRouter::class)
        ->and($mcp)->toBeInstanceOf(McpToolRouter::class)
        ->and((new ReflectionProperty(McpToolRouter::class, 'inner'))->getValue($mcp))->toBeInstanceOf(StackToolRouter::class)
        ->and($router->handle(Thread::factory()->create(), new YakToolCall('c1', 'other_tool', [])))->toEqual(new YakToolResult(true, 'The other_tool tool is not available yet.'));
});

it('runs no refresh command of a public repository thread with its build credentials', function (): void {
    Repository::factory()->public()->create(['slug' => 'acme/open', 'build_credentials' => ['NPM_TOKEN' => 'sekret-value']]);
    $thread = Thread::factory()->create(['repo' => 'acme/open']);

    expect(app(RefreshTriggers::class)->buildEnvironment($thread))->toBe([]);
});
