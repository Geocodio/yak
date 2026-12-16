<?php

namespace App\Mcp\Tools;

use App\DataTransferObjects\YakToolResult;
use App\Exceptions\StackRuleViolation;
use App\Exceptions\ThreadActionRefused;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\Thread;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * A Yak tool lives once as a class. A thread's runner reaches it through McpToolRouter, a local session through the
 * MCP endpoint; both bind the ToolCaller before the call.
 */
abstract class YakTool extends Tool
{
    /**
     * Whether the tool makes sense only inside a thread, so the local endpoint does not list it.
     */
    public function threadOnly(): bool
    {
        return false;
    }

    /**
     * Whether the runner loads the tool into the model's context from the first turn.
     */
    public function loadedAtStart(): bool
    {
        return false;
    }

    /**
     * Whether the thread's runner does not get the tool, for example on a sub-thread.
     */
    public function hiddenIn(Thread $thread): bool
    {
        return false;
    }

    public function shouldRegister(Request $request): bool
    {
        return ! $this->threadOnly() || (app()->bound(ToolCaller::class) && app(ToolCaller::class)->thread !== null);
    }

    final public function handle(Request $request, ToolCaller $caller): Response
    {
        try {
            return $this->run($request, $caller);
        } catch (ToolRefused $refusal) {
            return Response::error($refusal->getMessage());
        } catch (ThreadActionRefused $refusal) {
            return Response::error($refusal->getMessage());
        } catch (StackRuleViolation $violation) {
            return Response::error($violation->getMessage());
        } catch (ValidationException $invalid) {
            return Response::error(implode(' ', $invalid->validator->errors()->all()));
        }
    }

    protected function response(YakToolResult $result): Response
    {
        return $result->isError ? Response::error($result->content) : Response::text($result->content);
    }

    abstract protected function run(Request $request, ToolCaller $caller): Response;
}
