<?php

namespace App\Mcp\Tools;

use App\Mcp\ThreadTarget;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadAccessRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('request_access')]
#[Description('Ask the owner of a thread for access to it. Use when another tool says you may not read or steer a thread.')]
class RequestAccess extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['thread' => $schema->string()->required()];
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $person = $caller->requirePerson();

        // The button on the thread page allows ten requests a minute.
        if (! RateLimiter::attempt("mcp-request-access:{$person->id}", 10, fn (): bool => true, 60)) {
            throw new ToolRefused('You asked for access too often. Try again in a minute.');
        }

        $target = ThreadTarget::find($request->get('thread'));

        // The owner cannot let anyone into a repository.
        if ($target !== null && app(RepositoryPeople::class)->canSeeThread($person, $target)) {
            app(ThreadAccessRequests::class)->ask($person, $target);
        }

        return Response::text('If that thread exists and you cannot open it yet, its owner now has your request.');
    }
}
